<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;

/**
 * Blade precompiler that transforms `<x-...>` anonymous component tags using
 * three progressive strategies:
 *
 * 1. Compile-time Folding (`fold: true`) — zero runtime overhead (static HTML + `@unblaze`).
 * 2. Bounded Request Memoization (`memo: true`) — caches repeated renders in memory
 *    for both self-closing components AND components with static slots.
 * 3. Compiled PHP Function (`compile: true`, default) — skips Blade's View/Factory
 *    pipeline and invokes an OPcache-cached PHP function directly.
 */
final class BladeCompiler
{
    private bool $enabled = true;

    private bool $strictFold = false;

    public function __construct(
        private readonly LaravelBladeCompiler $blade,
        private readonly BladeConfig $config,
        private readonly BladeRuntime $runtime,
    ) {}

    public function enable(): void
    {
        $this->enabled = true;
    }

    public function disable(): void
    {
        $this->enabled = false;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function strictFold(bool $strict = true): void
    {
        $this->strictFold = $strict;
    }

    public function compile(string $template): string
    {
        if (! $this->enabled || ! str_contains($template, '<x-')) {
            return $template;
        }

        $resolver = new ComponentResolver($this->blade, $this->config);
        $folder = new BladeFolder($this->blade, $this->runtime, $this->strictFold);

        return $this->transform($template, $resolver, $folder, 0);
    }

    private function transform(string $template, ComponentResolver $resolver, BladeFolder $folder, int $depth): string
    {
        if ($depth > 16 || ! str_contains($template, '<x-')) {
            return $template;
        }

        $tags = BladeTagParser::parseTopLevel($template);

        if ($tags === []) {
            return $template;
        }

        $out = '';
        $cursor = 0;

        foreach ($tags as $tag) {
            $out .= substr($template, $cursor, $tag->startOffset - $cursor);

            $replacement = $this->compileTag($tag, $resolver, $folder, $depth);

            if ($replacement === null) {
                // Keep original tag intact, but still transform any nested tags inside its body.
                $original = substr($template, $tag->startOffset, $tag->endOffset - $tag->startOffset);
                $out .= $original;
            } else {
                $out .= $replacement;
            }

            $cursor = $tag->endOffset;
        }

        $out .= substr($template, $cursor);

        return $out;
    }

    private function compileTag(ComponentTag $tag, ComponentResolver $resolver, BladeFolder $folder, int $depth): ?string
    {
        if ($tag->hasRawPhpAttributes) {
            return null;
        }

        $path = $resolver->resolvePath($tag->name);

        if ($path === null) {
            return null;
        }

        $strategy = $resolver->strategyFor($path);

        if ($strategy === null) {
            return null;
        }

        // First recursively optimize any nested `<x-...>` inside slots before folding/compiling!
        $compiledTag = $this->compileNestedSlots($tag, $resolver, $folder, $depth + 1);

        // Strategy 1: Compile-time folding.
        if ($strategy['fold']) {
            $folded = $folder->fold(
                $compiledTag,
                $path,
                $strategy['source'],
                $strategy['parsed'],
                $strategy['safe'],
                $strategy['unsafe'],
            );

            if ($folded !== null) {
                return $folded;
            }
        }

        // Strategy 2: Bounded request memoization (self-closing OR static-slot components).
        if ($strategy['memo'] && ($compiledTag->selfClosing || $compiledTag->hasStaticSlotsOnly())) {
            return $this->emitMemoizedCall($compiledTag, $path);
        }

        // Strategy 3: Direct compiled PHP function invocation.
        return $this->emitFunctionCall($compiledTag, $path, 'compiled');
    }

    private function compileNestedSlots(ComponentTag $tag, ComponentResolver $resolver, BladeFolder $folder, int $depth): ComponentTag
    {
        if ($tag->selfClosing) {
            return $tag;
        }

        $defaultSlot = $this->transform($tag->defaultSlot, $resolver, $folder, $depth);
        $namedSlots = [];

        foreach ($tag->namedSlots as $slotName => $slotData) {
            $namedSlots[$slotName] = [
                'body' => $this->transform($slotData['body'], $resolver, $folder, $depth),
                'attributes' => $slotData['attributes'],
            ];
        }

        return new ComponentTag(
            name: $tag->name,
            startOffset: $tag->startOffset,
            endOffset: $tag->endOffset,
            selfClosing: false,
            attributes: $tag->attributes,
            defaultSlot: $defaultSlot,
            namedSlots: $namedSlots,
            hasRawPhpAttributes: $tag->hasRawPhpAttributes,
        );
    }

    private function emitMemoizedCall(ComponentTag $tag, string $path): string
    {
        $attrPhp = $this->compileAttributeArrayPhp($tag->attributes);
        $slotFingerprint = $tag->selfClosing
            ? ''
            : hash('xxh128', $tag->defaultSlot.'|'.serialize($tag->namedSlots));

        $innerCall = $this->emitFunctionCall($tag, $path, 'memoized');
        $nameExport = var_export($tag->name, true);
        $slotFpExport = var_export($slotFingerprint, true);

        return implode('', [
            '<?php $__perfRt = \\Olgun\\PagePerformance\\Blade\\BladeRuntime::instance(); ',
            sprintf('$__perfMemoKey = $__perfRt->memoKey(%s, %s, %s); ', $nameExport, $attrPhp, $slotFpExport),
            'if ($__perfMemoKey !== null && $__perfRt->memoHas($__perfMemoKey)): ',
            sprintf('$__perfRt->recordRender(%s, \'memoized\', 0.0, true); ', $nameExport),
            'echo $__perfRt->memoGet($__perfMemoKey); ',
            'else: ob_start(); ?>',
            $innerCall,
            '<?php $__perfMemoHtml = (string) ob_get_clean(); ',
            'if ($__perfMemoKey !== null) { $__perfRt->memoPut($__perfMemoKey, $__perfMemoHtml); } ',
            'echo $__perfMemoHtml; endif; ?>',
        ]);
    }

    private function emitFunctionCall(ComponentTag $tag, string $path, string $strategyName): string
    {
        $fn = BladeWrapper::functionName($path);
        $hash = substr($fn, strlen('perf_blade_'));
        $pathExport = var_export($path, true);
        $nameExport = var_export($tag->name, true);
        $strategyExport = var_export($strategyName, true);
        $attrPhp = $this->compileAttributeArrayPhp($tag->attributes);

        $slotsVar = '$__perfSlots_'.$hash;
        $slotsStackVar = '$__perfSlotsStack_'.$hash;
        $dataVar = '$__perfData_'.$hash;
        $dataStackVar = '$__perfDataStack_'.$hash;

        $parts = [];
        $parts[] = sprintf(
            '<?php $__perfRt = \\Olgun\\PagePerformance\\Blade\\BladeRuntime::instance(); if (! function_exists(%s)) { require_once $__perfRt->compileFunction(%s); } ',
            var_export($fn, true),
            $pathExport,
        );

        if ($tag->selfClosing) {
            $parts[] = sprintf('$__perfAttrs = %s; $__perfRt->pushData($__perfAttrs); ', $attrPhp);
            $parts[] = '$__perfT0 = $__perfRt->profiler() !== null ? hrtime(true) : 0; ';
            $parts[] = sprintf('try { %s($__perfRt, [], $__perfAttrs, [], $__this ?? (isset($this) ? $this : null)); } finally { $__perfRt->popData(); } ', $fn);
            $parts[] = sprintf(
                'if ($__perfT0 !== 0) { $__perfRt->recordRender(%s, %s, (hrtime(true) - $__perfT0) / 1e6); } ?>',
                $nameExport,
                $strategyExport,
            );

            return implode('', $parts);
        }

        // Preserve outer variables when the same component is nested inside itself!
        $parts[] = sprintf('if (isset(%s)) { %s[] = %s; } ', $slotsVar, $slotsStackVar, $slotsVar);
        $parts[] = sprintf('if (isset(%s)) { %s[] = %s; } ', $dataVar, $dataStackVar, $dataVar);
        $parts[] = sprintf('%s = %s; %s = []; $__perfRt->pushData(%s); ?>', $dataVar, $attrPhp, $slotsVar, $dataVar);

        // Capture named slots.
        foreach ($tag->namedSlots as $slotName => $slotData) {
            $slotAttrPhp = $this->compileAttributeArrayPhp($slotData['attributes']);
            $parts[] = '<?php ob_start(); ?>';
            $parts[] = $slotData['body'];
            $parts[] = sprintf(
                '<?php %s[%s] = new \\Illuminate\\View\\ComponentSlot(trim((string) ob_get_clean()), %s); ?>',
                $slotsVar,
                var_export($slotName, true),
                $slotAttrPhp,
            );
        }

        // Capture default slot.
        $parts[] = '<?php ob_start(); ?>';
        $parts[] = $tag->defaultSlot;
        $parts[] = sprintf(
            '<?php %s[\'slot\'] = new \\Illuminate\\View\\ComponentSlot(trim((string) ob_get_clean())); ',
            $slotsVar,
        );

        // Call compiled component function and pop stacks safely in finally.
        $parts[] = '$__perfT0 = $__perfRt->profiler() !== null ? hrtime(true) : 0; ';
        $parts[] = sprintf(
            'try { %s($__perfRt, [], %s, %s, $__this ?? (isset($this) ? $this : null)); } finally { $__perfRt->popData(); ',
            $fn,
            $dataVar,
            $slotsVar,
        );
        $parts[] = sprintf(
            'if (! empty(%s)) { %s = array_pop(%s); } else { unset(%s); } ',
            $slotsStackVar,
            $slotsVar,
            $slotsStackVar,
            $slotsVar,
        );
        $parts[] = sprintf(
            'if (! empty(%s)) { %s = array_pop(%s); } else { unset(%s); } } ',
            $dataStackVar,
            $dataVar,
            $dataStackVar,
            $dataVar,
        );
        $parts[] = sprintf(
            'if ($__perfT0 !== 0) { $__perfRt->recordRender(%s, %s, (hrtime(true) - $__perfT0) / 1e6); } ?>',
            $nameExport,
            $strategyExport,
        );

        return implode('', $parts);
    }

    /**
     * @param  list<array{name: string, value: string, bound: bool, short: bool, boolean: bool, rawAttr: bool}>  $attributes
     */
    private function compileAttributeArrayPhp(array $attributes): string
    {
        if ($attributes === []) {
            return '[]';
        }

        $entries = [];
        $hasMerge = false;

        foreach ($attributes as $attr) {
            if ($attr['rawAttr']) {
                $hasMerge = true;
                $entries[] = sprintf('($attributes instanceof \\Illuminate\\View\\ComponentAttributeBag ? $attributes->getAttributes() : [])');

                continue;
            }

            $key = var_export($attr['name'], true);

            if ($attr['boolean']) {
                $valPhp = 'true';
            } elseif ($attr['bound'] || $attr['short']) {
                $valPhp = $attr['value'];
            } else {
                $valPhp = $this->compileInterpolatedStringPhp($attr['value']);
            }

            if ($hasMerge) {
                $entries[] = sprintf('[%s => %s]', $key, $valPhp);
            } else {
                $entries[] = sprintf('%s => %s', $key, $valPhp);
            }
        }

        if ($hasMerge) {
            $normalized = [];

            foreach ($entries as $entry) {
                $normalized[] = str_starts_with($entry, '[') || str_starts_with($entry, '(')
                    ? $entry
                    : '['.$entry.']';
            }

            return 'array_merge('.implode(', ', $normalized).')';
        }

        return '['.implode(', ', $entries).']';
    }

    /**
     * Compile a string attribute value that may contain `{{ $expr }}` or `{!! $expr !!}`.
     */
    private function compileInterpolatedStringPhp(string $value): string
    {
        if (! str_contains($value, '{{') && ! str_contains($value, '{!!')) {
            return var_export($value, true);
        }

        $parts = preg_split('/(\{\{.*?\}\}|\{!!.*?!!\})/s', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return var_export($value, true);
        }

        $exprs = [];

        foreach ($parts as $part) {
            if (str_starts_with($part, '{{') && str_ends_with($part, '}}')) {
                $inner = trim(substr($part, 2, -2));
                $exprs[] = 'e('.$inner.')';
            } elseif (str_starts_with($part, '{!!') && str_ends_with($part, '!!}')) {
                $inner = trim(substr($part, 3, -3));
                $exprs[] = '(string) ('.$inner.')';
            } else {
                $exprs[] = var_export($part, true);
            }
        }

        return implode(' . ', $exprs);
    }
}

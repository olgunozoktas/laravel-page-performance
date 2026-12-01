<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;

/**
 * Blade precompiler that transforms `<x-...>` anonymous component tags using
 * three progressive strategies:
 *
 * 1. Compile-time Folding (`fold: true`) — static HTML + dynamic pass-through
 *    attributes/slots + `@unblaze` islands + automatic dependency tracking.
 * 2. Bounded Request Memoization (`memo: true`) — caches repeated renders in memory
 *    for both self-closing components AND components with static slots.
 * 3. Compiled PHP Function (`compile: true`, default) — skips Blade's View/Factory
 *    pipeline and invokes an OPcache-cached PHP function directly.
 */
final class BladeCompiler
{
    private bool $enabled = true;

    private bool $strictFold = false;

    private ?ComponentResolver $resolver = null;

    private ?BladeFolder $folder = null;

    private int $resolverRevision = -1;

    private bool $folderStrictMode = false;

    private bool $folderAutoSafe = false;

    public function __construct(
        private readonly LaravelBladeCompiler $blade,
        private readonly BladeConfig $config,
        private readonly BladeRuntime $runtime,
        private readonly ?FoldManifest $manifest = null,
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

    public function resetCaches(): void
    {
        $this->resolver?->clearCache();
        $this->resolver = null;
        $this->folder = null;
        $this->resolverRevision = -1;
    }

    public function compile(string $template): string
    {
        if (! $this->enabled) {
            return $template;
        }

        $result = $template;
        $foldedHeader = '';

        if (str_contains($result, '<x-')) {
            $revision = $this->config->revision();
            $autoSafe = $this->config->shouldAutoSafeFold();

            if ($this->resolver === null || $this->resolverRevision !== $revision) {
                $this->resolver = new ComponentResolver($this->blade, $this->config);
                $this->resolverRevision = $revision;
            }

            if ($this->folder === null || $this->folderStrictMode !== $this->strictFold || $this->folderAutoSafe !== $autoSafe) {
                $this->folder = new BladeFolder(
                    blade: $this->blade,
                    runtime: $this->runtime,
                    strict: $this->strictFold,
                    autoSafeFold: $autoSafe,
                    manifest: $this->manifest,
                );
                $this->folderStrictMode = $this->strictFold;
                $this->folderAutoSafe = $autoSafe;
            }

            $isTopLevel = ! $this->runtime->isFolding();

            if ($isTopLevel) {
                $this->manifest?->resetRecorded();
            }

            $result = $this->transform($result, $this->resolver, $this->folder, 0);

            if ($isTopLevel && $this->manifest !== null) {
                $foldedHeader = FoldManifest::compileHeader($this->manifest->flushRecorded());
            }
        }

        if ($this->config->shouldMinifyWhitespace()) {
            $result = BladeWhitespaceCompactor::compact($result);
        }

        return $foldedHeader.$result;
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

        // Detect `@aware` descendants BEFORE nested slots are compiled to PHP calls.
        $hasAwareDescendants = $strategy['fold'] && ! $tag->selfClosing && $resolver->hasAwareDescendant($tag);

        // Recursively optimize any nested `<x-...>` inside slots before folding/compiling.
        $compiledTag = $this->compileNestedSlots($tag, $resolver, $folder, $depth + 1);

        // Strategy 1: Compile-time folding (static + dynamic pass-through + `@unblaze`).
        if ($strategy['fold']) {
            $folded = $folder->fold(
                tag: $compiledTag,
                path: $path,
                source: $strategy['source'],
                parsed: $strategy['parsed'],
                safe: $strategy['safe'],
                unsafe: $strategy['unsafe'],
                hasAwareDescendants: $hasAwareDescendants,
            );

            if ($folded !== null) {
                return $folded;
            }
        }

        // Strategy 2: Bounded request memoization (self-closing OR static-slot components).
        if ($strategy['memo'] && ($compiledTag->selfClosing || $compiledTag->hasStaticSlotsOnly())) {
            return $this->emitMemoizedCall($compiledTag, $path, $strategy['isLeaf'], $strategy['usesThis']);
        }

        // Strategy 3: Direct compiled PHP function invocation.
        return $this->emitFunctionCall($compiledTag, $path, 'compiled', $strategy['isLeaf'], $strategy['usesThis']);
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
            hasConditionalSlots: $tag->hasConditionalSlots,
        );
    }

    private function emitMemoizedCall(ComponentTag $tag, string $path, bool $isLeaf = false, bool $usesThis = true): string
    {
        $attrPhp = AttributePhpEmitter::compile($tag->attributes);
        $slotFingerprint = $tag->selfClosing
            ? ''
            : hash('xxh128', $tag->defaultSlot.'|'.serialize($tag->namedSlots));

        $innerCall = $this->emitFunctionCall($tag, $path, 'memoized', $isLeaf, $usesThis);
        $nameExport = var_export($tag->name, true);
        $pathExport = var_export($path, true);
        $slotFpExport = var_export($slotFingerprint, true);

        return implode('', [
            '<?php $__perfRt = \\Olgun\\PagePerformance\\Blade\\BladeRuntime::instance(); ',
            sprintf('$__perfMemoKey = $__perfRt->memoKey(%s, %s, %s); ', $nameExport, $attrPhp, $slotFpExport),
            'if ($__perfMemoKey !== null && $__perfRt->memoHas($__perfMemoKey)): ',
            sprintf('$__perfRt->recordMemoHit(%s, %s); ', $nameExport, $pathExport),
            'echo $__perfRt->memoGet($__perfMemoKey); ',
            'else: ob_start(); ?>',
            $innerCall,
            '<?php $__perfMemoHtml = (string) ob_get_clean(); ',
            'if ($__perfMemoKey !== null) { $__perfRt->memoPut($__perfMemoKey, $__perfMemoHtml); } ',
            'echo $__perfMemoHtml; endif; ?>',
        ]);
    }

    private function emitFunctionCall(ComponentTag $tag, string $path, string $strategyName, bool $isLeaf = false, bool $usesThis = true): string
    {
        $fn = BladeWrapper::functionName($path);
        $hash = substr($fn, strlen('perf_blade_'));
        $pathExport = var_export($path, true);
        $nameExport = var_export($tag->name, true);
        $strategyExport = var_export($strategyName, true);
        $attrPhp = AttributePhpEmitter::compile($tag->attributes);
        $thisExpr = $usesThis ? '$__this ?? (isset($this) ? $this : null)' : 'null';

        $slotsVar = '$__perfSlots_'.$hash;
        $slotsStackVar = '$__perfSlotsStack_'.$hash;
        $dataVar = '$__perfData_'.$hash;
        $dataStackVar = '$__perfDataStack_'.$hash;
        $timerVar = '$__perfT0_'.$hash;
        $timerStackVar = '$__perfT0Stack_'.$hash;

        $parts = [];
        $parts[] = sprintf(
            '<?php $__perfRt = \\Olgun\\PagePerformance\\Blade\\BladeRuntime::instance(); if (! function_exists(%s)) { require_once $__perfRt->compileFunction(%s); } ',
            var_export($fn, true),
            $pathExport,
        );

        if ($tag->selfClosing) {
            $parts[] = sprintf('$__perfT0 = $__perfRt->beginCall(%s, %s, %s); ', $nameExport, $strategyExport, $pathExport);

            if ($isLeaf) {
                $parts[] = sprintf('try { %s($__perfRt, [], %s, [], %s); } finally { if ($__perfT0 !== 0) { $__perfRt->endCall($__perfT0, %s, %s); } } ?>', $fn, $attrPhp, $thisExpr, $nameExport, $strategyExport);
            } else {
                $parts[] = sprintf('$__perfAttrs = %s; $__perfRt->pushData($__perfAttrs); ', $attrPhp);
                $parts[] = sprintf('try { %s($__perfRt, [], $__perfAttrs, [], %s); } finally { $__perfRt->popData(); if ($__perfT0 !== 0) { $__perfRt->endCall($__perfT0, %s, %s); } } ?>', $fn, $thisExpr, $nameExport, $strategyExport);
            }

            return implode('', $parts);
        }

        // Preserve outer variables when the same component is nested inside itself!
        $parts[] = sprintf('if (isset(%s)) { %s[] = %s; } ', $slotsVar, $slotsStackVar, $slotsVar);
        $parts[] = sprintf('if (isset(%s)) { %s[] = %s; } ', $dataVar, $dataStackVar, $dataVar);
        $parts[] = sprintf('if (isset(%s)) { %s[] = %s; } ', $timerVar, $timerStackVar, $timerVar);
        $parts[] = sprintf('%s = $__perfRt->beginCall(%s, %s, %s); ', $timerVar, $nameExport, $strategyExport, $pathExport);
        $parts[] = sprintf('%s = %s; %s = []; $__perfRt->pushData(%s); ?>', $dataVar, $attrPhp, $slotsVar, $dataVar);

        // Capture named slots (including explicit `<x-slot:slot>`).
        foreach ($tag->namedSlots as $slotName => $slotData) {
            $slotAttrPhp = AttributePhpEmitter::compile($slotData['attributes']);
            $parts[] = '<?php ob_start(); ?>';
            $parts[] = $slotData['body'];
            $parts[] = sprintf(
                '<?php %s[%s] = new \\Illuminate\\View\\ComponentSlot(trim((string) ob_get_clean()), %s); ?>',
                $slotsVar,
                var_export($slotName, true),
                $slotAttrPhp,
            );
        }

        // Capture implicit default slot unless `<x-slot:slot>` was provided explicitly.
        if (! isset($tag->namedSlots['slot'])) {
            $parts[] = '<?php ob_start(); ?>';
            $parts[] = $tag->defaultSlot;
            $parts[] = sprintf(
                '<?php %s[\'slot\'] = new \\Illuminate\\View\\ComponentSlot(trim((string) ob_get_clean())); ',
                $slotsVar,
            );
        } else {
            $parts[] = '<?php ';
        }

        $parts[] = sprintf('$__perfRt->pushSlots(%s); ', $slotsVar);
        $parts[] = sprintf(
            'try { %s($__perfRt, [], %s, %s, %s); } finally { $__perfRt->popData(); ',
            $fn,
            $dataVar,
            $slotsVar,
            $thisExpr,
        );
        $parts[] = sprintf(
            'if (%s !== 0) { $__perfRt->endCall(%s, %s, %s); } ',
            $timerVar,
            $timerVar,
            $nameExport,
            $strategyExport,
        );
        $parts[] = sprintf('if (! empty(%s)) { %s = array_pop(%s); } else { unset(%s); } ', $timerStackVar, $timerVar, $timerStackVar, $timerVar);
        $parts[] = sprintf('if (! empty(%s)) { %s = array_pop(%s); } else { unset(%s); } ', $slotsStackVar, $slotsVar, $slotsStackVar, $slotsVar);
        $parts[] = sprintf('if (! empty(%s)) { %s = array_pop(%s); } else { unset(%s); } } ?>', $dataStackVar, $dataVar, $dataStackVar, $dataVar);

        return implode('', $parts);
    }
}

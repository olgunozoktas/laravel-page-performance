<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Str;
use Illuminate\View\ComponentSlot;

/**
 * Placeholder engine for compile-time folding of components with dynamic
 * pass-through attributes, dynamic slots, and `@unblaze` blocks.
 *
 * Advantages over upstream Blaze's `Foldable`:
 * - Zero runtime `ob_start()` for static slots inside dynamically-folded components.
 * - Zero outer `ob_start()` / `ltrim()` wrapper when folded HTML starts with static markup.
 * - Preserves Blade PR #244 bound-attribute sanitization via PROP -> ATTR markers.
 */
final class FoldPlaceholderEngine
{
    public const string PROP_PREFIX = '__PERF_FOLD_PROP_';

    public const string ATTR_PREFIX = '__PERF_FOLD_ATTR_';

    public const string SLOT_PREFIX = '__PERF_FOLD_SLOT_';

    public const string SUFFIX = '__';

    private int $nextIndex = 0;

    /**
     * Placeholder token => parsed attribute metadata.
     *
     * @var array<string, array{name: string, value: string, bound: bool, short: bool, boolean: bool, rawAttr: bool}>
     */
    private array $attributesByPlaceholder = [];

    /**
     * Slot placeholder token => raw slot body string.
     *
     * @var array<string, string>
     */
    private array $slotsByPlaceholder = [];

    /**
     * Build `$data`, `$attributes`, and `$slots` for compile-time fold execution,
     * substituting dynamic values with reversible placeholders.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, ComponentSlot>}
     */
    public function prepareInputs(ComponentTag $tag): array
    {
        $data = [];
        $attributes = [];

        foreach ($tag->attributes as $attr) {
            $propName = Str::camel($attr['name']);
            $isDynamic = $attr['bound'] || $attr['short'] || ComponentTag::containsDynamicBlade($attr['value']);

            if (! $isDynamic) {
                $staticValue = $attr['boolean'] ? true : $attr['value'];
                $data[$propName] = $staticValue;
                $attributes[$attr['name']] = $staticValue;

                continue;
            }

            $index = $this->nextIndex++;
            $propToken = self::PROP_PREFIX.$index.self::SUFFIX;
            $attrToken = self::ATTR_PREFIX.$index.self::SUFFIX;

            $this->attributesByPlaceholder[$propToken] = $attr;
            $this->attributesByPlaceholder[$attrToken] = $attr;

            $data[$propName] = $propToken;
            $attributes[$attr['name']] = $attrToken;
        }

        $slots = [];

        if (! isset($tag->namedSlots['slot'])) {
            $slots['slot'] = $this->prepareSlot($tag->defaultSlot, []);
        }

        foreach ($tag->namedSlots as $slotName => $slotData) {
            $slotAttrs = [];

            foreach ($slotData['attributes'] as $slotAttr) {
                $slotAttrs[$slotAttr['name']] = $slotAttr['boolean'] ? true : $slotAttr['value'];
            }

            $slots[$slotName] = $this->prepareSlot($slotData['body'], $slotAttrs);
        }

        return [$data, $attributes, $slots];
    }

    /**
     * Restore attribute markers, PHP-block placeholders, HTML placeholders, and
     * slot placeholders in the folded output, optionally wrapping with `@aware`
     * stack macros when a slot descendant uses `@aware`.
     *
     * @param  array<string, array{hasDefault: bool, defaultPhp: string}>  $props
     */
    public function restore(
        string $html,
        ComponentTag $tag,
        bool $hasAwareDescendants = false,
        bool $standardEcho = true,
        array $props = [],
    ): string {
        $output = $this->processAttributeMarkers($html, $standardEcho);
        $output = $this->restorePhpBlockPlaceholders($output);
        $output = $this->restoreHtmlPlaceholders($output, $standardEcho, $props);
        $output = $this->restoreSlotPlaceholders($output);

        if ($hasAwareDescendants && $tag->attributes !== []) {
            $dataPhp = AttributePhpEmitter::compile($tag->attributes);
            $output = sprintf(
                '<?php $__perfRt = \\Olgun\\PagePerformance\\Blade\\BladeRuntime::instance(); $__perfAwareData = %s; $__perfRt->pushData($__perfAwareData); $__env->pushConsumableComponentData($__perfAwareData); try { ?>%s<?php } finally { $__perfRt->popData(); $__env->popConsumableComponentData(); unset($__perfAwareData); } ?>',
                $dataPhp,
                $output,
            );
        }

        // Only wrap with output buffering if folded output starts with PHP code
        // that could emit leading whitespace; static-starting HTML has ZERO buffer overhead!
        $trimmed = ltrim($output);

        if ($trimmed !== '' && str_starts_with($trimmed, '<?')) {
            return '<?php ob_start(); ?>'.$trimmed.'<?php echo ltrim((string) ob_get_clean()); ?>';
        }

        return $trimmed;
    }

    public static function isPlaceholder(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return (str_starts_with($value, self::PROP_PREFIX) || str_starts_with($value, self::ATTR_PREFIX))
            && str_ends_with($value, self::SUFFIX);
    }

    /**
     * @param  array<string, mixed>  $slotAttrs
     */
    private function prepareSlot(string $body, array $slotAttrs): ComponentSlot
    {
        if (trim($body) === '') {
            return new ComponentSlot('', $slotAttrs);
        }

        // Static slots render directly during fold with zero placeholder or ob_start overhead!
        if (! ComponentTag::containsDynamicBlade($body) && ! str_contains($body, '<x-')) {
            return new ComponentSlot(trim($body), $slotAttrs);
        }

        $token = self::SLOT_PREFIX.($this->nextIndex++).self::SUFFIX;
        $this->slotsByPlaceholder[$token] = $body;

        return new ComponentSlot($token, $slotAttrs);
    }

    /**
     * Convert `[PERF_ATTR:placeholder:name]` markers emitted by {@see BladeAttributeBag}
     * into conditional boolean/null-safe PHP (for bound attributes) or interpolated HTML.
     */
    private function processAttributeMarkers(string $html, bool $standardEcho): string
    {
        if (! str_contains($html, '[PERF_ATTR:')) {
            return $html;
        }

        $escaper = $standardEcho ? BladeEscaper::callablePhp() : 'e';

        return preg_replace_callback(
            '/(?|(?<="|])( )|())\[PERF_ATTR:(__PERF_FOLD_(?:PROP|ATTR)_\d+__):([^\]]+)\]/',
            function (array $matches) use ($escaper): string {
                $lead = $matches[1];
                $token = $matches[2];
                $name = $matches[3];
                $attr = $this->attributesByPlaceholder[$token] ?? null;

                if ($attr === null) {
                    return $matches[0];
                }

                if ($attr['bound'] || $attr['short']) {
                    $boolValue = ($name === 'x-data' || str_starts_with($name, 'wire:'))
                        ? "''"
                        : var_export($name, true);

                    return sprintf(
                        '<?php if (($__perfAttr = %s) !== false && $__perfAttr !== null): ?>%s%s="<?php echo %s($__perfAttr === true ? %s : $__perfAttr); ?>"<?php endif; unset($__perfAttr); ?>',
                        $attr['value'],
                        $lead,
                        $name,
                        $escaper,
                        $boolValue,
                    );
                }

                return $lead.$name.'="'.$attr['value'].'"';
            },
            $html,
        ) ?? $html;
    }

    /**
     * Replace attribute placeholders inside `<?php ... ?>` blocks (such as `@unblaze`
     * scope arrays or forwarded child attributes) with raw PHP expressions.
     */
    private function restorePhpBlockPlaceholders(string $html): string
    {
        if ($this->attributesByPlaceholder === [] || ! str_contains($html, '<?php')) {
            return $html;
        }

        return preg_replace_callback(
            '/<\?php.*?\?>/s',
            function (array $match): string {
                $block = $match[0];

                foreach ($this->attributesByPlaceholder as $token => $attr) {
                    if (! str_contains($block, $token)) {
                        continue;
                    }

                    $phpExpr = ($attr['bound'] || $attr['short'])
                        ? $attr['value']
                        : AttributePhpEmitter::compileInterpolatedString($attr['value']);

                    if (($attr['bound'] || $attr['short']) && str_starts_with($token, self::ATTR_PREFIX)) {
                        $phpExpr = '\\Illuminate\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('.$phpExpr.')';
                    }

                    $block = str_replace("'".$token."'", $phpExpr, $block);
                    $block = str_replace('"'.$token.'"', $phpExpr, $block);
                }

                return $block;
            },
            $html,
        ) ?? $html;
    }

    /**
     * Replace remaining attribute placeholders in HTML context with Blade echos
     * or their original interpolated attribute values.
     *
     * @param  array<string, array{hasDefault: bool, defaultPhp: string}>  $props
     */
    private function restoreHtmlPlaceholders(string $html, bool $standardEcho, array $props = []): string
    {
        if ($this->attributesByPlaceholder === []) {
            return $html;
        }

        // Reuse the BladeEscaper strategy callable when standard Blade echo format is active
        // so dynamically folded bound props bypass Laravel 13's per-echo e() overhead.
        $escaper = $standardEcho ? BladeEscaper::callablePhp() : null;

        foreach ($this->attributesByPlaceholder as $token => $attr) {
            if (! str_contains($html, $token)) {
                continue;
            }

            if ($attr['bound'] || $attr['short']) {
                $expr = trim($attr['value']);
                $propName = Str::camel($attr['name']);
                $propMeta = str_starts_with($token, self::PROP_PREFIX) ? ($props[$propName] ?? null) : null;

                if ($propMeta !== null && $propMeta['hasDefault'] && strtolower(trim($propMeta['defaultPhp'])) !== 'null') {
                    $expr = '(('.$expr.') ?? ('.$propMeta['defaultPhp'].'))';
                }

                $replacement = $escaper !== null
                    ? '<?php echo '.$escaper.'('.$expr.'); ?>'
                    : '{{ '.$expr.' }}';
            } else {
                $replacement = $attr['value'];
            }

            $html = str_replace($token, $replacement, $html);
        }

        return $html;
    }

    /**
     * Replace dynamic slot placeholders with buffered runtime slot evaluation.
     */
    private function restoreSlotPlaceholders(string $html): string
    {
        if ($this->slotsByPlaceholder === []) {
            return $html;
        }

        foreach ($this->slotsByPlaceholder as $token => $slotBody) {
            if (! str_contains($html, $token)) {
                continue;
            }

            $replacement = '<?php ob_start(); ?>'.$slotBody.'<?php echo trim((string) ob_get_clean()); ?>';
            $html = str_replace($token, $replacement, $html);
        }

        return $html;
    }
}

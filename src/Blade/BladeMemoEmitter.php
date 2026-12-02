<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Emits compiled PHP call sites for `memo: true` `<x-...>` tags.
 *
 * Fast-paths:
 * - Static inputs (`! $persistent`): compile-time `s:<xxh128>` key with direct
 *   `$__perfRt->memoStore->entries` hit check (zero array/key allocation).
 * - Single dynamic input (`! $persistent`): evaluates the dynamic expression once
 *   into `$__perfMv` and checks a type-tagged scalar key directly in
 *   `$__perfRt->memoStore->entries` (zero array/foreach/method call on hit),
 *   falling back to `memoFetchFor()` for non-scalar or oversized values.
 * - Multi-dynamic or persistent memo: single-call `BladeRuntime::memoFetchFor()`.
 */
final readonly class BladeMemoEmitter
{
    public static function emit(
        ComponentTag $tag,
        string $path,
        string $fn,
        bool $needsAwareStack,
        bool $usesThis,
        bool $persistent,
        bool $isNestedSelf,
        bool $hoisted = false,
        bool $standardEcho = false,
    ): string {
        $boundKeysPhp = AttributePhpEmitter::boundKeysPhp($tag->attributes);
        $slotFingerprint = ($tag->selfClosing ? '' : hash('xxh128', $tag->defaultSlot.'|'.serialize($tag->namedSlots)))
            .($boundKeysPhp !== '[]' ? '|b:'.hash('xxh128', $boundKeysPhp) : '');
        $nameExport = var_export($tag->name, true);
        $pathExport = var_export($path, true);
        $persistArg = $persistent ? ', true' : '';
        $rtInit = $hoisted ? '' : '$__perfRt ??= \\Olgun\\PagePerformance\\Blade\\BladeRuntime::instance(); ';

        // 1. Compile-time static memo key fast-path (zero memoKey() & zero attr array allocation on hit).
        if (! $persistent && $tag->hasOnlyStaticInputs()) {
            $staticKey = 's:'.hash('xxh128', $tag->name.'|'.serialize($tag->attributes).'|'.$slotFingerprint);
            $keyExport = var_export($staticKey, true);
            $innerCall = BladeCallEmitter::emitFunctionCall($tag, $path, 'memoized', $needsAwareStack, $usesThis, $isNestedSelf, $fn, null, $boundKeysPhp, $hoisted, $standardEcho);

            return implode('', [
                '<?php '.$rtInit,
                sprintf('if (! $__perfRt->observing && isset($__perfRt->memoStore->entries[%s])): echo $__perfRt->memoStore->entries[%s]; ', $keyExport, $keyExport),
                sprintf('elseif (($__perfMemoHit = $__perfRt->memoFetch(%s, %s, %s)) !== null): echo $__perfMemoHit; ', $keyExport, $nameExport, $pathExport),
                'else: ob_start(); ?>',
                $innerCall,
                sprintf('<?php $__perfMemoHtml = (string) ob_get_clean(); $__perfRt->memoPut(%s, $__perfMemoHtml); echo $__perfMemoHtml; endif; ?>', $keyExport),
            ]);
        }

        // 2. Single dynamic-attribute scalar memo fast-path (zero attr array & zero method call on scalar hit).
        if (! $persistent) {
            $singleDyn = self::findSingleDynamicAttr($tag);

            if ($singleDyn !== null) {
                return self::emitSingleDynamic(
                    $tag,
                    $singleDyn,
                    $path,
                    $fn,
                    $needsAwareStack,
                    $usesThis,
                    $isNestedSelf,
                    $hoisted,
                    $standardEcho,
                    $boundKeysPhp,
                    $slotFingerprint,
                    $rtInit,
                );
            }
        }

        // 3. General dynamic or persistent memo path.
        $attrPhp = AttributePhpEmitter::compile($tag->attributes);
        $innerCall = BladeCallEmitter::emitFunctionCall($tag, $path, 'memoized', $needsAwareStack, $usesThis, $isNestedSelf, $fn, '$__perfMemoAttrs', $boundKeysPhp, $hoisted, $standardEcho);
        $slotFpExport = var_export($slotFingerprint, true);

        return implode('', [
            '<?php '.$rtInit,
            sprintf('$__perfMemoAttrs = %s; ', $attrPhp),
            sprintf('$__perfMemoHit = $__perfRt->memoFetchFor(%s, $__perfMemoAttrs, %s, %s, $__perfMemoKey%s); ', $nameExport, $slotFpExport, $pathExport, $persistArg),
            'if ($__perfMemoHit !== null): echo $__perfMemoHit; ',
            'else: ob_start(); ?>',
            $innerCall,
            '<?php $__perfMemoHtml = (string) ob_get_clean(); ',
            sprintf('if ($__perfMemoKey !== null) { $__perfRt->memoPut($__perfMemoKey, $__perfMemoHtml%s); } ', $persistArg),
            'echo $__perfMemoHtml; endif; ?>',
        ]);
    }

    /**
     * Identify when a tag has exactly one dynamic non-`attributes` attribute and
     * all other attributes are unique static literals (no `rawAttr`, no duplicate `class`/`style`).
     *
     * @return array{index: int, name: string, expr: string}|null
     */
    private static function findSingleDynamicAttr(ComponentTag $tag): ?array
    {
        if ($tag->hasRawPhpAttributes) {
            return null;
        }

        $dynamic = null;
        $seenNames = [];

        foreach ($tag->attributes as $idx => $attr) {
            if ($attr['rawAttr'] || $attr['name'] === 'attributes') {
                return null;
            }

            if (isset($seenNames[$attr['name']])) {
                return null;
            }

            $seenNames[$attr['name']] = true;

            $isDynamic = ! $attr['boolean'] && ($attr['bound'] || $attr['short'] || ComponentTag::containsDynamicBlade($attr['value']));

            if (! $isDynamic) {
                continue;
            }

            if ($dynamic !== null) {
                return null;
            }

            $expr = ($attr['bound'] || $attr['short'])
                ? $attr['value']
                : AttributePhpEmitter::compileInterpolatedString($attr['value']);

            $dynamic = ['index' => $idx, 'name' => $attr['name'], 'expr' => $expr];
        }

        return $dynamic;
    }

    /**
     * @param  array{index: int, name: string, expr: string}  $singleDyn
     */
    private static function emitSingleDynamic(
        ComponentTag $tag,
        array $singleDyn,
        string $path,
        string $fn,
        bool $needsAwareStack,
        bool $usesThis,
        bool $isNestedSelf,
        bool $hoisted,
        bool $standardEcho,
        string $boundKeysPhp,
        string $slotFingerprint,
        string $rtInit,
    ): string {
        $staticAttrs = $tag->attributes;
        unset($staticAttrs[$singleDyn['index']]);

        $prefix = 'd1:'.hash('xxh128', $tag->name.'|'.$singleDyn['name'].'|'.serialize($staticAttrs).'|'.$slotFingerprint).':';
        $prefixStr = var_export($prefix.'s:', true);
        $prefixInt = var_export($prefix.'i:', true);
        $keyTrue = var_export($prefix.'b1', true);
        $keyFalse = var_export($prefix.'b0', true);
        $keyNull = var_export($prefix.'n', true);

        // Build attribute array reusing `$__perfMv` so the caller expression runs EXACTLY once.
        $attrEntries = [];

        foreach ($tag->attributes as $idx => $attr) {
            $k = var_export($attr['name'], true);

            if ($idx === $singleDyn['index']) {
                $attrEntries[] = $k.' => $__perfMv';
            } elseif ($attr['boolean']) {
                $attrEntries[] = $k.' => true';
            } else {
                $attrEntries[] = $k.' => '.var_export($attr['value'], true);
            }
        }

        $attrPhp = '['.implode(', ', $attrEntries).']';
        $nameExport = var_export($tag->name, true);
        $pathExport = var_export($path, true);
        $slotFpExport = var_export($slotFingerprint, true);
        $innerCall = BladeCallEmitter::emitFunctionCall($tag, $path, 'memoized', $needsAwareStack, $usesThis, $isNestedSelf, $fn, '$__perfMemoAttrs', $boundKeysPhp, $hoisted, $standardEcho);

        return implode('', [
            '<?php '.$rtInit,
            sprintf('$__perfMv = %s; ', $singleDyn['expr']),
            sprintf(
                '$__perfMemoKey = is_string($__perfMv) ? (strlen($__perfMv) <= 128 ? %s.$__perfMv : null) : (is_int($__perfMv) ? %s.$__perfMv : (is_bool($__perfMv) ? ($__perfMv ? %s : %s) : ($__perfMv === null ? %s : null))); ',
                $prefixStr,
                $prefixInt,
                $keyTrue,
                $keyFalse,
                $keyNull,
            ),
            'if (! $__perfRt->observing && $__perfMemoKey !== null && isset($__perfRt->memoStore->entries[$__perfMemoKey])): echo $__perfRt->memoStore->entries[$__perfMemoKey]; ',
            sprintf('elseif ($__perfMemoKey !== null && ($__perfMemoHit = $__perfRt->memoFetch($__perfMemoKey, %s, %s)) !== null): echo $__perfMemoHit; ', $nameExport, $pathExport),
            sprintf('else: $__perfMemoAttrs = %s; ', $attrPhp),
            sprintf(
                'if ($__perfMemoKey === null && ($__perfMemoHit = $__perfRt->memoFetchFor(%s, $__perfMemoAttrs, %s, %s, $__perfMemoKey)) !== null): echo $__perfMemoHit; ',
                $nameExport,
                $slotFpExport,
                $pathExport,
            ),
            'else: ob_start(); ?>',
            $innerCall,
            '<?php $__perfMemoHtml = (string) ob_get_clean(); ',
            'if ($__perfMemoKey !== null) { $__perfRt->memoPut($__perfMemoKey, $__perfMemoHtml); } ',
            'echo $__perfMemoHtml; endif; endif; ?>',
        ]);
    }
}

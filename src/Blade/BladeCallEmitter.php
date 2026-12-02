<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Emits compiled PHP call sites for memoized and direct-function `<x-...>` tags.
 *
 * Production fast-paths:
 * - Hoists `$__perfRt = BladeRuntime::instance()` and `function_exists` guards once
 *   per top-level template when invoked with `$hoisted = true`.
 * - Uses compile-time static memo keys + direct `$__perfRt->memoStore->entries` hits
 *   when `! $__perfRt->observing` and all inputs are static.
 * - Elides `ob_start()`/`ob_get_clean()` for both static slots AND single `{{ expr }}`
 *   echo slots when standard Laravel `e(%s)` echo compilation is active.
 * - Omits `pushData()`/`pushSlots()`/`popData()`, `beginCall()`/`endCall()`, and
 *   `try..finally` frames when `! $needsAwareStack` and `! $__perfRt->observing`.
 */
final readonly class BladeCallEmitter
{
    /**
     * Build a single top-of-template preamble that binds `$__perfRt` and ensures
     * every referenced component function is loaded once instead of per call site.
     *
     * @param  array<string, string>  $functions  functionName => sourcePath
     */
    public static function compilePreamble(array $functions): string
    {
        if ($functions === []) {
            return '';
        }

        $parts = ['<?php $__perfRt = \\Olgun\\PagePerformance\\Blade\\BladeRuntime::instance();'];

        foreach ($functions as $fn => $path) {
            $parts[] = sprintf(
                ' if (! function_exists(%s)) { require_once $__perfRt->compileFunction(%s); }',
                var_export($fn, true),
                var_export($path, true),
            );
        }

        $parts[] = ' ?>';

        return implode('', $parts);
    }

    public static function emitMemoized(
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

        // Compile-time static memo key fast-path (zero memoKey() & zero attr array allocation on hit).
        if (! $persistent && $tag->hasOnlyStaticInputs()) {
            $staticKey = 's:'.hash('xxh128', $tag->name.'|'.serialize($tag->attributes).'|'.$slotFingerprint);
            $keyExport = var_export($staticKey, true);
            $innerCall = self::emitFunctionCall($tag, $path, 'memoized', $needsAwareStack, $usesThis, $isNestedSelf, $fn, null, $boundKeysPhp, $hoisted, $standardEcho);

            return implode('', [
                '<?php '.$rtInit,
                sprintf('if (! $__perfRt->observing && isset($__perfRt->memoStore->entries[%s])): echo $__perfRt->memoStore->entries[%s]; ', $keyExport, $keyExport),
                sprintf('elseif (($__perfMemoHit = $__perfRt->memoFetch(%s, %s, %s)) !== null): echo $__perfMemoHit; ', $keyExport, $nameExport, $pathExport),
                'else: ob_start(); ?>',
                $innerCall,
                sprintf('<?php $__perfMemoHtml = (string) ob_get_clean(); $__perfRt->memoPut(%s, $__perfMemoHtml); echo $__perfMemoHtml; endif; ?>', $keyExport),
            ]);
        }

        $attrPhp = AttributePhpEmitter::compile($tag->attributes);
        $innerCall = self::emitFunctionCall($tag, $path, 'memoized', $needsAwareStack, $usesThis, $isNestedSelf, $fn, '$__perfMemoAttrs', $boundKeysPhp, $hoisted, $standardEcho);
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

    public static function emitFunctionCall(
        ComponentTag $tag,
        string $path,
        string $strategyName,
        bool $needsAwareStack,
        bool $usesThis,
        bool $isNestedSelf,
        ?string $fn = null,
        ?string $precomputedAttrs = null,
        ?string $precomputedBoundKeys = null,
        bool $hoisted = false,
        bool $standardEcho = false,
    ): string {
        $fn ??= BladeWrapper::functionName($path);
        $hash = substr($fn, strlen('perf_blade_'));
        $fnExport = var_export($fn, true);
        $pathExport = var_export($path, true);
        $nameExport = var_export($tag->name, true);
        $strategyExport = var_export($strategyName, true);
        $attrPhp = $precomputedAttrs ?? AttributePhpEmitter::compile($tag->attributes);
        $boundKeysPhp = $precomputedBoundKeys ?? AttributePhpEmitter::boundKeysPhp($tag->attributes);
        $boundArg = $boundKeysPhp !== '[]' ? ', '.$boundKeysPhp : '';
        $thisExpr = $usesThis ? '$__this ?? (isset($this) ? $this : null)' : 'null';

        $preamble = $hoisted
            ? '<?php '
            : sprintf(
                '<?php $__perfRt ??= \\Olgun\\PagePerformance\\Blade\\BladeRuntime::instance(); if (! function_exists(%s)) { require_once $__perfRt->compileFunction(%s); } ',
                $fnExport,
                $pathExport,
            );

        // Fast inline path: self-closing OR paired where every slot is static or a single `{{ expr }}` echo.
        if (! $needsAwareStack && ($tag->selfClosing || self::allSlotsInlineable($tag, $standardEcho))) {
            $slotsExpr = $tag->selfClosing ? '[]' : self::compileInlineSlotsArray($tag, $standardEcho);

            return $preamble.sprintf(
                'if (! $__perfRt->observing) { %s($__perfRt, [], %s, %s, %s%s); } else { $__perfRt->callObserved(%s, %s, %s, %s, %s, %s, %s%s); } ?>',
                $fn,
                $attrPhp,
                $slotsExpr,
                $thisExpr,
                $boundArg,
                $fnExport,
                $nameExport,
                $strategyExport,
                $pathExport,
                $attrPhp,
                $slotsExpr,
                $thisExpr,
                $boundArg,
            );
        }

        if ($tag->selfClosing) {
            return $preamble.sprintf(
                '$__perfAttrs = %s; $__perfRt->pushData($__perfAttrs); $__perfT0 = $__perfRt->observing ? $__perfRt->beginCall(%s, %s, %s) : 0; try { %s($__perfRt, [], $__perfAttrs, [], %s%s); } finally { $__perfRt->popData(); if ($__perfT0 !== 0) { $__perfRt->endCall($__perfT0, %s, %s); } } ?>',
                $attrPhp,
                $nameExport,
                $strategyExport,
                $pathExport,
                $fn,
                $thisExpr,
                $boundArg,
                $nameExport,
                $strategyExport,
            );
        }

        $slotsVar = '$__perfSlots_'.$hash;
        $slotsStackVar = '$__perfSlotsStack_'.$hash;
        $dataVar = '$__perfData_'.$hash;
        $dataStackVar = '$__perfDataStack_'.$hash;
        $timerVar = '$__perfT0_'.$hash;
        $timerStackVar = '$__perfT0Stack_'.$hash;

        $isRecursive = $isNestedSelf || str_contains($tag->defaultSlot, $fn);

        foreach ($tag->namedSlots as $slotData) {
            if ($isRecursive || str_contains($slotData['body'], $fn)) {
                $isRecursive = true;
                break;
            }
        }

        $parts = [$preamble];

        if ($isRecursive) {
            $parts[] = sprintf('if (isset(%s)) { %s[] = %s; } ', $slotsVar, $slotsStackVar, $slotsVar);
            if ($needsAwareStack) {
                $parts[] = sprintf('if (isset(%s)) { %s[] = %s; } ', $dataVar, $dataStackVar, $dataVar);
            }
            $parts[] = sprintf('if (isset(%s)) { %s[] = %s; } ', $timerVar, $timerStackVar, $timerVar);
        }

        if ($needsAwareStack) {
            $parts[] = sprintf('%s = $__perfRt->observing ? $__perfRt->beginCall(%s, %s, %s) : 0; ', $timerVar, $nameExport, $strategyExport, $pathExport);
            $parts[] = sprintf('%s = %s; %s = []; $__perfRt->pushData(%s); ?>', $dataVar, $attrPhp, $slotsVar, $dataVar);
        } else {
            $parts[] = sprintf('%s = []; ?>', $slotsVar);
        }

        foreach ($tag->namedSlots as $slotName => $slotData) {
            $slotAttrPhp = AttributePhpEmitter::compile($slotData['attributes'], escapeBound: true);
            $inlineExpr = self::inlineSlotContentExpr($slotData['body'], $standardEcho);

            if ($inlineExpr !== null) {
                $parts[] = sprintf('<?php %s[%s] = new \\Illuminate\\View\\ComponentSlot(%s, %s); ?>', $slotsVar, var_export($slotName, true), $inlineExpr, $slotAttrPhp);
            } else {
                $parts[] = '<?php ob_start(); ?>'.$slotData['body'].sprintf(
                    '<?php %s[%s] = new \\Illuminate\\View\\ComponentSlot(trim((string) ob_get_clean()), %s); ?>',
                    $slotsVar,
                    var_export($slotName, true),
                    $slotAttrPhp,
                );
            }
        }

        if (! isset($tag->namedSlots['slot'])) {
            $inlineDefault = self::inlineSlotContentExpr($tag->defaultSlot, $standardEcho);

            if ($inlineDefault !== null) {
                $parts[] = sprintf('<?php %s[\'slot\'] = new \\Illuminate\\View\\ComponentSlot(%s); ', $slotsVar, $inlineDefault);
            } else {
                $parts[] = '<?php ob_start(); ?>'.$tag->defaultSlot.sprintf(
                    '<?php %s[\'slot\'] = new \\Illuminate\\View\\ComponentSlot(trim((string) ob_get_clean())); ',
                    $slotsVar,
                );
            }
        } else {
            $parts[] = '<?php ';
        }

        if (! $needsAwareStack) {
            $cleanup = $isRecursive
                ? sprintf('if (! empty(%1$s)) { %2$s = array_pop(%1$s); } else { unset(%2$s); } ', $slotsStackVar, $slotsVar)
                : sprintf('unset(%s); ', $slotsVar);
            $parts[] = sprintf(
                'if (! $__perfRt->observing) { %s($__perfRt, [], %s, %s, %s%s); %s} else { try { $__perfRt->callObserved(%s, %s, %s, %s, %s, %s, %s%s); } finally { %s} } ?>',
                $fn,
                $attrPhp,
                $slotsVar,
                $thisExpr,
                $boundArg,
                $cleanup,
                $fnExport,
                $nameExport,
                $strategyExport,
                $pathExport,
                $attrPhp,
                $slotsVar,
                $thisExpr,
                $boundArg,
                $cleanup,
            );

            return implode('', $parts);
        }

        $parts[] = sprintf('$__perfRt->pushSlots(%s); ', $slotsVar);
        $parts[] = sprintf(
            'try { %s($__perfRt, [], %s, %s, %s%s); } finally { $__perfRt->popData(); if (%s !== 0) { $__perfRt->endCall(%s, %s, %s); } ',
            $fn,
            $dataVar,
            $slotsVar,
            $thisExpr,
            $boundArg,
            $timerVar,
            $timerVar,
            $nameExport,
            $strategyExport,
        );

        if ($isRecursive) {
            $parts[] = sprintf('if (! empty(%s)) { %s = array_pop(%s); } else { unset(%s); } ', $timerStackVar, $timerVar, $timerStackVar, $timerVar);
            $parts[] = sprintf('if (! empty(%s)) { %s = array_pop(%s); } else { unset(%s); } ', $slotsStackVar, $slotsVar, $slotsStackVar, $slotsVar);
            $parts[] = sprintf('if (! empty(%s)) { %s = array_pop(%s); } else { unset(%s); } } ?>', $dataStackVar, $dataVar, $dataStackVar, $dataVar);
        } else {
            $parts[] = sprintf('unset(%s, %s, %s); } ?>', $timerVar, $slotsVar, $dataVar);
        }

        return implode('', $parts);
    }

    /**
     * Return a direct PHP string expression for a slot body that needs no `ob_start()`,
     * or null when the slot contains directives/mixed markup requiring output buffering.
     */
    private static function inlineSlotContentExpr(string $body, bool $standardEcho): ?string
    {
        if (self::isStaticSlotBody($body)) {
            return var_export(trim($body), true);
        }

        if ($standardEcho && preg_match('/^\s*\{\{\s*(.+?)\s*\}\}\s*$/s', $body, $m) === 1) {
            $expr = $m[1];

            if (
                ! str_starts_with($expr, '--')
                && ! str_contains($expr, '{{')
                && ! str_contains($expr, '}}')
                && ! str_contains($expr, '<?')
                && ! str_contains($expr, '//')
                && ! str_contains($expr, '/*')
                && ! str_contains($expr, '#')
                && ! str_contains($expr, ';')
            ) {
                return 'trim(e('.$expr.'))';
            }
        }

        return null;
    }

    private static function isStaticSlotBody(string $body): bool
    {
        return ! str_contains($body, '<x-')
            && ! str_contains($body, '<livewire:')
            && ! str_contains($body, '@@')
            && ! ComponentTag::containsDynamicBlade($body)
            && preg_match('/<[a-zA-Z][\w-]*:/', $body) !== 1;
    }

    private static function allSlotsInlineable(ComponentTag $tag, bool $standardEcho): bool
    {
        if (! isset($tag->namedSlots['slot']) && self::inlineSlotContentExpr($tag->defaultSlot, $standardEcho) === null) {
            return false;
        }

        foreach ($tag->namedSlots as $slotData) {
            if (self::inlineSlotContentExpr($slotData['body'], $standardEcho) === null) {
                return false;
            }
        }

        return true;
    }

    private static function compileInlineSlotsArray(ComponentTag $tag, bool $standardEcho): string
    {
        if ($tag->namedSlots === [] && trim($tag->defaultSlot) === '') {
            return '[]';
        }

        $entries = [];

        foreach ($tag->namedSlots as $slotName => $slotData) {
            $slotAttrPhp = AttributePhpEmitter::compile($slotData['attributes'], escapeBound: true);
            $contentExpr = self::inlineSlotContentExpr($slotData['body'], $standardEcho) ?? "''";
            $entries[] = sprintf(
                '%s => new \\Illuminate\\View\\ComponentSlot(%s, %s)',
                var_export($slotName, true),
                $contentExpr,
                $slotAttrPhp,
            );
        }

        if (! isset($tag->namedSlots['slot'])) {
            $contentExpr = self::inlineSlotContentExpr($tag->defaultSlot, $standardEcho) ?? "''";
            $entries[] = sprintf("'slot' => new \\Illuminate\\View\\ComponentSlot(%s)", $contentExpr);
        }

        return '['.implode(', ', $entries).']';
    }
}

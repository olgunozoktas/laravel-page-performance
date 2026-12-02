<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Contracts\Support\DeferringDisplayableValue;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\EncodedHtmlString;
use PhpToken;

/**
 * Token-verified compiled-echo and zero-Bag `$attributes` rewriter for compiled
 * anonymous Blade components.
 *
 * - Rewrites standard `echo e(...)` calls to a fast scalar escaper that skips
 *   Laravel 13's per-echo `new EncodedHtmlString` + closure allocation while
 *   honoring custom `EncodedHtmlString::encodeUsing()` callbacks and `Htmlable`.
 * - Rewrites `echo e($slot);` to direct `echo $slot->toHtml();` when `$slot` is
 *   guaranteed to be a `ComponentSlot` and never reassigned in the body.
 * - Eliminates both `BladeAttributeBag` allocations when every `$attributes`
 *   reference in the body is either `echo e($attributes);` or
 *   `echo e($attributes->merge(['class' => 'literal']));`.
 */
final readonly class BladeEscaper
{
    public static function callablePhp(): string
    {
        return class_exists(EncodedHtmlString::class)
            ? '\\Olgun\\PagePerformance\\Blade\\EncodedHtmlEscaper::escape'
            : '\\Olgun\\PagePerformance\\Blade\\BladeEscaper::escape';
    }

    public static function escape(mixed $value, bool $doubleEncode = true): string
    {
        if (class_exists(EncodedHtmlString::class)) {
            return EncodedHtmlEscaper::escape($value, $doubleEncode);
        }

        if (is_string($value)) {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $doubleEncode);
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value === null) {
            return '';
        }

        if ($value instanceof Htmlable && ! $value instanceof DeferringDisplayableValue) {
            return $value->toHtml();
        }

        /** @var \BackedEnum|DeferringDisplayableValue|Htmlable|float|int|string|null $value */
        return e($value, $doubleEncode);
    }

    /**
     * Rewrite `echo e(...)` tokens in a compiled Blade body to use the fast
     * escaper (and direct `$slot->toHtml()` when `$canDirectSlotHtml` is true).
     */
    public static function rewriteCompiledBody(string $compiledBody, bool $canDirectSlotHtml, bool $standardEcho): string
    {
        if (! $standardEcho || ! str_contains($compiledBody, 'e(')) {
            return $compiledBody;
        }

        $tokens = array_values(PhpToken::tokenize($compiledBody));
        $count = count($tokens);
        $escaper = self::callablePhp();
        $out = '';

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is(T_ECHO)) {
                $fnIdx = self::nextSig($tokens, $i + 1);
                $openIdx = $fnIdx !== null ? self::nextSig($tokens, $fnIdx + 1) : null;

                if (
                    $fnIdx !== null
                    && $openIdx !== null
                    && $tokens[$fnIdx]->is(T_STRING)
                    && $tokens[$fnIdx]->text === 'e'
                    && $tokens[$openIdx]->text === '('
                ) {
                    // Check exact `echo e($slot);` pattern for direct `$slot->toHtml()`.
                    if ($canDirectSlotHtml) {
                        $argIdx = self::nextSig($tokens, $openIdx + 1);
                        $closeIdx = $argIdx !== null ? self::nextSig($tokens, $argIdx + 1) : null;
                        $semiIdx = $closeIdx !== null ? self::nextSig($tokens, $closeIdx + 1) : null;

                        if (
                            $argIdx !== null
                            && $closeIdx !== null
                            && $semiIdx !== null
                            && $tokens[$argIdx]->is(T_VARIABLE)
                            && $tokens[$argIdx]->text === '$slot'
                            && $tokens[$closeIdx]->text === ')'
                            && $tokens[$semiIdx]->text === ';'
                        ) {
                            $out .= 'echo $slot->toHtml();';
                            $i = $semiIdx;

                            continue;
                        }
                    }

                    // Rewrite `echo e(` -> `echo <escaper>(` preserving whitespace between `echo` and `e`.
                    for ($k = $i; $k < $fnIdx; $k++) {
                        $out .= $tokens[$k]->text;
                    }

                    $out .= $escaper;
                    $i = $fnIdx;

                    continue;
                }
            }

            $out .= $token->text;
        }

        return $out;
    }

    /**
     * If EVERY `$attributes` reference in `$compiledBody` is either
     * `echo e($attributes);` or `echo e($attributes->merge(['class' => 'literal']));`,
     * return a rewritten body that renders directly from `$__attributes` with zero
     * `BladeAttributeBag` allocations; otherwise return null.
     */
    public static function tryEliminateAttributeBag(string $compiledBody): ?string
    {
        if (! str_contains($compiledBody, '$attributes')) {
            return null;
        }

        $tokens = array_values(PhpToken::tokenize($compiledBody));
        $count = count($tokens);
        $out = '';
        $replacedAny = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            // Any bare `$attributes` occurrence that was NOT consumed by a matched `echo e(...)` aborts.
            if ($token->is(T_VARIABLE) && $token->text === '$attributes') {
                return null;
            }

            if ($token->is(T_ECHO)) {
                $match = self::matchEchoAttributes($tokens, $i);

                if ($match !== null) {
                    $out .= $match['php'];
                    $i = $match['endIndex'];
                    $replacedAny = true;

                    continue;
                }
            }

            $out .= $token->text;
        }

        return $replacedAny ? $out : null;
    }

    /**
     * Match `echo e($attributes);` or `echo e($attributes->merge(['class' => 'literal']));`.
     *
     * @param  list<PhpToken>  $tokens
     * @return array{php: string, endIndex: int}|null
     */
    private static function matchEchoAttributes(array $tokens, int $echoIdx): ?array
    {
        $fnIdx = self::nextSig($tokens, $echoIdx + 1);

        if ($fnIdx === null || ! $tokens[$fnIdx]->is(T_STRING) || $tokens[$fnIdx]->text !== 'e') {
            return null;
        }

        $openIdx = self::nextSig($tokens, $fnIdx + 1);
        $varIdx = $openIdx !== null ? self::nextSig($tokens, $openIdx + 1) : null;

        if (
            $openIdx === null
            || $varIdx === null
            || $tokens[$openIdx]->text !== '('
            || ! $tokens[$varIdx]->is(T_VARIABLE)
            || $tokens[$varIdx]->text !== '$attributes'
        ) {
            return null;
        }

        $afterVar = self::nextSig($tokens, $varIdx + 1);

        if ($afterVar === null) {
            return null;
        }

        // Case 1: `echo e($attributes);`
        if ($tokens[$afterVar]->text === ')') {
            $semiIdx = self::nextSig($tokens, $afterVar + 1);

            if ($semiIdx !== null && $tokens[$semiIdx]->text === ';') {
                return [
                    'php' => 'echo \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag::renderRaw($__attributes);',
                    'endIndex' => $semiIdx,
                ];
            }

            return null;
        }

        // Case 2: `echo e($attributes->merge(['class' => 'literal']));`
        if (! $tokens[$afterVar]->is(T_OBJECT_OPERATOR)) {
            return null;
        }

        $methodIdx = self::nextSig($tokens, $afterVar + 1);
        $mOpenIdx = $methodIdx !== null ? self::nextSig($tokens, $methodIdx + 1) : null;
        $arrOpenIdx = $mOpenIdx !== null ? self::nextSig($tokens, $mOpenIdx + 1) : null;
        $keyIdx = $arrOpenIdx !== null ? self::nextSig($tokens, $arrOpenIdx + 1) : null;
        $arrowIdx = $keyIdx !== null ? self::nextSig($tokens, $keyIdx + 1) : null;
        $valIdx = $arrowIdx !== null ? self::nextSig($tokens, $arrowIdx + 1) : null;

        if (
            $methodIdx === null
            || $mOpenIdx === null
            || $arrOpenIdx === null
            || $keyIdx === null
            || $arrowIdx === null
            || $valIdx === null
            || ! $tokens[$methodIdx]->is(T_STRING)
            || $tokens[$methodIdx]->text !== 'merge'
            || $tokens[$mOpenIdx]->text !== '('
            || $tokens[$arrOpenIdx]->text !== '['
            || ! $tokens[$keyIdx]->is(T_CONSTANT_ENCAPSED_STRING)
            || ($tokens[$keyIdx]->text !== "'class'" && $tokens[$keyIdx]->text !== '"class"')
            || ! $tokens[$arrowIdx]->is(T_DOUBLE_ARROW)
            || ! $tokens[$valIdx]->is(T_CONSTANT_ENCAPSED_STRING)
        ) {
            return null;
        }

        $afterVal = self::nextSig($tokens, $valIdx + 1);

        // Allow optional trailing comma inside `['class' => '...',]`.
        if ($afterVal !== null && $tokens[$afterVal]->text === ',') {
            $afterVal = self::nextSig($tokens, $afterVal + 1);
        }

        $mCloseIdx = $afterVal !== null && $tokens[$afterVal]->text === ']' ? self::nextSig($tokens, $afterVal + 1) : null;
        $eCloseIdx = $mCloseIdx !== null && $tokens[$mCloseIdx]->text === ')' ? self::nextSig($tokens, $mCloseIdx + 1) : null;
        $semiIdx = $eCloseIdx !== null && $tokens[$eCloseIdx]->text === ')' ? self::nextSig($tokens, $eCloseIdx + 1) : null;

        if ($semiIdx === null || $tokens[$semiIdx]->text !== ';') {
            return null;
        }

        $literalClass = $tokens[$valIdx]->text;

        return [
            'php' => sprintf(
                'echo \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag::renderWithClass($__attributes, %s);',
                $literalClass,
            ),
            'endIndex' => $semiIdx,
        ];
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function nextSig(array $tokens, int $start): ?int
    {
        $count = count($tokens);

        for ($i = $start; $i < $count; $i++) {
            if (! $tokens[$i]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                return $i;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Contracts\Support\DeferringDisplayableValue;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\EncodedHtmlString;
use PhpToken;

/**
 * Token-verified compiled-echo and echo-only `$slot` rewriter for compiled
 * anonymous Blade components.
 *
 * - Rewrites standard `echo e(...)` calls to a fast scalar escaper that skips
 *   Laravel 13's per-echo `new EncodedHtmlString` + closure allocation while
 *   honoring custom `EncodedHtmlString::encodeUsing()` callbacks and `Htmlable`.
 * - Detects echo-only `$slot` components (`isSlotEchoOnly()`) so callers can
 *   pass raw HTML strings with zero `BladeSlot` or `['slot' => ...]` allocations.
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
        // Decided once per process: on Laravel 12 each class_exists() call ran the autoloader for a missing class.
        static $encoded = null;
        $encoded ??= class_exists(EncodedHtmlString::class);

        if ($encoded) {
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
     * Return true iff EVERY `$slot` token in `$compiledBody` is an exact
     * `echo e($slot);` (when `$standardEcho` is true) or `echo $slot;` statement,
     * with no property/method access, assignment, `isset()`, or other reads.
     */
    public static function isSlotEchoOnly(string $compiledBody, bool $standardEcho): bool
    {
        if (! str_contains($compiledBody, '$slot')) {
            return false;
        }

        $tokens = array_values(PhpToken::tokenize($compiledBody));
        $count = count($tokens);
        $seenSlot = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is(T_VARIABLE) && $token->text === '$slot') {
                return false;
            }

            if ($token->is(T_ECHO)) {
                $endIdx = self::matchEchoSlot($tokens, $i, $standardEcho);

                if ($endIdx !== null) {
                    $seenSlot = true;
                    $i = $endIdx;
                }
            }
        }

        return $seenSlot;
    }

    /**
     * Match either Laravel's stock `e(` call or our fast escaper callable
     * (`\Olgun\PagePerformance\Blade\EncodedHtmlEscaper::escape(` / `BladeEscaper::escape(`)
     * starting at `$startIdx`.
     *
     * @param  list<PhpToken>  $tokens
     * @return array{openIdx: int, endNameIdx: int, isFast: bool}|null
     */
    public static function matchStandardEscaperCall(array $tokens, int $startIdx): ?array
    {
        $tok = $tokens[$startIdx] ?? null;

        if ($tok === null) {
            return null;
        }

        if ($tok->is(T_STRING) && $tok->text === 'e') {
            $openIdx = self::nextSig($tokens, $startIdx + 1);

            return ($openIdx !== null && $tokens[$openIdx]->text === '(')
                ? ['openIdx' => $openIdx, 'endNameIdx' => $startIdx, 'isFast' => false]
                : null;
        }

        if ($tok->is(T_NAME_FULLY_QUALIFIED)) {
            $colonIdx = self::nextSig($tokens, $startIdx + 1);
            $methodIdx = $colonIdx !== null ? self::nextSig($tokens, $colonIdx + 1) : null;
            $openIdx = $methodIdx !== null ? self::nextSig($tokens, $methodIdx + 1) : null;

            if (
                $colonIdx !== null
                && $methodIdx !== null
                && $openIdx !== null
                && $tokens[$colonIdx]->is(T_DOUBLE_COLON)
                && $tokens[$methodIdx]->is(T_STRING)
                && $tokens[$methodIdx]->text === 'escape'
                && $tokens[$openIdx]->text === '('
                && ($tok->text.'::escape') === self::callablePhp()
            ) {
                return ['openIdx' => $openIdx, 'endNameIdx' => $methodIdx, 'isFast' => true];
            }
        }

        return null;
    }

    /**
     * Rewrite `echo e(...)` tokens in a compiled Blade body to use the fast
     * escaper (and direct `echo $slot;` or `echo $slot->toHtml();` for unmodified
     * `{{ $slot }}` echoes).
     */
    public static function rewriteCompiledBody(
        string $compiledBody,
        bool $canDirectSlotHtml,
        bool $standardEcho,
        bool $slotIsRawString = false,
    ): string {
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
                $call = $fnIdx !== null ? self::matchStandardEscaperCall($tokens, $fnIdx) : null;

                if ($fnIdx !== null && $call !== null) {
                    $openIdx = $call['openIdx'];

                    if ($slotIsRawString || $canDirectSlotHtml) {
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
                            $out .= $slotIsRawString ? 'echo $slot;' : 'echo $slot->toHtml();';
                            $i = $semiIdx;

                            continue;
                        }
                    }

                    if (! $call['isFast']) {
                        // Rewrite `echo e(` -> `echo <escaper>(` preserving whitespace between `echo` and `e`.
                        for ($k = $i; $k < $fnIdx; $k++) {
                            $out .= $tokens[$k]->text;
                        }

                        $out .= $escaper;
                        $i = $call['endNameIdx'];

                        continue;
                    }
                }
            }

            $out .= $token->text;
        }

        return $out;
    }

    public static function tryEliminateAttributeBag(string $compiledBody): ?string
    {
        return BladeAttributeRenderer::tryEliminateAttributeBag($compiledBody);
    }

    /**
     * Match `echo e($slot);` (when `$standardEcho`) or `echo $slot;`.
     *
     * @param  list<PhpToken>  $tokens
     */
    private static function matchEchoSlot(array $tokens, int $echoIdx, bool $standardEcho): ?int
    {
        $first = self::nextSig($tokens, $echoIdx + 1);

        if ($first === null) {
            return null;
        }

        // `echo $slot;` (from `{!! $slot !!}`)
        if ($tokens[$first]->is(T_VARIABLE) && $tokens[$first]->text === '$slot') {
            $semi = self::nextSig($tokens, $first + 1);

            return ($semi !== null && $tokens[$semi]->text === ';') ? $semi : null;
        }

        // `echo e($slot);` or `echo <FastEscaper>::escape($slot);` (from `{{ $slot }}`)
        if (! $standardEcho) {
            return null;
        }

        $call = self::matchStandardEscaperCall($tokens, $first);

        if ($call === null) {
            return null;
        }

        $open = $call['openIdx'];
        $arg = self::nextSig($tokens, $open + 1);
        $close = $arg !== null ? self::nextSig($tokens, $arg + 1) : null;
        $semi = $close !== null ? self::nextSig($tokens, $close + 1) : null;

        if (
            $arg !== null
            && $close !== null
            && $semi !== null
            && $tokens[$arg]->is(T_VARIABLE)
            && $tokens[$arg]->text === '$slot'
            && $tokens[$close]->text === ')'
            && $tokens[$semi]->text === ';'
        ) {
            return $semi;
        }

        return null;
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

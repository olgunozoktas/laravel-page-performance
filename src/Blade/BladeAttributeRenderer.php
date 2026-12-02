<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use PhpToken;

/**
 * Zero-Bag `$attributes` rewriter and direct HTML attribute renderer for
 * compiled direct-props Blade components.
 *
 * Eliminates both the initial and merged `BladeAttributeBag` allocations when
 * every `$attributes` reference in a component body is `echo e($attributes);`
 * or `echo e($attributes->merge([...]));` with static-literal defaults, while
 * matching Laravel's `ComponentAttributeBag::merge()` key order, `class`/`style`
 * deduplication & spacing, boolean attribute rules, and HTML escaping.
 */
final readonly class BladeAttributeRenderer
{
    /**
     * If EVERY `$attributes` reference in `$compiledBody` is either
     * `echo e($attributes);` or `echo e($attributes->merge([...]));` with static
     * literal defaults, return a rewritten body that renders directly from
     * `$__attributes` with zero `BladeAttributeBag` allocations; else null.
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
     * Render a raw attribute array directly to an HTML attribute string.
     *
     * @param  array<array-key, mixed>  $attributes
     */
    public static function renderRaw(array $attributes): string
    {
        return self::renderArray($attributes);
    }

    /**
     * Render `$attributes->merge(['class' => $defaultClass])` directly to an HTML
     * attribute string with `class` emitted first.
     *
     * @param  array<array-key, mixed>  $attributes
     */
    public static function renderWithClass(array $attributes, string $defaultClass): string
    {
        if (strpbrk($defaultClass, '&"\'<>') !== false) {
            $defaultClass = htmlspecialchars($defaultClass, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
        }

        $rawExisting = $attributes['class'] ?? '';
        $existing = is_string($rawExisting)
            ? $rawExisting
            : (is_scalar($rawExisting) || $rawExisting instanceof \Stringable ? (string) $rawExisting : '');
        $mergedClass = $defaultClass === ''
            ? $existing
            : ($existing === '' || $existing === $defaultClass ? $defaultClass : $defaultClass.' '.$existing);
        $trimmedClass = trim($mergedClass);
        $escapedClass = str_contains($trimmedClass, '"') ? str_replace('"', '\\"', $trimmedClass) : $trimmedClass;
        $out = 'class="'.$escapedClass.'"';

        foreach ($attributes as $key => $value) {
            if ($key === 'class' || $value === false || $value === null) {
                continue;
            }

            $out .= ' '.self::formatEntry((string) $key, $value);
        }

        return $out;
    }

    /**
     * Render `$attributes->merge($defaults)` for any static-literal defaults array
     * (e.g. `['type' => 'button', 'class' => 'btn', 'disabled' => false]`) with
     * zero `BladeAttributeBag` allocations and 100% Laravel parity.
     *
     * @param  array<array-key, mixed>  $attributes
     * @param  array<string, string|int|float|bool|null>  $defaults
     */
    public static function renderMerged(array $attributes, array $defaults, bool $defaultsEscaped = false): string
    {
        if ($defaultsEscaped) {
            /** @var array<array-key, mixed> $result */
            $result = $defaults;
        } else {
            /** @var array<array-key, mixed> $result */
            $result = [];

            foreach ($defaults as $key => $value) {
                if (is_string($value)) {
                    $result[$key] = strpbrk($value, '&"\'<>') === false
                        ? $value
                        : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
                } elseif (is_int($value) || is_float($value)) {
                    $result[$key] = (string) $value;
                } else {
                    $result[$key] = $value;
                }
            }
        }

        if ($attributes === []) {
            return self::renderArray($result);
        }

        /** @var array<array-key, mixed> $nonAppendable */
        $nonAppendable = [];

        foreach ($attributes as $key => $value) {
            if ($key !== 'class' && $key !== 'style') {
                $nonAppendable[$key] = $value;

                continue;
            }

            $defaultsValue = $result[$key] ?? '';
            $valueStr = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
            $defaultsStr = is_scalar($defaultsValue) || $defaultsValue instanceof \Stringable ? (string) $defaultsValue : '';

            if ($key === 'style') {
                if ($valueStr !== '') {
                    $valueStr = rtrim($valueStr, ';').';';
                }

                if ($defaultsStr !== '') {
                    $defaultsStr = rtrim($defaultsStr, ';').';';
                }
            }

            if ($defaultsStr === '') {
                $result[$key] = $valueStr;
            } elseif ($valueStr === '' || $valueStr === $defaultsStr) {
                $result[$key] = $defaultsStr;
            } else {
                $result[$key] = $defaultsStr.' '.$valueStr;
            }
        }

        foreach ($nonAppendable as $key => $value) {
            $result[$key] = $value;
        }

        return self::renderArray($result);
    }

    /**
     * Match `echo e($attributes);` or `echo e($attributes->merge([...]));`
     * with static-literal key/value pairs.
     *
     * @param  list<PhpToken>  $tokens
     * @return array{php: string, endIndex: int}|null
     */
    private static function matchEchoAttributes(array $tokens, int $echoIdx): ?array
    {
        $fnIdx = self::nextSig($tokens, $echoIdx + 1);
        $openIdx = $fnIdx !== null ? self::nextSig($tokens, $fnIdx + 1) : null;
        $varIdx = $openIdx !== null ? self::nextSig($tokens, $openIdx + 1) : null;

        if ($fnIdx === null || $openIdx === null || $varIdx === null
            || ! $tokens[$fnIdx]->is(T_STRING) || $tokens[$fnIdx]->text !== 'e'
            || $tokens[$openIdx]->text !== '('
            || ! $tokens[$varIdx]->is(T_VARIABLE) || $tokens[$varIdx]->text !== '$attributes') {
            return null;
        }

        $afterVar = self::nextSig($tokens, $varIdx + 1);

        if ($afterVar === null) {
            return null;
        }

        if ($tokens[$afterVar]->text === ')') {
            $semiIdx = self::nextSig($tokens, $afterVar + 1);

            return ($semiIdx !== null && $tokens[$semiIdx]->text === ';')
                ? ['php' => 'echo \\Olgun\\PagePerformance\\Blade\\BladeAttributeRenderer::renderRaw($__attributes);', 'endIndex' => $semiIdx]
                : null;
        }

        if (! $tokens[$afterVar]->is(T_OBJECT_OPERATOR)) {
            return null;
        }

        $methodIdx = self::nextSig($tokens, $afterVar + 1);
        $mOpenIdx = $methodIdx !== null ? self::nextSig($tokens, $methodIdx + 1) : null;
        $arrOpenIdx = $mOpenIdx !== null ? self::nextSig($tokens, $mOpenIdx + 1) : null;

        if ($methodIdx === null || $mOpenIdx === null || $arrOpenIdx === null
            || ! $tokens[$methodIdx]->is(T_STRING) || $tokens[$methodIdx]->text !== 'merge'
            || $tokens[$mOpenIdx]->text !== '(' || $tokens[$arrOpenIdx]->text !== '[') {
            return null;
        }

        $parsed = self::parseLiteralMergeArray($tokens, $arrOpenIdx);
        $mCloseIdx = $parsed !== null ? self::nextSig($tokens, $parsed['arrCloseIdx'] + 1) : null;
        $eCloseIdx = $mCloseIdx !== null && $tokens[$mCloseIdx]->text === ')' ? self::nextSig($tokens, $mCloseIdx + 1) : null;
        $semiIdx = $eCloseIdx !== null && $tokens[$eCloseIdx]->text === ')' ? self::nextSig($tokens, $eCloseIdx + 1) : null;

        if ($parsed === null || $semiIdx === null || $tokens[$semiIdx]->text !== ';') {
            return null;
        }

        $entries = $parsed['entries'];

        if ($entries === []) {
            return ['php' => 'echo \\Olgun\\PagePerformance\\Blade\\BladeAttributeRenderer::renderMerged($__attributes, [], true);', 'endIndex' => $semiIdx];
        }

        if (count($entries) === 1 && ($entries[0]['key'] === "'class'" || $entries[0]['key'] === '"class"') && $entries[0]['isString']) {
            return ['php' => sprintf('echo \\Olgun\\PagePerformance\\Blade\\BladeAttributeRenderer::renderWithClass($__attributes, %s);', $entries[0]['val']), 'endIndex' => $semiIdx];
        }

        $pairs = [];
        $allClean = true;

        foreach ($entries as $e) {
            $pairs[] = $e['key'].' => '.$e['val'];

            if ($e['isString'] && strpbrk(substr($e['val'], 1, -1), '&"\'<>\\') !== false) {
                $allClean = false;
            }
        }

        return [
            'php' => sprintf('echo \\Olgun\\PagePerformance\\Blade\\BladeAttributeRenderer::renderMerged($__attributes, [%s]%s);', implode(', ', $pairs), $allClean ? ', true' : ''),
            'endIndex' => $semiIdx,
        ];
    }

    /**
     * Parse `[ 'key' => literal, ... ]` starting at `[`.
     *
     * @param  list<PhpToken>  $tokens
     * @return array{entries: list<array{key: string, val: string, isString: bool}>, arrCloseIdx: int}|null
     */
    private static function parseLiteralMergeArray(array $tokens, int $arrOpenIdx): ?array
    {
        /** @var list<array{key: string, val: string, isString: bool}> $entries */
        $entries = [];
        $cursor = self::nextSig($tokens, $arrOpenIdx + 1);

        while ($cursor !== null) {
            if ($tokens[$cursor]->text === ']') {
                return ['entries' => $entries, 'arrCloseIdx' => $cursor];
            }

            if (! $tokens[$cursor]->is(T_CONSTANT_ENCAPSED_STRING)) {
                return null;
            }

            $arrowIdx = self::nextSig($tokens, $cursor + 1);
            $valIdx = $arrowIdx !== null ? self::nextSig($tokens, $arrowIdx + 1) : null;

            if ($arrowIdx === null || $valIdx === null || ! $tokens[$arrowIdx]->is(T_DOUBLE_ARROW)) {
                return null;
            }

            $valToken = $tokens[$valIdx];
            $isStr = $valToken->is(T_CONSTANT_ENCAPSED_STRING);
            $isLiteral = $isStr
                || $valToken->is([T_LNUMBER, T_DNUMBER])
                || ($valToken->is(T_STRING) && in_array(strtolower($valToken->text), ['true', 'false', 'null'], true));

            if (! $isLiteral) {
                return null;
            }

            $entries[] = ['key' => $tokens[$cursor]->text, 'val' => $valToken->text, 'isString' => $isStr];
            $afterVal = self::nextSig($tokens, $valIdx + 1);

            if ($afterVal === null) {
                return null;
            }

            if ($tokens[$afterVal]->text === ',') {
                $cursor = self::nextSig($tokens, $afterVal + 1);

                continue;
            }

            return $tokens[$afterVal]->text === ']'
                ? ['entries' => $entries, 'arrCloseIdx' => $afterVal]
                : null;
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     */
    private static function renderArray(array $attributes): string
    {
        $out = '';

        foreach ($attributes as $key => $value) {
            if ($value === false || $value === null) {
                continue;
            }

            $entry = self::formatEntry((string) $key, $value);
            $out .= ($out === '' ? '' : ' ').$entry;
        }

        return $out;
    }

    private static function formatEntry(string $key, mixed $value): string
    {
        if ($value === true) {
            $value = ($key === 'x-data' || str_starts_with($key, 'wire:')) ? '' : $key;
        }

        if (is_string($value) && str_starts_with($value, '__PERF_FOLD_') && FoldPlaceholderEngine::isPlaceholder($value)) {
            return '[PERF_ATTR:'.$value.':'.$key.']';
        }

        $str = is_string($value) ? $value : (is_scalar($value) || $value instanceof \Stringable ? (string) $value : '');
        $trimmed = trim($str);
        $escaped = str_contains($trimmed, '"') ? str_replace('"', '\\"', $trimmed) : $trimmed;

        return $key.'="'.$escaped.'"';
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

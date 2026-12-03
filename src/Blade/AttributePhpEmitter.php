<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Emits PHP attribute array expressions for compiled `<x-...>` component calls.
 */
final readonly class AttributePhpEmitter
{
    /**
     * @param  list<array{name: string, value: string, bound: bool, short: bool, boolean: bool, rawAttr: bool}>  $attributes
     * @param  array<string, true>  $rawKeys  bound keys that `$escapeBound` leaves raw (the component's `@props` keys)
     */
    public static function compile(array $attributes, bool $escapeBound = false, array $rawKeys = []): string
    {
        if ($attributes === []) {
            return '[]';
        }

        $entries = [];
        $hasMerge = false;
        /** @var array<string, int> $appendableIndex */
        $appendableIndex = [];

        foreach ($attributes as $attr) {
            if ($attr['rawAttr']) {
                $hasMerge = true;
                $entries[] = '($attributes instanceof \\Illuminate\\View\\ComponentAttributeBag ? $attributes->getAttributes() : [])';

                continue;
            }

            $key = var_export($attr['name'], true);

            if ($attr['boolean']) {
                $valPhp = 'true';
            } elseif ($attr['bound'] || $attr['short']) {
                $valPhp = $escapeBound && $attr['name'] !== 'attributes' && $attr['value'] !== 'true' && ! is_numeric($attr['value']) && ! isset($rawKeys[$attr['name']])
                    ? '\\Illuminate\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('.$attr['value'].')'
                    : $attr['value'];
            } else {
                $valPhp = self::compileInterpolatedString($attr['value']);
            }

            // Combine duplicate `class` or `style` attributes on the same tag (e.g. `class="base" @class([...])`).
            if (! $hasMerge && ($attr['name'] === 'class' || $attr['name'] === 'style') && isset($appendableIndex[$attr['name']])) {
                $idx = $appendableIndex[$attr['name']];
                $prevEntry = $entries[$idx];
                $prefix = $key.' => ';
                $prevVal = str_starts_with($prevEntry, $prefix) ? substr($prevEntry, strlen($prefix)) : "''";

                $combined = $attr['name'] === 'style'
                    ? sprintf("trim(rtrim((string) (%s), ';') . '; ' . (string) (%s))", $prevVal, $valPhp)
                    : sprintf("implode(' ', array_filter([(string) (%s), (string) (%s)], static fn (string \$v): bool => \$v !== ''))", $prevVal, $valPhp);

                $entries[$idx] = sprintf('%s => %s', $key, $combined);

                continue;
            }

            if ($hasMerge) {
                $entries[] = sprintf('[%s => %s]', $key, $valPhp);
            } else {
                if ($attr['name'] === 'class' || $attr['name'] === 'style') {
                    $appendableIndex[$attr['name']] = count($entries);
                }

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
     * Compile a literal key-set PHP array of bound non-boolean attributes that require
     * `BladeCompiler::sanitizeComponentAttribute()` when kept in `$attributes`.
     *
     * @param  list<array{name: string, value: string, bound: bool, short: bool, boolean: bool, rawAttr: bool}>  $attributes
     */
    public static function boundKeysPhp(array $attributes): string
    {
        $keys = [];

        foreach ($attributes as $attr) {
            if (
                ! $attr['rawAttr']
                && ! $attr['boolean']
                && ($attr['bound'] || $attr['short'])
                && $attr['name'] !== 'attributes'
                && $attr['value'] !== 'true'
                && ! is_numeric($attr['value'])
            ) {
                $keys[$attr['name']] = var_export($attr['name'], true).' => true';
            }
        }

        return $keys === [] ? '[]' : '['.implode(', ', $keys).']';
    }

    /**
     * Compile a string attribute value that may contain `{{ $expr }}` or `{!! $expr !!}`.
     */
    public static function compileInterpolatedString(string $value): string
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
                $exprs[] = BladeEscaper::callablePhp().'('.$inner.')';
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

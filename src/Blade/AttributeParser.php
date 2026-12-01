<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Parses HTML/Blade tag boundaries and opening-tag attributes for `<x-...>` components.
 */
final readonly class AttributeParser
{
    /**
     * Scan from `$offset` to the closing `>` of an opening HTML/Blade tag,
     * respecting quoted strings, `{{ ... }}`, `{!! ... !!}`, and `<?php ... ?>`.
     *
     * @return array{gt: int, selfClosing: bool}|null
     */
    public static function findTagClose(string $template, int $offset): ?array
    {
        $length = strlen($template);
        $quote = null;
        $braceDepth = 0;
        $parenDepth = 0;

        for ($i = $offset; $i < $length; $i++) {
            $ch = $template[$i];

            if ($quote !== null) {
                if ($ch === '\\' && $i + 1 < $length) {
                    $i++;

                    continue;
                }

                if ($ch === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $quote = $ch;

                continue;
            }

            if ($ch === '(') {
                $parenDepth++;

                continue;
            }

            if ($ch === ')' && $parenDepth > 0) {
                $parenDepth--;

                continue;
            }

            if ($ch === '{' && $i + 1 < $length && ($template[$i + 1] === '{' || ($template[$i + 1] === '!' && ($template[$i + 2] ?? '') === '!'))) {
                $braceDepth++;
                $i++;

                continue;
            }

            if ($braceDepth > 0 && $ch === '}' && $i + 1 < $length && $template[$i + 1] === '}') {
                $braceDepth--;
                $i++;

                continue;
            }

            if ($braceDepth > 0 && $ch === '!' && $i + 2 < $length && $template[$i + 1] === '!' && $template[$i + 2] === '}') {
                $braceDepth--;
                $i += 2;

                continue;
            }

            if ($braceDepth === 0 && $parenDepth === 0 && $ch === '>') {
                // Ensure `=>` or `->` inside unquoted expressions is not treated as tag close.
                $prev = $i > $offset ? $template[$i - 1] : '';

                if ($prev === '-' || $prev === '=') {
                    continue;
                }

                return ['gt' => $i, 'selfClosing' => $prev === '/'];
            }
        }

        return null;
    }

    /**
     * Parse raw HTML/Blade attributes on an opening `<x-...>` tag.
     *
     * Supports:
     * - `foo="bar"` (static or interpolated string)
     * - `:foo="$expr"` (PHP-bound attribute)
     * - `::class="{ active: open }"` (escaped Alpine/Vue colon attribute — literal `:class`!)
     * - `:$post` (Laravel short attribute syntax)
     * - `disabled` (boolean attribute)
     * - `{{ $attributes }}` (forwarded attribute bag)
     *
     * @return array{0: list<array{name: string, value: string, bound: bool, short: bool, boolean: bool, rawAttr: bool}>, 1: bool}
     */
    public static function parse(string $raw): array
    {
        $attrs = [];
        $hasRawPhp = false;
        $length = strlen($raw);
        $i = 0;

        while ($i < $length) {
            while ($i < $length && ctype_space($raw[$i])) {
                $i++;
            }

            if ($i >= $length) {
                break;
            }

            // Blade echo inside opening tag (e.g. `{{ $attributes }}` or `@if(...)`).
            if ($raw[$i] === '{' && ($raw[$i + 1] ?? '') === '{') {
                $end = strpos($raw, '}}', $i + 2);

                if ($end === false) {
                    $hasRawPhp = true;

                    break;
                }

                $expr = trim(substr($raw, $i + 2, $end - ($i + 2)));

                if ($expr === '$attributes') {
                    $attrs[] = [
                        'name' => '__attributes__',
                        'value' => '$attributes',
                        'bound' => true,
                        'short' => false,
                        'boolean' => false,
                        'rawAttr' => true,
                    ];
                    $i = $end + 2;

                    continue;
                }

                $hasRawPhp = true;

                break;
            }

            if ($raw[$i] === '@' && preg_match('/\G@(class|style)\s*\(/', $raw, $directiveMatch, 0, $i) === 1) {
                $openParen = $i + strlen($directiveMatch[0]) - 1;
                $closeParen = self::findBalancedParen($raw, $openParen);

                if ($closeParen === null) {
                    $hasRawPhp = true;

                    break;
                }

                $directiveName = $directiveMatch[1];
                $innerExpr = trim(substr($raw, $openParen + 1, $closeParen - $openParen - 1));
                $helper = $directiveName === 'class'
                    ? '\\Illuminate\\Support\\Arr::toCssClasses'
                    : '\\Illuminate\\Support\\Arr::toCssStyles';

                $attrs[] = [
                    'name' => $directiveName,
                    'value' => $helper.'('.$innerExpr.')',
                    'bound' => true,
                    'short' => false,
                    'boolean' => false,
                    'rawAttr' => false,
                ];

                $i = $closeParen + 1;

                continue;
            }

            if ($raw[$i] === '@' && ! str_starts_with(substr($raw, $i), '@click') && ! str_starts_with(substr($raw, $i), '@submit') && ! str_starts_with(substr($raw, $i), '@keydown') && ! str_starts_with(substr($raw, $i), '@keyup') && ! str_starts_with(substr($raw, $i), '@change') && ! str_starts_with(substr($raw, $i), '@input')) {
                // Blade directive such as @if(...) inside opening tag: fall back to standard Blade.
                if (preg_match('/\G@(?:if|unless|isset|empty|auth|guest|foreach|for|checked|selected|disabled|readonly|required|php)\b/', $raw, $ignored, 0, $i) === 1) {
                    $hasRawPhp = true;

                    break;
                }
            }

            // Short attribute `:$variable`
            if ($raw[$i] === ':' && ($raw[$i + 1] ?? '') === '$') {
                if (preg_match('/\G:\$([a-zA-Z_]\w*)/', $raw, $m, 0, $i) === 1) {
                    $attrs[] = [
                        'name' => $m[1],
                        'value' => '$'.$m[1],
                        'bound' => true,
                        'short' => true,
                        'boolean' => false,
                        'rawAttr' => false,
                    ];
                    $i += strlen($m[0]);

                    continue;
                }
            }

            // Standard or bound attribute name.
            if (preg_match('/\G([^\s=\/>"\']+)/', $raw, $nameMatch, 0, $i) !== 1) {
                $hasRawPhp = true;

                break;
            }

            $rawName = $nameMatch[1];
            $i += strlen($rawName);

            while ($i < $length && ctype_space($raw[$i])) {
                $i++;
            }

            $isDoubleColon = str_starts_with($rawName, '::');
            $isBound = ! $isDoubleColon && str_starts_with($rawName, ':');
            $name = $isDoubleColon
                ? substr($rawName, 1)
                : ($isBound ? substr($rawName, 1) : $rawName);

            if ($i >= $length || $raw[$i] !== '=') {
                $attrs[] = [
                    'name' => $name,
                    'value' => 'true',
                    'bound' => false,
                    'short' => false,
                    'boolean' => true,
                    'rawAttr' => false,
                ];

                continue;
            }

            // Skip `=` and whitespace.
            $i++;
            while ($i < $length && ctype_space($raw[$i])) {
                $i++;
            }

            if ($i >= $length) {
                $hasRawPhp = true;

                break;
            }

            $quote = $raw[$i];

            if ($quote === '"' || $quote === "'") {
                $valStart = $i + 1;
                $i++;

                while ($i < $length && $raw[$i] !== $quote) {
                    if ($raw[$i] === '\\' && $i + 1 < $length) {
                        $i++;
                    }
                    $i++;
                }

                $value = substr($raw, $valStart, $i - $valStart);
                $i = min($length, $i + 1);
            } else {
                $valStart = $i;

                while ($i < $length && ! ctype_space($raw[$i])) {
                    $i++;
                }

                $value = substr($raw, $valStart, $i - $valStart);
            }

            $attrs[] = [
                'name' => $name,
                'value' => $value,
                'bound' => $isBound,
                'short' => false,
                'boolean' => false,
                'rawAttr' => false,
            ];
        }

        return [$attrs, $hasRawPhp];
    }

    private static function findBalancedParen(string $text, int $openIndex): ?int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($text);

        for ($i = $openIndex; $i < $length; $i++) {
            $ch = $text[$i];

            if ($quote !== null) {
                if ($ch === '\\' && $i + 1 < $length) {
                    $i++;

                    continue;
                }

                if ($ch === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $quote = $ch;

                continue;
            }

            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;

                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Extracts @perf, @blaze, @props and @aware directives safely.
 *
 * Strips Blade comments, @verbatim blocks, @php blocks, and raw PHP tags
 * BEFORE scanning directives, so writing "@aware" or "@props" inside a comment
 * or string literal never crashes view compilation.
 */
final readonly class DirectiveParser
{
    /**
     * @param  array{present: bool, compile: ?bool, memo: ?bool, fold: ?bool, safe: list<string>, unsafe: list<string>}  $optimization
     * @param  array<string, array{hasDefault: bool, defaultPhp: string}>  $props
     * @param  array<string, array{hasDefault: bool, defaultPhp: string}>  $aware
     */
    public function __construct(
        public array $optimization,
        public array $props,
        public array $aware,
        public bool $usesUnblaze,
    ) {}

    public static function parse(string $source): self
    {
        $clean = self::stripNonDirectiveRegions($source);

        $optExpr = self::extractDirectiveExpression($clean, 'perf')
            ?? self::extractDirectiveExpression($clean, 'blaze');

        $hasOpt = $optExpr !== null || preg_match('/(?<![\w@])@(?:perf|blaze)(?![\w(])/', $clean) === 1;

        $propsExpr = self::extractDirectiveExpression($clean, 'props');
        $awareExpr = self::extractDirectiveExpression($clean, 'aware');

        return new self(
            optimization: self::parseOptimizationOptions($hasOpt, $optExpr),
            props: $propsExpr !== null ? ArrayDefinitionParser::parse($propsExpr) : [],
            aware: $awareExpr !== null ? ArrayDefinitionParser::parse($awareExpr) : [],
            usesUnblaze: preg_match('/(?<![\w@])@unblaze\b/', $clean) === 1,
        );
    }

    /**
     * Remove @props(...), @aware(...), @perf(...), and @blaze(...) ONLY outside
     * PHP blocks, Blade comments, and @verbatim blocks.
     */
    public static function stripMetaDirectives(string $source): string
    {
        $segments = self::splitProtectedSegments($source);
        $result = '';

        foreach ($segments as $segment) {
            if ($segment['protected']) {
                $result .= $segment['text'];

                continue;
            }

            $text = $segment['text'];
            $text = self::removeDirective($text, 'perf');
            $text = self::removeDirective($text, 'blaze');
            $text = self::removeDirective($text, 'props', consumeTrailingNewline: true);
            $text = self::removeDirective($text, 'aware', consumeTrailingNewline: true);
            $result .= $text;
        }

        return $result;
    }

    /**
     * @return array<string, array{hasDefault: bool, defaultPhp: string}>
     */
    public static function parseArrayDefinition(string $expression): array
    {
        return ArrayDefinitionParser::parse($expression);
    }

    /**
     * Strip comments, @verbatim, @php ... @endphp, and <?php ... ?> blocks so
     * directive scanning cannot be fooled by prose or PHP comments.
     */
    public static function stripNonDirectiveRegions(string $source): string
    {
        $out = '';

        foreach (self::splitProtectedSegments($source) as $segment) {
            if (! $segment['protected']) {
                $out .= $segment['text'];
            }
        }

        return $out;
    }

    /**
     * @return list<array{protected: bool, text: string}>
     */
    private static function splitProtectedSegments(string $source): array
    {
        if (
            ! str_contains($source, '{{--')
            && ! str_contains($source, '@verbatim')
            && ! str_contains($source, '@php')
            && ! str_contains($source, '<?')
        ) {
            return [['protected' => false, 'text' => $source]];
        }

        $pattern = '/(\{\{--.*?--\}\}|@verbatim\b.*?@endverbatim|@php(?!\s*\()\b.*?@endphp|<\?(?:php|=).*?\?>)/s';
        $parts = preg_split($pattern, $source, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return [['protected' => false, 'text' => $source]];
        }

        $segments = [];

        foreach ($parts as $part) {
            $isProtected = str_starts_with($part, '{{--')
                || str_starts_with($part, '@verbatim')
                || str_starts_with($part, '@php')
                || str_starts_with($part, '<?');

            $segments[] = ['protected' => $isProtected, 'text' => $part];
        }

        return $segments;
    }

    private static function extractDirectiveExpression(string $clean, string $name): ?string
    {
        if (preg_match('/(?<![\w@])@'.preg_quote($name, '/').'\s*\(/', $clean, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $openParen = (int) $match[0][1] + strlen($match[0][0]) - 1;
        $closeParen = self::findMatchingParen($clean, $openParen);

        if ($closeParen === null) {
            return null;
        }

        return substr($clean, $openParen + 1, $closeParen - $openParen - 1);
    }

    private static function removeDirective(string $text, string $name, bool $consumeTrailingNewline = false): string
    {
        $offset = 0;

        while (preg_match('/(?<![\w@])@'.preg_quote($name, '/').'(?![\w])/', $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = (int) $match[0][1];
            $afterName = $start + strlen($match[0][0]);
            $cursor = $afterName;

            while ($cursor < strlen($text) && ($text[$cursor] === ' ' || $text[$cursor] === "\t")) {
                $cursor++;
            }

            if ($cursor < strlen($text) && $text[$cursor] === '(') {
                $close = self::findMatchingParen($text, $cursor);

                if ($close === null) {
                    $offset = $afterName;

                    continue;
                }

                $end = $close + 1;
            } else {
                $end = $afterName;
            }

            // Standard Blade compiles @props/@aware to a PHP block, so PHP eats one immediate newline.
            if ($consumeTrailingNewline && $end < strlen($text)) {
                if ($text[$end] === "\r" && ($text[$end + 1] ?? '') === "\n") {
                    $end += 2;
                } elseif ($text[$end] === "\n") {
                    $end++;
                }
            }

            $text = substr($text, 0, $start).substr($text, $end);
            $offset = $start;
        }

        return $text;
    }

    private static function findMatchingParen(string $text, int $openIndex): ?int
    {
        $depth = 0;
        $quote = null;
        $escaped = false;
        $length = strlen($text);

        for ($i = $openIndex; $i < $length; $i++) {
            $ch = $text[$i];
            $next = $i + 1 < $length ? $text[$i + 1] : '';

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;

                    continue;
                }

                if ($ch === '\\') {
                    $escaped = true;

                    continue;
                }

                if ($ch === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($ch === '/' && $next === '/') {
                $nl = strpos($text, "\n", $i + 2);
                $i = $nl === false ? $length : $nl;

                continue;
            }

            if ($ch === '#' && $next !== '[') {
                $nl = strpos($text, "\n", $i + 1);
                $i = $nl === false ? $length : $nl;

                continue;
            }

            if ($ch === '/' && $next === '*') {
                $end = strpos($text, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;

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

    /**
     * @return array{present: bool, compile: ?bool, memo: ?bool, fold: ?bool, safe: list<string>, unsafe: list<string>}
     */
    private static function parseOptimizationOptions(bool $present, ?string $expr): array
    {
        $options = [
            'present' => $present,
            'compile' => null,
            'memo' => null,
            'fold' => null,
            'safe' => [],
            'unsafe' => [],
        ];

        if ($expr === null || trim($expr) === '') {
            return $options;
        }

        foreach (['compile', 'memo', 'fold'] as $flag) {
            if (preg_match('/\b'.$flag.'\s*:\s*(true|false)\b/i', $expr, $m) === 1) {
                $options[$flag] = strtolower($m[1]) === 'true';
            }
        }

        foreach (['safe', 'unsafe'] as $listKey) {
            if (preg_match('/\b'.$listKey.'\s*:\s*\[([^\]]*)\]/', $expr, $m) === 1) {
                preg_match_all('/[\'"]([^\'"]+)[\'"]/', $m[1], $items);
                $options[$listKey] = $items[1];
            }
        }

        return $options;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Nesting-aware parser for Blade `<x-...>` anonymous component tags.
 *
 * Skips Blade comments, `@verbatim`, `@php`, `<?php`, `<script>`, and `<style>`
 * regions so tags inside comments or inline scripts are never touched.
 */
final readonly class BladeTagParser
{
    /**
     * Find all top-level `<x-...>` tags in `$template` (nested `<x-...>` inside
     * slots are compiled recursively when processing the slot body).
     *
     * @return list<ComponentTag>
     */
    public static function parseTopLevel(string $template): array
    {
        $protected = self::protectedRanges($template);
        $length = strlen($template);
        $tags = [];
        $pos = 0;

        while ($pos < $length) {
            $next = strpos($template, '<x-', $pos);

            if ($next === false) {
                break;
            }

            $skipTo = self::protectedEndAt($protected, $next);

            if ($skipTo !== null) {
                $pos = $skipTo;

                continue;
            }

            // Skip <x-slot ...> at top level — slots belong to an enclosing component.
            if (preg_match('/\G<x-slot(?=[\s:>\/])/', $template, $ignored, 0, $next) === 1) {
                $pos = $next + 7;

                continue;
            }

            $parsed = self::parseTagAt($template, $next, $protected);

            if ($parsed === null) {
                $pos = $next + 3;

                continue;
            }

            $tags[] = $parsed;
            $pos = $parsed->endOffset;
        }

        return $tags;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $protected
     */
    private static function parseTagAt(string $template, int $start, array $protected): ?ComponentTag
    {
        if (preg_match('/\G<x-([a-zA-Z0-9_.\-:]+)/', $template, $nameMatch, 0, $start) !== 1) {
            return null;
        }

        $name = $nameMatch[1];

        // Dynamic component tags (<x-dynamic-component ...>) stay on standard Blade.
        if ($name === 'dynamic-component') {
            return null;
        }

        $attrStart = $start + strlen($nameMatch[0]);
        $openEnd = AttributeParser::findTagClose($template, $attrStart);

        if ($openEnd === null) {
            return null;
        }

        $rawAttrs = substr($template, $attrStart, $openEnd['gt'] - $attrStart);
        $selfClosing = $openEnd['selfClosing'];

        if ($selfClosing) {
            $rawAttrs = rtrim(substr($rawAttrs, 0, -1));
        }

        [$attributes, $hasRawPhp] = AttributeParser::parse($rawAttrs);

        if ($selfClosing) {
            return new ComponentTag(
                name: $name,
                startOffset: $start,
                endOffset: $openEnd['gt'] + 1,
                selfClosing: true,
                attributes: $attributes,
                defaultSlot: '',
                namedSlots: [],
                hasRawPhpAttributes: $hasRawPhp,
            );
        }

        $bodyStart = $openEnd['gt'] + 1;
        $closeInfo = self::findMatchingCloseTag($template, $name, $bodyStart, $protected);

        if ($closeInfo === null) {
            return null;
        }

        $innerBody = substr($template, $bodyStart, $closeInfo['start'] - $bodyStart);
        $hasConditionalSlots = DirectiveStackGuard::hasConditionalSlots($innerBody)
            || BladeSlotExtractor::hasDynamicOrDirectiveSlot($innerBody);
        [$defaultSlot, $namedSlots] = $hasConditionalSlots ? [$innerBody, []] : BladeSlotExtractor::extract($innerBody);

        return new ComponentTag(
            name: $name,
            startOffset: $start,
            endOffset: $closeInfo['end'],
            selfClosing: false,
            attributes: $attributes,
            defaultSlot: $defaultSlot,
            namedSlots: $namedSlots,
            hasRawPhpAttributes: $hasRawPhp,
            hasConditionalSlots: $hasConditionalSlots,
        );
    }

    /**
     * Find the matching `</x-name>` for an opening `<x-name>` tag, counting
     * nested tags of the same name.
     *
     * @param  list<array{0: int, 1: int}>  $protected
     * @return array{start: int, end: int}|null
     */
    private static function findMatchingCloseTag(string $template, string $name, int $offset, array $protected): ?array
    {
        $quoted = preg_quote($name, '/');
        $pattern = '/<(\/)?x-'.$quoted.'(?=[\s>\/])/';
        $depth = 1;
        $cursor = $offset;

        while (preg_match($pattern, $template, $match, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $pos = (int) $match[0][1];
            $skipTo = self::protectedEndAt($protected, $pos);

            if ($skipTo !== null) {
                $cursor = $skipTo;

                continue;
            }

            $isClosing = ($match[1][0] ?? '') === '/';

            if ($isClosing) {
                $gt = strpos($template, '>', $pos);

                if ($gt === false) {
                    return null;
                }

                $depth--;

                if ($depth === 0) {
                    return ['start' => $pos, 'end' => $gt + 1];
                }

                $cursor = $gt + 1;

                continue;
            }

            $openEnd = AttributeParser::findTagClose($template, $pos + strlen($match[0][0]));

            if ($openEnd === null) {
                return null;
            }

            if (! $openEnd['selfClosing']) {
                $depth++;
            }

            $cursor = $openEnd['gt'] + 1;
        }

        return null;
    }

    /**
     * Ranges inside `$template` where `<x-...>` must not be parsed.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function protectedRanges(string $template): array
    {
        if (
            ! str_contains($template, '{{--') && ! str_contains($template, '@verbatim')
            && ! str_contains($template, '@php') && ! str_contains($template, '<?')
            && stripos($template, '<script') === false && stripos($template, '<style') === false
        ) {
            return [];
        }

        $pattern = '/\{\{--.*?--\}\}|@verbatim\b.*?@endverbatim|@php(?!\s*\()\b.*?@endphp|<\?(?:php|=).*?\?>|<script\b[^>]*>.*?<\/script>|<style\b[^>]*>.*?<\/style>/is';
        $ranges = [];

        if (preg_match_all($pattern, $template, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$text, $offset]) {
                $ranges[] = [(int) $offset, (int) $offset + strlen($text)];
            }
        }

        return $ranges;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $ranges
     */
    public static function protectedEndAt(array $ranges, int $offset): ?int
    {
        if ($ranges === []) {
            return null;
        }

        foreach ($ranges as [$start, $end]) {
            if ($offset >= $start && $offset < $end) {
                return $end;
            }

            if ($start > $offset) {
                break;
            }
        }

        return null;
    }
}

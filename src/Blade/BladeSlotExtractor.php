<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Str;

/**
 * Extracts top-level `<x-slot>` entries from a component body while tracking
 * both nested `<x-...>` component depth and nested `<x-slot>` depth.
 */
final readonly class BladeSlotExtractor
{
    public static function hasDynamicOrDirectiveSlot(string $innerBody): bool
    {
        if (str_contains($innerBody, '@slot') && preg_match('/(?<![\w@])@slot\s*\(/', DirectiveParser::stripNonDirectiveRegions($innerBody)) === 1) {
            return true;
        }

        return str_contains($innerBody, '<x-slot') && preg_match('/<x-slot\b[^>]*\s:name\s*=/', $innerBody) === 1;
    }

    /**
     * Split inner component body into default slot HTML and named `<x-slot>` entries.
     *
     * @return array{0: string, 1: array<string, array{body: string, attributes: list<array{name: string, value: string, bound: bool, short: bool, boolean: bool, rawAttr: bool}>}>}
     */
    public static function extract(string $body): array
    {
        if (! str_contains($body, '<x-slot')) {
            return [$body, []];
        }

        $protected = BladeTagParser::protectedRanges($body);
        $namedSlots = [];
        $defaultParts = [];
        $cursor = 0;
        $scanCursor = 0;
        $componentDepth = 0;
        $length = strlen($body);

        while ($cursor < $length) {
            $next = strpos($body, '<x-slot', $cursor);

            if ($next === false) {
                $defaultParts[] = substr($body, $cursor);

                break;
            }

            $skipTo = BladeTagParser::protectedEndAt($protected, $next);

            if ($skipTo !== null) {
                $defaultParts[] = substr($body, $cursor, $skipTo - $cursor);
                $cursor = $skipTo;

                continue;
            }

            // Advance incremental component nesting depth from offset 0 so multiple
            // slots inside a nested component are never stolen by an outer component.
            if ($next > $scanCursor) {
                $componentDepth = self::advanceComponentDepth($body, $scanCursor, $next, $componentDepth, $protected);
                $scanCursor = $next;
            }

            if ($componentDepth > 0) {
                $defaultParts[] = substr($body, $cursor, $next + 7 - $cursor);
                $cursor = $next + 7;

                continue;
            }

            $slotHeaderEnd = AttributeParser::findTagClose($body, $next + 7);

            if ($slotHeaderEnd === null) {
                $defaultParts[] = substr($body, $cursor);

                break;
            }

            $header = substr($body, $next, $slotHeaderEnd['gt'] - $next + 1);
            $rawSlotName = null;
            $slotName = null;
            $attrSegment = '';

            if (preg_match('/^<x-slot:([a-zA-Z0-9_\-.]+)(.*)>$/s', $header, $m) === 1) {
                $rawSlotName = $m[1];
                $slotName = str_contains($rawSlotName, '-') ? Str::camel($rawSlotName) : $rawSlotName;
                $attrSegment = $m[2];
            } elseif (preg_match('/^<x-slot\s+(.*)>$/s', $header, $m) === 1) {
                $attrSegment = $m[1];

                if (preg_match('/\bname\s*=\s*["\']([^"\']+)["\']/', $attrSegment, $nameMatch) === 1) {
                    $rawSlotName = $nameMatch[1];
                    $slotName = $rawSlotName;
                    $attrSegment = (string) preg_replace('/\bname\s*=\s*["\'][^"\']+["\']/', '', $attrSegment, 1);
                }
            }

            if ($slotName === null || $rawSlotName === null || str_starts_with($rawSlotName, '$')) {
                $defaultParts[] = substr($body, $cursor, $slotHeaderEnd['gt'] + 1 - $cursor);
                $cursor = $slotHeaderEnd['gt'] + 1;
                $scanCursor = $cursor;

                continue;
            }

            if ($slotHeaderEnd['selfClosing']) {
                $attrSegment = rtrim(substr($attrSegment, 0, -1));
                [$slotAttrs] = AttributeParser::parse($attrSegment);
                $defaultParts[] = substr($body, $cursor, $next - $cursor);
                $namedSlots[$slotName] = ['body' => '', 'attributes' => $slotAttrs];
                $cursor = $slotHeaderEnd['gt'] + 1;
                $scanCursor = $cursor;

                continue;
            }

            $closeInfo = self::findMatchingSlotClose($body, $slotHeaderEnd['gt'] + 1, $protected);

            if ($closeInfo === null) {
                $defaultParts[] = substr($body, $cursor);

                break;
            }

            $slotBody = substr($body, $slotHeaderEnd['gt'] + 1, $closeInfo['start'] - ($slotHeaderEnd['gt'] + 1));
            [$slotAttrs] = AttributeParser::parse($attrSegment);

            $defaultParts[] = substr($body, $cursor, $next - $cursor);
            $namedSlots[$slotName] = ['body' => $slotBody, 'attributes' => $slotAttrs];
            $cursor = $closeInfo['end'];
            $scanCursor = $cursor;
        }

        return [implode('', $defaultParts), $namedSlots];
    }

    /**
     * Find the matching `</x-slot...>` closing tag, counting nested `<x-slot` tags.
     *
     * @param  list<array{0: int, 1: int}>  $protected
     * @return array{start: int, end: int}|null
     */
    private static function findMatchingSlotClose(string $body, int $offset, array $protected): ?array
    {
        $depth = 1;
        $cursor = $offset;

        while (preg_match('/<(\/)?x-slot(?=[\s:>\/])/', $body, $m, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $pos = (int) $m[0][1];
            $skipTo = BladeTagParser::protectedEndAt($protected, $pos);

            if ($skipTo !== null) {
                $cursor = $skipTo;

                continue;
            }

            if (($m[1][0] ?? '') === '/') {
                $gt = strpos($body, '>', $pos);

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

            $openEnd = AttributeParser::findTagClose($body, $pos + strlen($m[0][0]));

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
     * @param  list<array{0: int, 1: int}>  $protected
     */
    private static function advanceComponentDepth(string $body, int $from, int $target, int $depth, array $protected): int
    {
        $cursor = $from;

        while (preg_match('/<(\/)?x-(?!slot(?=[\s:>\/]))([a-zA-Z0-9_.\-:]+)/', $body, $m, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $pos = (int) $m[0][1];

            if ($pos >= $target) {
                break;
            }

            $skipTo = BladeTagParser::protectedEndAt($protected, $pos);

            if ($skipTo !== null) {
                $cursor = $skipTo;

                continue;
            }

            if ($m[1][0] === '/') {
                $depth = max(0, $depth - 1);
                $gt = strpos($body, '>', $pos);
                $cursor = $gt === false ? $target : $gt + 1;

                continue;
            }

            $openEnd = AttributeParser::findTagClose($body, $pos + strlen($m[0][0]));

            if ($openEnd === null) {
                break;
            }

            if (! $openEnd['selfClosing']) {
                $depth++;
            }

            $cursor = $openEnd['gt'] + 1;
        }

        return $depth;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Html;

/**
 * Deduplicates repeated inline `<svg>` icons in an HTML document by hoisting
 * shared inner SVG shapes into a single hidden `<svg><defs><symbol>` sprite
 * before `</body>` and rewriting repeated occurrences to `<use href="#..." />`.
 *
 * Safely skips any `<svg>` containing `data-no-sprite`, `<defs>`, gradients,
 * clip paths, masks, filters, `<style>`, `<script>`, inner `id=`, or Alpine /
 * Livewire directives inside the SVG body so dynamic/gradient graphics never break.
 */
final readonly class SvgSpriteDeduplicator
{
    private const int DEFAULT_MIN_INNER_BYTES = 100;

    private const int DEFAULT_MIN_OCCURRENCES = 2;

    /**
     * Deduplicate repeated inline SVGs in `$html`.
     *
     * @return array{html: string, hoisted: int, replaced: int, bytes_saved: int}
     */
    public static function deduplicate(
        string $html,
        int $minInnerBytes = self::DEFAULT_MIN_INNER_BYTES,
        int $minOccurrences = self::DEFAULT_MIN_OCCURRENCES,
    ): array {
        if (stripos($html, '<svg') === false) {
            return ['html' => $html, 'hoisted' => 0, 'replaced' => 0, 'bytes_saved' => 0];
        }

        $pattern = '/<svg\b([^>]*)>(.*?)<\/svg>/is';

        if (preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) < $minOccurrences) {
            return ['html' => $html, 'hoisted' => 0, 'replaced' => 0, 'bytes_saved' => 0];
        }

        /** @var array<string, list<array{start: int, length: int, openAttrs: string, viewBox: string, inner: string}>> $groups */
        $groups = [];

        foreach ($matches as $match) {
            $full = $match[0][0];
            $offset = (int) $match[0][1];
            $openAttrs = $match[1][0];
            $inner = trim($match[2][0]);

            if (! self::isHoistable($openAttrs, $inner, $minInnerBytes)) {
                continue;
            }

            $viewBox = self::extractViewBox($openAttrs);

            if ($viewBox === null) {
                continue;
            }

            $normalizedInner = preg_replace('/\s+/', ' ', $inner) ?? $inner;
            $key = hash('xxh128', $viewBox.'|'.$normalizedInner);

            $groups[$key][] = [
                'start' => $offset,
                'length' => strlen($full),
                'openAttrs' => $openAttrs,
                'viewBox' => $viewBox,
                'inner' => $normalizedInner,
            ];
        }

        /** @var array<string, array{id: string, viewBox: string, inner: string}> $symbols */
        $symbols = [];
        /** @var list<array{start: int, length: int, replacement: string}> $edits */
        $edits = [];
        $replaced = 0;

        foreach ($groups as $hash => $items) {
            if (count($items) < $minOccurrences) {
                continue;
            }

            $symbolId = 'pp-svg-'.substr($hash, 0, 10);
            $symbols[$symbolId] = [
                'id' => $symbolId,
                'viewBox' => $items[0]['viewBox'],
                'inner' => $items[0]['inner'],
            ];

            foreach ($items as $item) {
                $edits[] = [
                    'start' => $item['start'],
                    'length' => $item['length'],
                    'replacement' => '<svg'.$item['openAttrs'].'><use href="#'.$symbolId.'" /></svg>',
                ];
                $replaced++;
            }
        }

        if ($symbols === []) {
            return ['html' => $html, 'hoisted' => 0, 'replaced' => 0, 'bytes_saved' => 0];
        }

        // Apply all replacements in a single O(N) chunk assembly pass (avoiding O(N*M) string reallocations).
        usort($edits, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $chunks = [];
        $cursor = 0;

        foreach ($edits as $edit) {
            $chunks[] = substr($html, $cursor, $edit['start'] - $cursor);
            $chunks[] = $edit['replacement'];
            $cursor = $edit['start'] + $edit['length'];
        }

        $chunks[] = substr($html, $cursor);
        $updated = implode('', $chunks);

        $sprite = self::buildSprite($symbols);
        $bodyClose = strripos($updated, '</body>');
        $updated = $bodyClose !== false
            ? substr($updated, 0, $bodyClose).$sprite.substr($updated, $bodyClose)
            : $updated.$sprite;

        $saved = strlen($html) - strlen($updated);

        // If hoisting did not actually save bytes, return the original HTML unchanged.
        if ($saved <= 0) {
            return ['html' => $html, 'hoisted' => 0, 'replaced' => 0, 'bytes_saved' => 0];
        }

        return [
            'html' => $updated,
            'hoisted' => count($symbols),
            'replaced' => $replaced,
            'bytes_saved' => $saved,
        ];
    }

    private static function isHoistable(string $openAttrs, string $inner, int $minInnerBytes): bool
    {
        if (strlen($inner) < $minInnerBytes) {
            return false;
        }

        if (stripos($openAttrs, 'data-no-sprite') !== false || stripos($openAttrs, 'wire:') !== false) {
            return false;
        }

        // Skip SVGs that already reference <use> or carry complex definitions, IDs, or dynamic bindings.
        if (preg_match('/<(?:use|defs|lineargradient|radialgradient|clippath|mask|filter|style|script|foreignobject|svg)\b/i', $inner) === 1) {
            return false;
        }

        if (preg_match('/\b(?:id|wire:[a-z0-9_.\-]+|x-[a-z0-9_.\-]+)\s*=/i', $inner) === 1) {
            return false;
        }

        return true;
    }

    private static function extractViewBox(string $openAttrs): ?string
    {
        if (preg_match('/\bviewBox\s*=\s*(["\'])([^"\']+)\1/i', $openAttrs, $m) !== 1) {
            return null;
        }

        $box = trim($m[2]);

        return $box !== '' ? $box : null;
    }

    /**
     * @param  array<string, array{id: string, viewBox: string, inner: string}>  $symbols
     */
    private static function buildSprite(array $symbols): string
    {
        $defs = '';

        foreach ($symbols as $symbol) {
            $defs .= sprintf(
                '<symbol id="%s" viewBox="%s">%s</symbol>',
                $symbol['id'],
                htmlspecialchars($symbol['viewBox'], ENT_QUOTES, 'UTF-8'),
                $symbol['inner'],
            );
        }

        return '<svg aria-hidden="true" data-no-sprite style="display:none"><defs>'.$defs.'</defs></svg>';
    }
}

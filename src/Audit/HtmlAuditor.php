<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

/**
 * Deterministic SEO, Core Web Vitals (LCP/INP/CLS), and Alpine/Livewire HTML auditor.
 *
 * Runs ONLY on full HTML documents (responses containing `<html`), so JSON APIs
 * and plain fragments stay silent. Every check is grounded in Google Modern Web
 * Guidance and deterministic HTML inspection (never flaky timings).
 */
final readonly class HtmlAuditor
{
    public const int LARGE_DOM_THRESHOLD = 1_500;

    public const int ALPINE_DATA_HEAVY_BYTES = 4_096;

    public const int MAX_HIGH_PRIORITY_RESOURCES = 2;

    public const int INLINE_SVG_COUNT_THRESHOLD = 50;

    public const int INLINE_SVG_BYTES_THRESHOLD = 20_480;

    public const int INLINE_SCRIPT_BYTES_THRESHOLD = 32_768;

    /**
     * @param  array<string, bool>  $enabledChecks  optional per-check overrides (label => bool)
     */
    public static function audit(string $html, array $enabledChecks = []): HtmlAuditResult
    {
        if ($html === '' || stripos($html, '<html') === false) {
            return HtmlAuditResult::empty();
        }

        $findings = [];
        $head = self::extractHead($html);

        // 1. SEO: <html lang="...">
        if (self::enabled('missing-html-lang', $enabledChecks)
            && preg_match('/<html\b[^>]*\blang\s*=\s*["\'][^"\']+["\']/i', $html) !== 1) {
            $findings[] = new HtmlFinding('missing-html-lang', '<html> is missing a lang attribute', true);
        }

        // 2. SEO: <title>
        if (self::enabled('missing-title', $enabledChecks)
            && (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $head !== '' ? $head : $html, $m) !== 1 || trim(strip_tags($m[1])) === '')) {
            $findings[] = new HtmlFinding('missing-title', '<title> is missing or empty', true);
        }

        // 3. SEO: <meta name="description">
        if (self::enabled('missing-meta-description', $enabledChecks) && ! self::hasMetaDescription($head !== '' ? $head : $html)) {
            $findings[] = new HtmlFinding('missing-meta-description', '<meta name="description"> is missing or empty', true);
        }

        // 4. SEO: <h1> presence and uniqueness
        $h1Count = preg_match_all('/<h1(?:\s[^>]*)?>/i', $html);

        if (self::enabled('missing-h1', $enabledChecks) && $h1Count === 0) {
            $findings[] = new HtmlFinding('missing-h1', 'page has no <h1> heading', true);
        } elseif (self::enabled('multiple-h1', $enabledChecks) && $h1Count > 1) {
            $findings[] = new HtmlFinding('multiple-h1', sprintf('page has %d <h1> headings (expected 1)', $h1Count), true);
        }

        // 5. CWV (CRP/LCP): render-blocking <script src="..."> in <head>
        if ($head !== '' && self::enabled('render-blocking-script', $enabledChecks)) {
            $blocking = self::countRenderBlockingHeadScripts($head);

            if ($blocking > 0) {
                $findings[] = new HtmlFinding(
                    'render-blocking-script',
                    sprintf('%d <script src> tag(s) in <head> lack defer, async, or type="module"', $blocking),
                    true,
                );
            }
        }

        // 6. CWV (Fonts): <link rel="preload" as="font"> without crossorigin
        if (self::enabled('font-preload-no-crossorigin', $enabledChecks)) {
            $badFonts = self::countFontPreloadsWithoutCrossorigin($head !== '' ? $head : $html);

            if ($badFonts > 0) {
                $findings[] = new HtmlFinding(
                    'font-preload-no-crossorigin',
                    sprintf('%d font preload(s) missing crossorigin (triggers duplicate font download)', $badFonts),
                    true,
                );
            }
        }

        // 7. CWV + SEO on <img>: missing alt, missing width/height (CLS), and fetchpriority="high" + loading="lazy" conflict
        $imgIssues = self::inspectImages($html);

        if (self::enabled('image-missing-alt', $enabledChecks) && $imgIssues['missingAlt'] > 0) {
            $findings[] = new HtmlFinding(
                'image-missing-alt',
                sprintf('%d <img> tag(s) missing alt attribute', $imgIssues['missingAlt']),
                true,
            );
        }

        if (self::enabled('image-missing-dimensions', $enabledChecks) && $imgIssues['missingDimensions'] > 0) {
            $findings[] = new HtmlFinding(
                'image-missing-dimensions',
                sprintf('%d <img> tag(s) missing width/height attributes (CLS risk)', $imgIssues['missingDimensions']),
                true,
            );
        }

        if (self::enabled('lcp-lazy-conflict', $enabledChecks) && $imgIssues['lcpLazyConflict'] > 0) {
            $findings[] = new HtmlFinding('lcp-lazy-conflict', sprintf('%d <img> tag(s) combine fetchpriority="high" with loading="lazy"', $imgIssues['lcpLazyConflict']), true);
        }

        // 8. CWV (LCP priority contention): > 2 fetchpriority="high" elements
        if (self::enabled('excess-high-priority', $enabledChecks) && stripos($html, 'fetchpriority') !== false) {
            $highCount = preg_match_all('/\bfetchpriority\s*=\s*["\']high["\']/i', $html);

            if ($highCount > self::MAX_HIGH_PRIORITY_RESOURCES) {
                $findings[] = new HtmlFinding(
                    'excess-high-priority',
                    sprintf('%d elements set fetchpriority="high" (keep at most %d to avoid bandwidth contention)', $highCount, self::MAX_HIGH_PRIORITY_RESOURCES),
                    true,
                );
            }
        }

        // 9. Livewire + Alpine duplicate runtime check
        if (self::enabled('duplicate-alpine', $enabledChecks) && self::hasDuplicateAlpine($html)) {
            $findings[] = new HtmlFinding(
                'duplicate-alpine',
                'page loads both Livewire and a separate Alpine.js script (causes double initialization)',
                true,
            );
        }

        // Characteristics (informational — never block Defects from reaching zero)
        if (self::enabled('missing-canonical', $enabledChecks)
            && preg_match('/<link\b[^>]*\brel\s*=\s*["\'][^"\']*\bcanonical\b[^"\']*["\']/i', $head !== '' ? $head : $html) !== 1) {
            $findings[] = new HtmlFinding('missing-canonical', 'no <link rel="canonical"> tag in <head>', false);
        }

        $domNodes = self::countDomNodes($html);

        if (self::enabled('large-dom', $enabledChecks) && $domNodes > self::LARGE_DOM_THRESHOLD) {
            $findings[] = new HtmlFinding(
                'large-dom',
                sprintf('%d HTML elements (> %d hurts INP and layout; consider pagination or content-visibility: auto)', $domNodes, self::LARGE_DOM_THRESHOLD),
                false,
            );
        }

        $alpineBytes = self::maxAlpineDataBytes($html);

        if (self::enabled('alpine-data-heavy', $enabledChecks) && $alpineBytes >= self::ALPINE_DATA_HEAVY_BYTES) {
            $findings[] = new HtmlFinding(
                'alpine-data-heavy',
                sprintf('inline x-data attribute is %.1f KB (extract to Alpine.data() or reduce serialized payload)', $alpineBytes / 1_024),
                false,
            );
        }

        if (self::enabled('inline-svg-bloat', $enabledChecks) && stripos($html, '<svg') !== false) {
            [$svgCount, $svgBytes] = HtmlAssetMetrics::inlineSvgs($html);

            if ($svgCount >= self::INLINE_SVG_COUNT_THRESHOLD && $svgBytes >= self::INLINE_SVG_BYTES_THRESHOLD) {
                $findings[] = new HtmlFinding(
                    'inline-svg-bloat',
                    sprintf('%d inline <svg> tags totaling %.1f KB (deduplicate repeated icons with <symbol>/<use> sprite to cut HTML and DOM nodes)', $svgCount, $svgBytes / 1_024),
                    false,
                );
            }
        }

        if (self::enabled('inline-script-heavy', $enabledChecks) && stripos($html, '<script') !== false) {
            $scriptBytes = HtmlAssetMetrics::inlineScriptsBytes($html);

            if ($scriptBytes >= self::INLINE_SCRIPT_BYTES_THRESHOLD) {
                $findings[] = new HtmlFinding(
                    'inline-script-heavy',
                    sprintf('%.1f KB of inline <script> in HTML (move static JS to cacheable deferred assets)', $scriptBytes / 1_024),
                    false,
                );
            }
        }

        return new HtmlAuditResult(
            isHtmlDocument: true,
            domNodes: $domNodes,
            alpineDataBytes: $alpineBytes,
            findings: $findings,
        );
    }

    /**
     * @param  array<string, bool>  $overrides
     */
    private static function enabled(string $label, array $overrides): bool
    {
        return $overrides[$label] ?? true;
    }

    private static function extractHead(string $html): string
    {
        $open = stripos($html, '<head');

        if ($open === false) {
            return '';
        }

        $afterTag = $html[$open + 5] ?? '';

        if ($afterTag !== '>' && ! ctype_space($afterTag)) {
            return preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html, $m) === 1 ? $m[1] : '';
        }

        $gt = strpos($html, '>', $open + 5);
        $close = $gt !== false ? stripos($html, '</head>', $gt + 1) : false;

        return ($gt !== false && $close !== false) ? substr($html, $gt + 1, $close - $gt - 1) : '';
    }

    private static function hasMetaDescription(string $segment): bool
    {
        if (stripos($segment, '<meta') === false || preg_match_all('/<meta\b[^>]*>/i', $segment, $matches) === 0) {
            return false;
        }

        foreach ($matches[0] as $tag) {
            if (preg_match('/\bname\s*=\s*["\']description["\']/i', $tag) === 1
                && preg_match('/\bcontent\s*=\s*["\']([^"\']+)["\']/i', $tag, $c) === 1
                && trim($c[1]) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function countRenderBlockingHeadScripts(string $head): int
    {
        if (preg_match_all('/<script\b([^>]*)>/i', $head, $matches) === 0) {
            return 0;
        }

        $blocking = 0;

        foreach ($matches[1] as $attrs) {
            if (preg_match('/\bsrc\s*=/i', $attrs) !== 1) {
                continue;
            }

            if (preg_match('/\b(defer|async)\b/i', $attrs) === 1) {
                continue;
            }

            if (preg_match('/\btype\s*=\s*["\']module["\']/i', $attrs) === 1) {
                continue;
            }

            // Livewire's own injected script uses data-navigate-once / defer; still guard non-JS types.
            if (preg_match('/\btype\s*=\s*["\'](?!text\/javascript|application\/javascript)[^"\']+["\']/i', $attrs) === 1) {
                continue;
            }

            $blocking++;
        }

        return $blocking;
    }

    private static function countFontPreloadsWithoutCrossorigin(string $segment): int
    {
        if (preg_match_all('/<link\b([^>]*)>/i', $segment, $matches) === 0) {
            return 0;
        }

        $missing = 0;

        foreach ($matches[1] as $attrs) {
            if (preg_match('/\brel\s*=\s*["\']preload["\']/i', $attrs) !== 1) {
                continue;
            }

            if (preg_match('/\bas\s*=\s*["\']font["\']/i', $attrs) !== 1) {
                continue;
            }

            if (preg_match('/\bcrossorigin\b/i', $attrs) !== 1) {
                $missing++;
            }
        }

        return $missing;
    }

    /**
     * @return array{missingAlt: int, missingDimensions: int, lcpLazyConflict: int}
     */
    private static function inspectImages(string $html): array
    {
        if (stripos($html, '<img') === false) {
            return ['missingAlt' => 0, 'missingDimensions' => 0, 'lcpLazyConflict' => 0];
        }

        $missingAlt = 0;
        $missingDimensions = 0;
        $lcpLazyConflict = 0;

        if (preg_match_all('/<img\b([^>]*)>/i', $html, $matches) === 0) {
            return ['missingAlt' => 0, 'missingDimensions' => 0, 'lcpLazyConflict' => 0];
        }

        foreach ($matches[1] as $attrs) {
            $ariaHidden = preg_match('/\baria-hidden\s*=\s*["\']true["\']/i', $attrs) === 1;

            // `alt=""` is valid for decorative images; only missing `alt` attribute is a defect.
            if (! $ariaHidden && preg_match('/\balt\s*=/i', $attrs) !== 1) {
                $missingAlt++;
            }

            $hasHighPriority = preg_match('/\bfetchpriority\s*=\s*["\']high["\']/i', $attrs) === 1;
            $hasLazy = preg_match('/\bloading\s*=\s*["\']lazy["\']/i', $attrs) === 1;

            if ($hasHighPriority && $hasLazy) {
                $lcpLazyConflict++;
            }

            $isDataSvg = preg_match('/\bsrc\s*=\s*["\']data:image\/svg/i', $attrs) === 1;

            if (! $ariaHidden && ! $isDataSvg) {
                $hasWidth = preg_match('/\bwidth\s*=/i', $attrs) === 1;
                $hasHeight = preg_match('/\bheight\s*=/i', $attrs) === 1;

                if (! $hasWidth || ! $hasHeight) {
                    $missingDimensions++;
                }
            }
        }

        return [
            'missingAlt' => $missingAlt,
            'missingDimensions' => $missingDimensions,
            'lcpLazyConflict' => $lcpLazyConflict,
        ];
    }

    private static function hasDuplicateAlpine(string $html): bool
    {
        if (stripos($html, 'alpinejs') === false) {
            return false;
        }

        $hasLivewire = str_contains($html, 'wire:snapshot')
            || (stripos($html, 'livewire') !== false && preg_match('/<script\b[^>]*src\s*=\s*["\'][^"\']*livewire[^"\']*\.js/i', $html) === 1);

        if (! $hasLivewire) {
            return false;
        }

        return preg_match('/<script\b[^>]*src\s*=\s*["\'][^"\']*alpinejs[^"\']*["\']/i', $html) === 1;
    }

    private static function countDomNodes(string $html): int
    {
        // Strip script/style bodies so JS template strings do not inflate element counts.
        $cleaned = (stripos($html, '<script') !== false || stripos($html, '<style') !== false)
            ? (preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $html) ?? $html)
            : $html;

        return (int) preg_match_all('/<[a-zA-Z][a-zA-Z0-9:-]*\b/', $cleaned);
    }

    private static function maxAlpineDataBytes(string $html): int
    {
        if (stripos($html, 'x-data') === false) {
            return 0;
        }

        if (preg_match_all('/\bx-data\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/s', $html, $matches) === 0) {
            return 0;
        }

        $max = 0;

        foreach ($matches[1] as $i => $doubleQuoted) {
            $raw = $doubleQuoted !== '' ? $doubleQuoted : ($matches[2][$i] ?? '');
            $len = strlen($raw);

            if ($len > $max) {
                $max = $len;
            }
        }

        return $max;
    }
}

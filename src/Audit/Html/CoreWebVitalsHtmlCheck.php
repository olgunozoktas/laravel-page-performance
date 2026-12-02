<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit\Html;

use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Audit\HtmlFinding;

/**
 * Deterministic Core Web Vitals (CRP/LCP/CLS) HTML defects
 * (`render-blocking-script`, `font-preload-no-crossorigin`, `image-missing-alt`,
 * `image-missing-dimensions`, `lcp-lazy-conflict`, `excess-high-priority`).
 */
final readonly class CoreWebVitalsHtmlCheck implements HtmlCheck
{
    /**
     * @return list<HtmlFinding>
     */
    public function check(HtmlAuditContext $context): array
    {
        $html = $context->html;
        $head = $context->head();
        $headOrHtml = $context->headOrHtml();
        $findings = [];

        if ($head !== '' && $context->isEnabled('render-blocking-script')) {
            $blocking = self::countRenderBlockingHeadScripts($head);

            if ($blocking > 0) {
                $findings[] = new HtmlFinding(
                    'render-blocking-script',
                    sprintf('%d <script src> tag(s) in <head> lack defer, async, or type="module"', $blocking),
                    true,
                );
            }
        }

        if ($context->isEnabled('font-preload-no-crossorigin')) {
            $badFonts = self::countFontPreloadsWithoutCrossorigin($headOrHtml);

            if ($badFonts > 0) {
                $findings[] = new HtmlFinding(
                    'font-preload-no-crossorigin',
                    sprintf('%d font preload(s) missing crossorigin (triggers duplicate font download)', $badFonts),
                    true,
                );
            }
        }

        $imgIssues = self::inspectImages($html);

        if ($context->isEnabled('image-missing-alt') && $imgIssues['missingAlt'] > 0) {
            $findings[] = new HtmlFinding(
                'image-missing-alt',
                sprintf('%d <img> tag(s) missing alt attribute', $imgIssues['missingAlt']),
                true,
            );
        }

        if ($context->isEnabled('image-missing-dimensions') && $imgIssues['missingDimensions'] > 0) {
            $findings[] = new HtmlFinding(
                'image-missing-dimensions',
                sprintf('%d <img> tag(s) missing width/height attributes (CLS risk)', $imgIssues['missingDimensions']),
                true,
            );
        }

        if ($context->isEnabled('lcp-lazy-conflict') && $imgIssues['lcpLazyConflict'] > 0) {
            $findings[] = new HtmlFinding(
                'lcp-lazy-conflict',
                sprintf('%d <img> tag(s) combine fetchpriority="high" with loading="lazy"', $imgIssues['lcpLazyConflict']),
                true,
            );
        }

        if ($context->isEnabled('excess-high-priority') && stripos($html, 'fetchpriority') !== false) {
            $highCount = preg_match_all('/\bfetchpriority\s*=\s*["\']high["\']/i', $html);

            if ($highCount > HtmlAuditor::MAX_HIGH_PRIORITY_RESOURCES) {
                $findings[] = new HtmlFinding(
                    'excess-high-priority',
                    sprintf('%d elements set fetchpriority="high" (keep at most %d to avoid bandwidth contention)', $highCount, HtmlAuditor::MAX_HIGH_PRIORITY_RESOURCES),
                    true,
                );
            }
        }

        return $findings;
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
        if (stripos($html, '<img') === false || preg_match_all('/<img\b([^>]*)>/i', $html, $matches) === 0) {
            return ['missingAlt' => 0, 'missingDimensions' => 0, 'lcpLazyConflict' => 0];
        }

        $missingAlt = 0;
        $missingDimensions = 0;
        $lcpLazyConflict = 0;

        foreach ($matches[1] as $attrs) {
            $ariaHidden = preg_match('/\baria-hidden\s*=\s*["\']true["\']/i', $attrs) === 1;

            if (! $ariaHidden && preg_match('/\balt\s*=/i', $attrs) !== 1) {
                $missingAlt++;
            }

            if (preg_match('/\bfetchpriority\s*=\s*["\']high["\']/i', $attrs) === 1
                && preg_match('/\bloading\s*=\s*["\']lazy["\']/i', $attrs) === 1) {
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
}

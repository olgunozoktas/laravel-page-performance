<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit\Html;

use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Audit\HtmlFinding;

/**
 * Extended Google Core Web Vitals (LCP, CLS, FCP, INP) HTML rules:
 *
 * - `first-image-lazy` (defect): first visible content `<img>` in `<body>` uses `loading="lazy"` (delays LCP).
 * - `font-display-missing` (defect): Google Fonts stylesheet lacks `display=swap|optional|fallback` (FOIT/LCP penalty).
 * - `iframe-missing-dimensions` (defect): `<iframe>` missing `width`/`height` or `loading="lazy"` (CLS + main-thread cost).
 * - `css-import-blocking` (defect): inline `<style>` uses `@import` (serializes CSS discovery and blocks First Paint).
 * - `third-party-missing-preconnect` (characteristic): external asset origin has no `<link rel="preconnect">`.
 * - `render-blocking-stylesheet` (characteristic): more than 3 blocking `<link rel="stylesheet">` tags in `<head>`.
 *
 * Pattern: **Strategy** implementing {@see HtmlCheck} for {@see HtmlAuditor}.
 */
final readonly class LcpAndClsExtendedCheck implements HtmlCheck
{
    public const int MAX_BLOCKING_STYLESHEETS = 3;

    /**
     * @return list<HtmlFinding>
     */
    public function check(HtmlAuditContext $context): array
    {
        $html = $context->html;
        $head = $context->head();
        $headOrHtml = $context->headOrHtml();
        $findings = [];

        if ($context->isEnabled('first-image-lazy') && stripos($html, '<img') !== false && self::hasFirstContentImageLazy($html)) {
            $findings[] = new HtmlFinding(
                'first-image-lazy',
                'first visible content <img> in <body> uses loading="lazy" (delays LCP; remove loading="lazy" and consider fetchpriority="high")',
                true,
            );
        }

        if ($context->isEnabled('font-display-missing') && stripos($headOrHtml, 'fonts.googleapis.com') !== false) {
            $missingDisplay = self::countGoogleFontsMissingDisplay($headOrHtml);

            if ($missingDisplay > 0) {
                $findings[] = new HtmlFinding(
                    'font-display-missing',
                    sprintf('%d Google Fonts stylesheet(s) missing &display=swap (causes invisible text / FOIT and hurts LCP)', $missingDisplay),
                    true,
                );
            }
        }

        if ($context->isEnabled('iframe-missing-dimensions') && stripos($html, '<iframe') !== false) {
            $badIframes = self::countUnoptimizedIframes($html);

            if ($badIframes > 0) {
                $findings[] = new HtmlFinding(
                    'iframe-missing-dimensions',
                    sprintf('%d <iframe> tag(s) missing width/height or loading="lazy" (CLS and main-thread risk)', $badIframes),
                    true,
                );
            }
        }

        if ($context->isEnabled('css-import-blocking') && stripos($html, '<style') !== false && self::hasCssAtImport($html)) {
            $findings[] = new HtmlFinding(
                'css-import-blocking',
                'inline <style> uses @import (serializes network waterfall and delays First Contentful Paint)',
                true,
            );
        }

        if ($head !== '' && $context->isEnabled('render-blocking-stylesheet') && stripos($head, 'stylesheet') !== false) {
            $blockingCss = self::countBlockingStylesheets($head);

            if ($blockingCss > self::MAX_BLOCKING_STYLESHEETS) {
                $findings[] = new HtmlFinding(
                    'render-blocking-stylesheet',
                    sprintf('%d render-blocking <link rel="stylesheet"> tags in <head> (> %d delays FCP/LCP; bundle or defer non-critical CSS)', $blockingCss, self::MAX_BLOCKING_STYLESHEETS),
                    false,
                );
            }
        }

        if ($head !== '' && $context->isEnabled('third-party-missing-preconnect') && stripos($head, 'https://') !== false) {
            $missingOrigins = self::thirdPartyOriginsMissingPreconnect($head);

            if ($missingOrigins !== []) {
                $findings[] = new HtmlFinding(
                    'third-party-missing-preconnect',
                    sprintf('third-party origin(s) lack <link rel="preconnect">: %s', implode(', ', array_slice($missingOrigins, 0, 3))),
                    false,
                );
            }
        }

        return $findings;
    }

    private static function hasFirstContentImageLazy(string $html): bool
    {
        $body = $html;
        $bodyPos = stripos($html, '<body');

        if ($bodyPos !== false) {
            $body = substr($html, $bodyPos);
        }

        if (preg_match_all('/<img\b([^>]*)>/i', $body, $matches) === 0) {
            return false;
        }

        foreach ($matches[1] as $attrs) {
            if (preg_match('/\baria-hidden\s*=\s*["\']true["\']/i', $attrs) === 1) {
                continue;
            }

            if (preg_match('/\bsrc\s*=\s*["\']data:image\/svg/i', $attrs) === 1) {
                continue;
            }

            // Skip tiny decorative icons (<= 32px any alt, or <= 48px with empty decorative alt="").
            if (
                preg_match('/\bwidth\s*=\s*["\']?(\d+)/i', $attrs, $wm) === 1
                && preg_match('/\bheight\s*=\s*["\']?(\d+)/i', $attrs, $hm) === 1
            ) {
                $w = (int) $wm[1];
                $h = (int) $hm[1];
                $emptyAlt = preg_match('/\balt\s*=\s*(?:""|\'\')/i', $attrs) === 1;

                if (($w <= 32 && $h <= 32) || ($emptyAlt && $w <= 48 && $h <= 48)) {
                    continue;
                }
            }

            // First real content image found: check whether it mistakenly uses loading="lazy".
            return preg_match('/\bloading\s*=\s*["\']lazy["\']/i', $attrs) === 1;
        }

        return false;
    }

    private static function countGoogleFontsMissingDisplay(string $segment): int
    {
        if (preg_match_all('/<link\b([^>]*)>/i', $segment, $matches) === 0) {
            return 0;
        }

        $count = 0;

        foreach ($matches[1] as $attrs) {
            if (preg_match('/\bhref\s*=\s*["\']([^"\']*fonts\.googleapis\.com\/css[^"\']*)["\']/i', $attrs, $hm) !== 1) {
                continue;
            }

            if (preg_match('/[?&]display=(?:swap|optional|fallback)\b/i', $hm[1]) !== 1) {
                $count++;
            }
        }

        return $count;
    }

    private static function countUnoptimizedIframes(string $html): int
    {
        if (preg_match_all('/<iframe\b([^>]*)>/i', $html, $matches) === 0) {
            return 0;
        }

        $bad = 0;

        foreach ($matches[1] as $attrs) {
            if (preg_match('/\baria-hidden\s*=\s*["\']true["\']/i', $attrs) === 1) {
                continue;
            }

            $hasWidth = preg_match('/\bwidth\s*=/i', $attrs) === 1;
            $hasHeight = preg_match('/\bheight\s*=/i', $attrs) === 1;
            $hasLazy = preg_match('/\bloading\s*=\s*["\']lazy["\']/i', $attrs) === 1;

            if (! $hasWidth || ! $hasHeight || ! $hasLazy) {
                $bad++;
            }
        }

        return $bad;
    }

    private static function hasCssAtImport(string $html): bool
    {
        if (preg_match_all('/<style\b[^>]*>(.*?)<\/style>/is', $html, $matches) === 0) {
            return false;
        }

        foreach ($matches[1] as $css) {
            if (preg_match('/@import\s+(?:url\s*\(|["\'])/i', $css) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function countBlockingStylesheets(string $head): int
    {
        if (preg_match_all('/<link\b([^>]*)>/i', $head, $matches) === 0) {
            return 0;
        }

        $blocking = 0;

        foreach ($matches[1] as $attrs) {
            if (preg_match('/\brel\s*=\s*["\']stylesheet["\']/i', $attrs) !== 1) {
                continue;
            }

            // Print-only stylesheets or media-deferred preload tricks do not block initial screen render.
            if (preg_match('/\bmedia\s*=\s*["\']print["\']/i', $attrs) === 1) {
                continue;
            }

            $blocking++;
        }

        return $blocking;
    }

    /**
     * @return list<string>
     */
    private static function thirdPartyOriginsMissingPreconnect(string $head): array
    {
        $preconnected = [];

        if (preg_match_all('/<link\b([^>]*)>/i', $head, $linkMatches) > 0) {
            foreach ($linkMatches[1] as $attrs) {
                if (
                    preg_match('/\brel\s*=\s*["\'](?:preconnect|dns-prefetch)["\']/i', $attrs) === 1
                    && preg_match('/\bhref\s*=\s*["\'](https?:\/\/[^\/"\']+)/i', $attrs, $om) === 1
                ) {
                    $preconnected[strtolower($om[1])] = true;
                }
            }
        }

        $missing = [];

        if (preg_match_all('/<(?:script|link)\b([^>]*)>/i', $head, $assetMatches) > 0) {
            foreach ($assetMatches[1] as $attrs) {
                if (preg_match('/\b(?:src|href)\s*=\s*["\'](https:\/\/[^\/"\']+)/i', $attrs, $om) !== 1) {
                    continue;
                }

                if (preg_match('/\brel\s*=\s*["\'](?:canonical|alternate|icon|preconnect|dns-prefetch|manifest)["\']/i', $attrs) === 1) {
                    continue;
                }

                $origin = strtolower($om[1]);

                if (! isset($preconnected[$origin])) {
                    $missing[$origin] = true;
                }
            }
        }

        return array_keys($missing);
    }
}

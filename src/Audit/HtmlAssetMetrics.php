<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

/**
 * Measures inline `<svg>` and non-JSON inline `<script>` byte budgets inside a
 * rendered HTML document for {@see HtmlAuditor}.
 */
final readonly class HtmlAssetMetrics
{
    /**
     * @return array{0: int, 1: int} [count, total bytes]
     */
    public static function inlineSvgs(string $html): array
    {
        if (preg_match_all('/<svg\b.*?<\/svg>/is', $html, $matches) === 0) {
            return [0, 0];
        }

        $bytes = 0;

        foreach ($matches[0] as $svg) {
            $bytes += strlen($svg);
        }

        return [count($matches[0]), $bytes];
    }

    public static function inlineScriptsBytes(string $html): int
    {
        if (preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $html, $matches, PREG_SET_ORDER) === 0) {
            return 0;
        }

        $bytes = 0;

        foreach ($matches as $match) {
            $attrs = $match[1];

            if (preg_match('/\bsrc\s*=/i', $attrs) === 1) {
                continue;
            }

            if (preg_match('/\btype\s*=\s*["\'](?:application\/(?:ld\+)?json|speculationrules|importmap)["\']/i', $attrs) === 1) {
                continue;
            }

            $bytes += strlen($match[2]);
        }

        return $bytes;
    }
}

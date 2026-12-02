<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit\Html;

use Olgun\PagePerformance\Audit\HtmlFinding;

/**
 * Deterministic SEO HTML defects (`missing-html-lang`, `missing-title`,
 * `missing-meta-description`, `missing-h1`, `multiple-h1`).
 */
final readonly class SeoHtmlCheck implements HtmlCheck
{
    /**
     * @return list<HtmlFinding>
     */
    public function check(HtmlAuditContext $context): array
    {
        $html = $context->html;
        $headOrHtml = $context->headOrHtml();
        $findings = [];

        if ($context->isEnabled('missing-html-lang')
            && preg_match('/<html\b[^>]*\blang\s*=\s*["\'][^"\']+["\']/i', $html) !== 1) {
            $findings[] = new HtmlFinding('missing-html-lang', '<html> is missing a lang attribute', true);
        }

        if ($context->isEnabled('missing-title')
            && (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $headOrHtml, $m) !== 1 || trim(strip_tags($m[1])) === '')) {
            $findings[] = new HtmlFinding('missing-title', '<title> is missing or empty', true);
        }

        if ($context->isEnabled('missing-meta-description') && ! self::hasMetaDescription($headOrHtml)) {
            $findings[] = new HtmlFinding('missing-meta-description', '<meta name="description"> is missing or empty', true);
        }

        $h1Count = preg_match_all('/<h1(?:\s[^>]*)?>/i', $html);

        if ($context->isEnabled('missing-h1') && $h1Count === 0) {
            $findings[] = new HtmlFinding('missing-h1', 'page has no <h1> heading', true);
        } elseif ($context->isEnabled('multiple-h1') && $h1Count > 1) {
            $findings[] = new HtmlFinding('multiple-h1', sprintf('page has %d <h1> headings (expected 1)', $h1Count), true);
        }

        return $findings;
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
}

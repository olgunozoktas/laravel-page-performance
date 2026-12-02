<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit\Html;

use Olgun\PagePerformance\Audit\HtmlAssetMetrics;
use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Audit\HtmlFinding;

/**
 * Runtime and DOM/asset HTML checks (`duplicate-alpine`, `missing-canonical`,
 * `large-dom`, `alpine-data-heavy`, `inline-svg-bloat`, `inline-script-heavy`).
 */
final readonly class DomAndAssetHtmlCheck implements HtmlCheck
{
    /**
     * @return list<HtmlFinding>
     */
    public function check(HtmlAuditContext $context): array
    {
        $html = $context->html;
        $headOrHtml = $context->headOrHtml();
        $findings = [];

        if ($context->isEnabled('duplicate-alpine') && self::hasDuplicateAlpine($html)) {
            $findings[] = new HtmlFinding(
                'duplicate-alpine',
                'page loads both Livewire and a separate Alpine.js script (causes double initialization)',
                true,
            );
        }

        if ($context->isEnabled('missing-canonical')
            && preg_match('/<link\b[^>]*\brel\s*=\s*["\'][^"\']*\bcanonical\b[^"\']*["\']/i', $headOrHtml) !== 1) {
            $findings[] = new HtmlFinding('missing-canonical', 'no <link rel="canonical"> tag in <head>', false);
        }

        $domNodes = $context->domNodes();

        if ($context->isEnabled('large-dom') && $domNodes > HtmlAuditor::LARGE_DOM_THRESHOLD) {
            $findings[] = new HtmlFinding(
                'large-dom',
                sprintf('%d HTML elements (> %d hurts INP and layout; consider pagination or content-visibility: auto)', $domNodes, HtmlAuditor::LARGE_DOM_THRESHOLD),
                false,
            );
        }

        $alpineBytes = $context->alpineDataBytes();

        if ($context->isEnabled('alpine-data-heavy') && $alpineBytes >= HtmlAuditor::ALPINE_DATA_HEAVY_BYTES) {
            $findings[] = new HtmlFinding(
                'alpine-data-heavy',
                sprintf('inline x-data attribute is %.1f KB (extract to Alpine.data() or reduce serialized payload)', $alpineBytes / 1_024),
                false,
            );
        }

        if ($context->isEnabled('inline-svg-bloat') && stripos($html, '<svg') !== false) {
            [$svgCount, $svgBytes] = HtmlAssetMetrics::inlineSvgs($html);

            if ($svgCount >= HtmlAuditor::INLINE_SVG_COUNT_THRESHOLD && $svgBytes >= HtmlAuditor::INLINE_SVG_BYTES_THRESHOLD) {
                $findings[] = new HtmlFinding(
                    'inline-svg-bloat',
                    sprintf('%d inline <svg> tags totaling %.1f KB (deduplicate repeated icons with <symbol>/<use> sprite to cut HTML and DOM nodes)', $svgCount, $svgBytes / 1_024),
                    false,
                );
            }
        }

        if ($context->isEnabled('inline-script-heavy') && stripos($html, '<script') !== false) {
            $scriptBytes = HtmlAssetMetrics::inlineScriptsBytes($html);

            if ($scriptBytes >= HtmlAuditor::INLINE_SCRIPT_BYTES_THRESHOLD) {
                $findings[] = new HtmlFinding(
                    'inline-script-heavy',
                    sprintf('%.1f KB of inline <script> in HTML (move static JS to cacheable deferred assets)', $scriptBytes / 1_024),
                    false,
                );
            }
        }

        return $findings;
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
}

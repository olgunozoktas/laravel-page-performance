<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

use Olgun\PagePerformance\Audit\Html\CoreWebVitalsHtmlCheck;
use Olgun\PagePerformance\Audit\Html\DomAndAssetHtmlCheck;
use Olgun\PagePerformance\Audit\Html\HtmlAuditContext;
use Olgun\PagePerformance\Audit\Html\HtmlCheck;
use Olgun\PagePerformance\Audit\Html\LcpAndClsExtendedCheck;
use Olgun\PagePerformance\Audit\Html\SeoHtmlCheck;

/**
 * Deterministic SEO, Core Web Vitals (LCP/INP/CLS), and Alpine/Livewire HTML auditor.
 *
 * Pattern: **Facade + Strategy + Shared Context** — composes stateless
 * {@see HtmlCheck} strategies over a single {@see HtmlAuditContext} so `<head>`,
 * DOM node count, and Alpine payload metrics are parsed once while new HTML
 * rules can be appended cleanly without editing this class.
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
     * @param  list<HtmlCheck>|null  $checks  optional custom strategy list (defaults to {@see self::defaultChecks()})
     */
    public static function audit(string $html, array $enabledChecks = [], ?array $checks = null): HtmlAuditResult
    {
        if ($html === '' || stripos($html, '<html') === false) {
            return HtmlAuditResult::empty();
        }

        $context = new HtmlAuditContext($html, $enabledChecks);
        $findings = [];

        foreach ($checks ?? self::defaultChecks() as $check) {
            foreach ($check->check($context) as $finding) {
                $findings[] = $finding;
            }
        }

        return new HtmlAuditResult(
            isHtmlDocument: true,
            domNodes: $context->domNodes(),
            alpineDataBytes: $context->alpineDataBytes(),
            findings: $findings,
        );
    }

    /**
     * Default stateless {@see HtmlCheck} strategy list (cached once per process).
     *
     * @return list<HtmlCheck>
     */
    public static function defaultChecks(): array
    {
        /** @var list<HtmlCheck>|null $cached */
        static $cached = null;

        return $cached ??= [
            new SeoHtmlCheck,
            new CoreWebVitalsHtmlCheck,
            new LcpAndClsExtendedCheck,
            new DomAndAssetHtmlCheck,
        ];
    }
}

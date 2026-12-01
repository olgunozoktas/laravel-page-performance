<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

/**
 * Aggregated SEO, Core Web Vitals, DOM, and Alpine findings for one HTML response.
 */
final readonly class HtmlAuditResult
{
    /**
     * @param  list<HtmlFinding>  $findings
     */
    public function __construct(
        public bool $isHtmlDocument,
        public int $domNodes,
        public int $alpineDataBytes,
        public array $findings,
    ) {}

    public static function empty(): self
    {
        return new self(false, 0, 0, []);
    }

    /**
     * @return list<HtmlFinding>
     */
    public function defects(): array
    {
        return array_values(array_filter($this->findings, static fn (HtmlFinding $f): bool => $f->isDefect));
    }

    /**
     * @return list<HtmlFinding>
     */
    public function characteristics(): array
    {
        return array_values(array_filter($this->findings, static fn (HtmlFinding $f): bool => ! $f->isDefect));
    }

    /**
     * @return list<string>
     */
    public function defectLabels(): array
    {
        return array_values(array_unique(array_map(static fn (HtmlFinding $f): string => $f->label, $this->defects())));
    }

    /**
     * @return list<string>
     */
    public function characteristicLabels(): array
    {
        return array_values(array_unique(array_map(static fn (HtmlFinding $f): string => $f->label, $this->characteristics())));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'is_html_document' => $this->isHtmlDocument,
            'dom_nodes' => $this->domNodes,
            'alpine_data_bytes' => $this->alpineDataBytes,
            'findings' => array_map(static fn (HtmlFinding $f): array => $f->toArray(), $this->findings),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

/**
 * One deterministic SEO, Core Web Vitals, or front-end finding on a rendered HTML page.
 */
final readonly class HtmlFinding
{
    public function __construct(
        public string $label,
        public string $evidence,
        public bool $isDefect,
    ) {}

    /**
     * @return array{finding: string, evidence: string, defect: bool}
     */
    public function toArray(): array
    {
        return [
            'finding' => $this->label,
            'evidence' => $this->evidence,
            'defect' => $this->isDefect,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report;

use Olgun\PagePerformance\PageDiagnosis;

/**
 * Immutable diagnostic finding extracted from one measured page or request.
 */
final readonly class PageFinding
{
    public function __construct(
        public string $finding,
        public string $evidence,
        public string $where = '',
    ) {}

    public function isDefect(): bool
    {
        return in_array($this->finding, PageDiagnosis::DEFECTS, true);
    }

    public function groupKey(): string
    {
        return $this->finding.'|'.$this->evidence.'|'.$this->where;
    }

    public function labelKey(): string
    {
        return $this->finding.' · '.$this->evidence;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\Audit\HtmlAuditResult;
use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Adapts {@see HtmlAuditResult} findings into
 * unified {@see PageFinding} rows.
 */
final readonly class HtmlFindingExtractor implements FindingExtractor
{
    /**
     * @param  list<string>  $labels
     * @return list<PageFinding>
     */
    public function extract(
        PageResult $result,
        RequestMeasurement $run,
        array $labels,
        ?float $runMedianMs,
    ): array {
        if ($run->htmlAudit === null) {
            return [];
        }

        $found = [];

        foreach ($run->htmlAudit->findings as $htmlFinding) {
            $found[] = new PageFinding(
                finding: $htmlFinding->label,
                evidence: $htmlFinding->evidence,
            );
        }

        return $found;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Extracts measurement jitter warnings (`noisy-measurement`).
 */
final readonly class MeasurementNoiseExtractor implements FindingExtractor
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
        if (! $result->isNoisy()) {
            return [];
        }

        return [
            new PageFinding(
                finding: 'noisy-measurement',
                evidence: sprintf('%.0f%% spread — this row\'s position is not trustworthy', $result->spreadPercent()),
            ),
        ];
    }
}

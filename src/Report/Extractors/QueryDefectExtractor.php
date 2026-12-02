<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Extracts deterministic database query defects (`repeated-query`, `n-plus-one`).
 */
final readonly class QueryDefectExtractor implements FindingExtractor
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
        $found = [];

        foreach ($run->queries->repeated() as $repeat) {
            $found[] = new PageFinding(
                finding: 'repeated-query',
                evidence: sprintf('x%d %s', $repeat['runs'], mb_strimwidth($repeat['sql'], 0, 58, '…')),
                where: $repeat['location'] ?? '',
            );
        }

        foreach ($run->queries->nPlusOne() as $loop) {
            $found[] = new PageFinding(
                finding: 'n-plus-one',
                evidence: sprintf('%d distinct bindings · %s', $loop['distinct_bindings'], mb_strimwidth($loop['sql'], 0, 44, '…')),
                where: $loop['location'] ?? '',
            );
        }

        return $found;
    }
}

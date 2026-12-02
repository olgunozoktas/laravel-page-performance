<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report;

use Olgun\PagePerformance\PageReport;
use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Strategy contract for extracting one family of diagnostic findings from a
 * measured page or request.
 *
 * Pattern: **Strategy** — replaces the 143-line procedural cascade in
 * {@see PageReport} so new diagnostics are added as
 * small focused classes without editing existing report orchestration.
 */
interface FindingExtractor
{
    /**
     * @param  list<string>  $labels  diagnosis labels for `$result`
     * @return list<PageFinding>
     */
    public function extract(
        PageResult $result,
        RequestMeasurement $run,
        array $labels,
        ?float $runMedianMs,
    ): array;
}

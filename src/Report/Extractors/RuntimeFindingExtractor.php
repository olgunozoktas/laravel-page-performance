<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Extracts request-level latency, vendor, cacheability, and DB-share findings
 * (`runaway`, `vendor-bound`, `uncacheable`, `db-bound`).
 */
final readonly class RuntimeFindingExtractor implements FindingExtractor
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

        if (in_array('runaway', $labels, true)) {
            $median = $runMedianMs ?? 0.0;
            $found[] = new PageFinding(
                finding: 'runaway',
                evidence: sprintf(
                    '%.0f ms — %.0fx the run median of %.1f ms, with no query, vendor call or component to explain it. Read the controller.',
                    $result->medianWallMs(),
                    $result->medianWallMs() / max($median, 0.01),
                    $median,
                ),
            );
        }

        if (in_array('vendor-bound', $labels, true)) {
            $found[] = new PageFinding(
                finding: 'vendor-bound',
                evidence: sprintf('outbound HTTP inside the render — %s', $run->outbound->summary()),
            );
        }

        if (in_array('uncacheable', $labels, true)) {
            $found[] = new PageFinding(
                finding: 'uncacheable',
                evidence: $run->carriesPerSessionState()
                    ? 'no-store — and this page carries a per-session token, so it could NOT be shared-cached anyway'
                    : 'Livewire set no-store; nothing per-session is on the page, so this one is worth questioning',
            );
        }

        if (in_array('db-bound', $labels, true)) {
            $slowest = $run->queries->slowest();
            $found[] = new PageFinding(
                finding: 'db-bound',
                evidence: sprintf('%.0f%% of the request is the database · slowest %.1f ms', $run->dbMs() / max($run->wallMs, 0.01) * 100, $slowest['ms'] ?? 0.0),
                where: $slowest['location'] ?? '',
            );
        }

        return $found;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Extracts wire-weight and Livewire snapshot size findings (`payload-heavy`, `snapshot-heavy`).
 */
final readonly class PayloadFindingExtractor implements FindingExtractor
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

        if (in_array('payload-heavy', $labels, true) || in_array('oversized-html', $labels, true)) {
            $found[] = new PageFinding(
                finding: 'payload-heavy',
                evidence: sprintf('%s over the wire (%s uncompressed)', self::kb($run->compressedBytes()), self::kb($run->bytes)),
            );
        }

        $heaviest = $run->snapshots->heaviest();

        if (in_array('snapshot-heavy', $labels, true) && $heaviest !== null) {
            $found[] = new PageFinding(
                finding: 'snapshot-heavy',
                evidence: sprintf('%s carries %s, sent up AND back per interaction', $heaviest['name'], self::kb($heaviest['bytes'])),
            );
        }

        return $found;
    }

    private static function kb(int $bytes): string
    {
        return $bytes >= 1_024 ? sprintf('%.0fK', $bytes / 1_024) : (string) $bytes;
    }
}

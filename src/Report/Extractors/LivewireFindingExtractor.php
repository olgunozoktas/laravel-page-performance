<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Extracts Livewire render-share and child-component bottleneck characteristics
 * (`livewire-bound`, `child-heavy`).
 */
final readonly class LivewireFindingExtractor implements FindingExtractor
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

        if (in_array('livewire-bound', $labels, true)) {
            $found[] = new PageFinding(
                finding: 'livewire-bound',
                evidence: sprintf('%.0f%% of the request is Livewire', $run->livewireMs / max($run->wallMs, 0.01) * 100),
            );
        }

        foreach ($run->components as $component) {
            if ($component->isChildHeavy($run->childMs)) {
                $largest = $component->largestChildMs($run->childMs);
                $childId = $component->largestChildId($run->childMs);

                $found[] = new PageFinding(
                    finding: 'child-heavy',
                    evidence: sprintf(
                        '%s spends %.0f%% of its %.1f ms render inside %s',
                        $component->name,
                        $largest / max($component->renderMs(), 0.01) * 100,
                        $component->renderMs(),
                        $childId === null ? 'a child' : $run->componentName($childId),
                    ),
                );
            }
        }

        return $found;
    }
}

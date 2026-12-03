<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\Cache\CacheProfiler;
use Olgun\PagePerformance\Eloquent\EloquentProfiler;
use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingCollector;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Extracts Eloquent lazy-loading (N+1 relation), bulk model hydration, and
 * duplicate per-request cache read findings.
 *
 * Pattern: **Strategy** plugged into {@see FindingCollector}.
 */
final readonly class EloquentAndCacheFindingExtractor implements FindingExtractor
{
    public function extract(
        PageResult $result,
        RequestMeasurement $run,
        array $labels,
        ?float $runMedianMs,
    ): array {
        $findings = [];

        if (in_array('lazy-loading', $labels, true)) {
            /** @var list<array{model: string, relation: string, count: int, location: string|null}> $lazyLoads */
            $lazyLoads = is_array($run->eloquentProfile['lazy_loads'] ?? null)
                ? $run->eloquentProfile['lazy_loads']
                : [];

            foreach (array_slice($lazyLoads, 0, 5) as $entry) {
                $shortModel = class_basename($entry['model']);
                $findings[] = new PageFinding(
                    finding: 'lazy-loading',
                    evidence: sprintf(
                        "%s::\$%s lazy-loaded %d× — eager-load with ->with('%s')",
                        $shortModel,
                        $entry['relation'],
                        $entry['count'],
                        $entry['relation'],
                    ),
                    where: $entry['location'] ?? 'location unknown',
                );
            }
        }

        if (in_array('model-hydration-heavy', $labels, true)) {
            $total = is_int($run->eloquentProfile['total_hydrated'] ?? null)
                ? $run->eloquentProfile['total_hydrated']
                : 0;
            $threshold = EloquentProfiler::configuredHydrationThreshold();
            /** @var array<string, int> $byModel */
            $byModel = is_array($run->eloquentProfile['by_model'] ?? null)
                ? $run->eloquentProfile['by_model']
                : [];
            $topParts = [];

            foreach (array_slice($byModel, 0, 3, true) as $class => $count) {
                $topParts[] = sprintf('%s(%d)', class_basename($class), $count);
            }

            $findings[] = new PageFinding(
                finding: 'model-hydration-heavy',
                evidence: sprintf(
                    '%d Eloquent models hydrated (> %d): %s — use select(), toBase(), paginate(), or chunkById()',
                    $total,
                    $threshold,
                    $topParts !== [] ? implode(', ', $topParts) : 'models',
                ),
            );
        }

        if (in_array('cache-duplicate-reads', $labels, true)) {
            $dupReads = is_int($run->cacheProfile['duplicate_reads'] ?? null)
                ? $run->cacheProfile['duplicate_reads']
                : 0;
            $threshold = CacheProfiler::configuredDuplicateThreshold();
            /** @var array<string, int> $dupKeys */
            $dupKeys = is_array($run->cacheProfile['duplicate_keys'] ?? null)
                ? $run->cacheProfile['duplicate_keys']
                : [];
            $topParts = [];

            foreach (array_slice($dupKeys, 0, 3, true) as $key => $count) {
                $topParts[] = sprintf('%s (%d×)', $key, $count);
            }

            $findings[] = new PageFinding(
                finding: 'cache-duplicate-reads',
                evidence: sprintf(
                    '%d redundant cache reads (> %d): %s — wrap hot reads with Cache::memo()',
                    $dupReads,
                    $threshold,
                    $topParts !== [] ? implode(', ', $topParts) : 'repeated keys',
                ),
            );
        }

        return $findings;
    }
}

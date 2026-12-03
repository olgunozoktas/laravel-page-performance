<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Illuminate\Database\Events\QueryExecuted;
use Olgun\PagePerformance\Cache\CacheProfiler;
use Olgun\PagePerformance\Eloquent\EloquentProfiler;
use Olgun\PagePerformance\Queries\QueryExplainAnalyzer;

/**
 * Coordinates per-request Eloquent hydration/lazy-load profiling, Laravel cache
 * telemetry, and optional read-only SQL `EXPLAIN` capture for {@see PageMeasurer}.
 *
 * Pattern: **Facade** grouping the per-request observers so {@see PageMeasurer}
 * stays concise and focused on request execution.
 */
final class MeasurementObservers
{
    public readonly EloquentProfiler $eloquent;

    public readonly CacheProfiler $cache;

    /**
     * Raw queries captured for the current run when `--explain` is enabled.
     * Cleared immediately after `EXPLAIN` finishes so bindings never persist.
     *
     * @var list<array{sql: string, bindings: list<mixed>, connection: string|null, ms: float, location: string|null}>
     */
    private array $rawExplainQueries = [];

    /**
     * @var array<int, list<array{sql: string, bindings: list<mixed>, connection: string|null, ms: float, location: string|null}>>
     */
    private array $rawQueriesByRun = [];

    public function __construct(
        public readonly bool $explain = false,
    ) {
        $this->eloquent = new EloquentProfiler;
        $this->cache = new CacheProfiler;
    }

    public function subscribe(): void
    {
        $this->eloquent->subscribe();
        $this->cache->subscribe();
    }

    public function unsubscribe(): void
    {
        $this->eloquent->unsubscribe();
        $this->cache->stopCapture();
        $this->rawExplainQueries = [];
        $this->rawQueriesByRun = [];
    }

    public function beginRun(bool $capturing): void
    {
        $this->rawExplainQueries = [];

        if ($capturing) {
            $this->eloquent->startCapture();
            $this->cache->startCapture();
        } else {
            $this->eloquent->stopCapture();
            $this->cache->stopCapture();
        }
    }

    public function endRun(int $runIndex): void
    {
        $this->eloquent->stopCapture();
        $this->cache->stopCapture();

        if ($this->explain) {
            $this->rawQueriesByRun[$runIndex] = $this->rawExplainQueries;
            $this->rawExplainQueries = [];
        }
    }

    public function recordQuery(QueryExecuted $query, ?string $location): void
    {
        if (! $this->explain || ! QueryExplainAnalyzer::isSafeToExplain($query->sql)) {
            return;
        }

        $this->rawExplainQueries[] = [
            'sql' => $query->sql,
            'bindings' => array_values($query->bindings),
            'connection' => $query->connectionName,
            'ms' => (float) $query->time,
            'location' => $location,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function eloquentSnapshot(): array
    {
        return $this->eloquent->isEmpty() ? [] : $this->eloquent->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function cacheSnapshot(): array
    {
        return $this->cache->isEmpty() ? [] : $this->cache->toArray();
    }

    /**
     * Explain the median representative run's top SELECT queries and discard all raw bindings.
     *
     * @return list<array<string, mixed>>
     */
    public function explainAndClear(int $medianRunIndex): array
    {
        if (! $this->explain) {
            return [];
        }

        $queries = $this->rawQueriesByRun[$medianRunIndex] ?? [];
        $this->rawQueriesByRun = [];
        $this->rawExplainQueries = [];

        return QueryExplainAnalyzer::explainTopQueries($queries);
    }
}

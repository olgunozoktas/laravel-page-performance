<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Cache\CacheProfiler;
use Olgun\PagePerformance\Eloquent\EloquentProfiler;
use Olgun\PagePerformance\Queries\QueryExplainAnalyzer;

/**
 * Benchmarks Eloquent hydration/lazy-load profiling, Cache telemetry aggregation,
 * and read-only SQL EXPLAIN plan parsing.
 */
final class EloquentCacheExplainCase extends AbstractBenchmarkCase
{
    public function id(): string
    {
        return 'query.eloquent-cache-explain';
    }

    public function suite(): string
    {
        return 'query';
    }

    public function label(): string
    {
        return 'Eloquent/Cache profilers & SQL EXPLAIN plan parser';
    }

    public function defaultIterations(): int
    {
        return 2_000;
    }

    public function runOnce(int $iterations): string
    {
        $sqlitePlan = [
            'SCAN orders',
            'USE TEMP B-TREE FOR ORDER BY',
        ];
        $sql = 'select * from orders where customer_id = ? and status = ? order by created_at desc';
        $lastCount = 0;

        for ($i = 0; $i < $iterations; $i++) {
            $eloquent = new EloquentProfiler;
            $eloquent->recordHydration('App\\Models\\Order', 25);
            $eloquent->recordLazyLoad('App\\Models\\Order', 'customer', 'app/Http/Controllers/OrderController.php:22');

            $cache = new CacheProfiler;
            $cache->recordHit('settings.site');
            $cache->recordHit('settings.site');
            $cache->recordMiss('nav.menu');
            $cache->recordWrite('nav.menu');

            $parsed = QueryExplainAnalyzer::parseSqlitePlan($sqlitePlan);
            $suggestion = QueryExplainAnalyzer::suggestIndex($sql, $parsed['tables_scanned'][0] ?? 'orders');

            $lastCount = $eloquent->totalHydrated()
                + count($cache->duplicateKeys())
                + count($parsed['flags'])
                + ($suggestion !== null ? 1 : 0);
        }

        return 'count='.$lastCount;
    }
}

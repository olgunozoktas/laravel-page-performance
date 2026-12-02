<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Trace\TraceRecorder;

/**
 * Benchmarks {@see TraceRecorder} incremental span self-time accounting and SQL
 * shape aggregation across 1,000 nested Blade spans and 100 SQL queries.
 */
final class TraceRecorderCase extends AbstractBenchmarkCase
{
    public function id(): string
    {
        return 'query.trace-recorder';
    }

    public function suite(): string
    {
        return 'query';
    }

    public function label(): string
    {
        return 'TraceRecorder (1,000 nested spans + 100 SQL + finalize)';
    }

    public function defaultIterations(): int
    {
        return 5;
    }

    public function runOnce(int $iterations): string
    {
        $recorder = new TraceRecorder;
        $summary = '';

        for ($iter = 0; $iter < $iterations; $iter++) {
            $recorder->startRequest('/catalog', 'GET');
            $recorder->startSpan('x-layout', 'compiled', 'resources/views/components/layout.blade.php');

            for ($c = 0; $c < 20; $c++) {
                $recorder->startSpan('x-card', 'compiled', 'resources/views/components/card.blade.php');

                for ($b = 0; $b < 49; $b++) {
                    $recorder->startSpan('x-badge', 'memoized', 'resources/views/components/badge.blade.php');
                    $recorder->stopSpan(true);
                }

                $recorder->stopSpan();
            }

            $recorder->stopSpan();

            for ($q = 0; $q < 100; $q++) {
                $recorder->recordQuery(
                    $q % 4 === 0
                        ? 'select * from "products" where lower(sku) = ? and name like ?'
                        : 'select "id", "title" from "products" where "category_id" = '.($q % 10),
                    $q === 0 ? 74.2 : 1.2,
                    $q % 4 === 0 ? ['sku-'.$q, '%promo%'] : [],
                );
            }

            $trace = $recorder->finalize(responseBytes: 185_000, gzipBytes: 24_000, optimizerEnabled: true);
            $totalComps = is_numeric($trace['total_components'] ?? null) ? (int) $trace['total_components'] : 0;
            $sqlCount = is_numeric($trace['sql_count'] ?? null) ? (int) $trace['sql_count'] : 0;
            $sqlDups = is_numeric($trace['sql_duplicates'] ?? null) ? (int) $trace['sql_duplicates'] : 0;
            $sqlQueries = is_array($trace['sql_queries'] ?? null) ? count($trace['sql_queries']) : 0;
            $summary = sprintf('%d:%d:%d:%d', $totalComps, $sqlCount, $sqlDups, $sqlQueries);
        }

        return $summary;
    }
}

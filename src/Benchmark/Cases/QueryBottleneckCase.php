<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\QueryDigest;

/**
 * Benchmarks {@see QueryDigest} normalization, binding fingerprinting, slow-query
 * detection, and cumulative SQL bottleneck ranking across 150 realistic queries.
 */
final class QueryBottleneckCase extends AbstractBenchmarkCase
{
    /** @var list<array{sql: string, bindings: string, ms: float, location: string|null}> */
    private array $queries = [];

    public function id(): string
    {
        return 'query.digest-and-bottlenecks';
    }

    public function suite(): string
    {
        return 'query';
    }

    public function label(): string
    {
        return 'QueryDigest + QueryBottleneckAnalyzer (150 queries)';
    }

    public function defaultIterations(): int
    {
        return 50;
    }

    public function prepare(int $iterations): void
    {
        $this->queries = [];

        // Repeated exact queries
        for ($i = 0; $i < 20; $i++) {
            $this->queries[] = [
                'sql' => 'select "id", "name" from "settings" where "tenant_id" = ?',
                'bindings' => QueryDigest::bindingKey([1]),
                'ms' => 1.4,
                'location' => 'app/Services/TenantSettings.php:34',
            ];
        }

        // N+1 lookups
        for ($i = 1; $i <= 40; $i++) {
            $this->queries[] = [
                'sql' => 'select * from "profiles" where "user_id" = ?',
                'bindings' => QueryDigest::bindingKey([$i]),
                'ms' => 2.1,
                'location' => 'app/Http/Controllers/DirectoryController.php:62',
            ];
        }

        // Chunked IN lists of varying arity
        for ($i = 1; $i <= 30; $i++) {
            $arity = ($i % 5) + 2;
            $placeholders = implode(', ', array_fill(0, $arity, '?'));
            $this->queries[] = [
                'sql' => sprintf('select "id", "slug" from "tags" where "post_id" in (%s)', $placeholders),
                'bindings' => QueryDigest::bindingKey(range($i, $i + $arity - 1)),
                'ms' => 3.0,
                'location' => 'app/Http/Controllers/DirectoryController.php:78',
            ];
        }

        // Slow anti-pattern queries (SELECT *, LEADING-%, FUNC-IN-WHERE, OFFSET)
        for ($i = 0; $i < 60; $i++) {
            $this->queries[] = [
                'sql' => ($i % 3 === 0)
                    ? 'select * from "orders" where lower(email) = ? and code like ? limit 25 offset 300'
                    : 'select "id", "total" from "orders" where "status" = ? order by "id" desc limit 25',
                'bindings' => QueryDigest::bindingKey(($i % 3 === 0) ? ['user'.$i.'@example.test', '%VIP%'] : ['paid']),
                'ms' => ($i % 15 === 0) ? 68.5 : 1.8,
                'location' => 'app/Http/Controllers/OrderController.php:48',
            ];
        }
    }

    public function runOnce(int $iterations): string
    {
        $summary = '';

        for ($i = 0; $i < $iterations; $i++) {
            $digest = QueryDigest::of($this->queries);
            $shapes = $digest->topShapes(15, 50.0);
            $slow = $digest->slowQueries(50.0);
            $digest->toArray();
            $summary = sprintf(
                '%d:%d:%d:%d:%.2f',
                $digest->count(),
                $digest->avoidableExecutions(),
                count($slow),
                count($shapes),
                $shapes[0]['total_ms'] ?? 0.0,
            );
        }

        return $summary;
    }
}

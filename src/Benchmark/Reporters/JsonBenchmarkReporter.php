<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Reporters;

use Olgun\PagePerformance\Benchmark\BenchmarkBaseline;

/**
 * Machine-readable JSON reporter for CI pipelines, dashboards, and scripts.
 */
final readonly class JsonBenchmarkReporter implements BenchmarkReporter
{
    public function formatName(): string
    {
        return 'json';
    }

    /**
     * @param  array<string, mixed>|null  $comparison
     */
    public function render(BenchmarkBaseline $run, ?array $comparison = null): string
    {
        $payload = $run->toArray();

        if ($comparison !== null) {
            $payload['comparison'] = $comparison;
        }

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

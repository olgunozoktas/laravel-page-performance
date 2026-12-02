<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Reporters;

use Olgun\PagePerformance\Benchmark\BenchmarkBaseline;

/**
 * Strategy contract for formatting a completed {@see BenchmarkBaseline} run
 * (and optional A/B baseline comparison).
 *
 * Pattern: **Strategy** — adding a new output format (CSV, GitHub Actions
 * annotation, HTML) is a single class without editing the CLI command or runner.
 */
interface BenchmarkReporter
{
    public function formatName(): string;

    /**
     * @param  array<string, mixed>|null  $comparison  output of {@see BenchmarkBaseline::compareAgainst()}
     */
    public function render(BenchmarkBaseline $run, ?array $comparison = null): string;
}

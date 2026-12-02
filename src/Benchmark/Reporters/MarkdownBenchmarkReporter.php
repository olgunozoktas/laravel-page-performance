<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Reporters;

use Olgun\PagePerformance\Benchmark\BenchmarkBaseline;

/**
 * GitHub-Flavored Markdown reporter ready to paste into README.md, CHANGELOG.md,
 * or PR descriptions — with automatic baseline speedup columns when comparing.
 */
final readonly class MarkdownBenchmarkReporter implements BenchmarkReporter
{
    public function formatName(): string
    {
        return 'markdown';
    }

    /**
     * @param  array<string, mixed>|null  $comparison
     */
    public function render(BenchmarkBaseline $run, ?array $comparison = null): string
    {
        $meta = $run->meta;
        $php = is_string($meta['php_version'] ?? null) ? $meta['php_version'] : PHP_VERSION;
        $opcache = ($meta['opcache_cli'] ?? false) === true ? 'on' : 'off';
        $runs = is_numeric($meta['runs'] ?? null) ? (int) $meta['runs'] : 1;
        $date = is_string($meta['timestamp'] ?? null) ? substr($meta['timestamp'], 0, 10) : gmdate('Y-m-d');

        $lines = [
            sprintf('_Measured %s · PHP %s · opcache %s · median of %d runs (`getrusage()` CPU ms)_', $date, $php, $opcache, $runs),
            '',
        ];

        $cmpById = [];

        if (is_array($comparison['rows'] ?? null)) {
            foreach ($comparison['rows'] as $row) {
                if (is_array($row) && is_string($row['id'] ?? null)) {
                    $cmpById[$row['id']] = $row;
                }
            }
        }

        if ($cmpById !== []) {
            $lines[] = '| Benchmark | Ops | Baseline CPU | Current CPU | Speedup | Parity |';
            $lines[] = '|---|---:|---:|---:|---:|:---:|';

            foreach ($run->results as $result) {
                $cmp = $cmpById[$result->id] ?? null;
                $baseCell = is_array($cmp) && is_numeric($cmp['baseline_cpu_ms'] ?? null)
                    ? sprintf('`%.3f ms`', (float) $cmp['baseline_cpu_ms'])
                    : '—';
                $speedCell = is_array($cmp) && is_numeric($cmp['speedup'] ?? null) && is_numeric($cmp['delta_percent'] ?? null)
                    ? sprintf('**%.2fx** (`%+.1f%%`)', (float) $cmp['speedup'], (float) $cmp['delta_percent'])
                    : '—';
                $parityCell = $this->parityLabel($result->parityChecked, $result->parityPassed, is_array($cmp) ? (bool) ($cmp['parity_match'] ?? true) : true);

                $lines[] = sprintf(
                    '| %s (`%s`) | %s | %s | **`%.3f ms`** | %s | %s |',
                    $result->label,
                    $result->id,
                    number_format($result->iterations),
                    $baseCell,
                    $result->medianCpuMs,
                    $speedCell,
                    $parityCell,
                );
            }

            return implode("\n", $lines);
        }

        $lines[] = '| Benchmark | Suite | Ops | Median CPU | Wall | µs/op | Spread | Parity |';
        $lines[] = '|---|---|---:|---:|---:|---:|---:|:---:|';

        foreach ($run->results as $result) {
            $lines[] = sprintf(
                '| %s (`%s`) | `%s` | %s | **`%.3f ms`** | `%.3f ms` | `%.2f` | `%.1f%%` | %s |',
                $result->label,
                $result->id,
                $result->suite,
                number_format($result->iterations),
                $result->medianCpuMs,
                $result->medianWallMs,
                $result->microsecondsPerOp(),
                $result->spreadPercent,
                $this->parityLabel($result->parityChecked, $result->parityPassed, true),
            );
        }

        return implode("\n", $lines);
    }

    private function parityLabel(bool $checked, bool $passed, bool $baselineMatch): string
    {
        if (! $passed || ! $baselineMatch) {
            return 'FAIL';
        }

        return $checked ? 'exact' : 'ok';
    }
}

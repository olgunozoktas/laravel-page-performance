<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Reporters;

use Olgun\PagePerformance\Benchmark\BenchmarkBaseline;

/**
 * Plain-text / terminal table reporter (also exposes structured headers and rows
 * for Symfony Console `$this->table()`).
 */
final readonly class TableBenchmarkReporter implements BenchmarkReporter
{
    public function formatName(): string
    {
        return 'table';
    }

    /**
     * @param  array<string, mixed>|null  $comparison
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    public function tableData(BenchmarkBaseline $run, ?array $comparison = null): array
    {
        $cmpById = [];

        if (is_array($comparison['rows'] ?? null)) {
            foreach ($comparison['rows'] as $row) {
                if (is_array($row) && is_string($row['id'] ?? null)) {
                    $cmpById[$row['id']] = $row;
                }
            }
        }

        if ($cmpById !== []) {
            $rows = [];

            foreach ($run->results as $result) {
                $cmp = $cmpById[$result->id] ?? null;
                $baseMs = is_array($cmp) && is_numeric($cmp['baseline_cpu_ms'] ?? null)
                    ? sprintf('%.3f', (float) $cmp['baseline_cpu_ms'])
                    : '—';
                $delta = is_array($cmp) && is_numeric($cmp['speedup'] ?? null) && is_numeric($cmp['delta_percent'] ?? null)
                    ? sprintf('%.2fx (%+.1f%%)', (float) $cmp['speedup'], (float) $cmp['delta_percent'])
                    : 'new';
                $status = is_array($cmp) && is_string($cmp['status'] ?? null) ? $cmp['status'] : 'new';

                if (! $result->parityPassed) {
                    $status = 'PARITY-FAIL';
                }

                $rows[] = [
                    $result->id,
                    $result->suite,
                    number_format($result->iterations),
                    $baseMs,
                    sprintf('%.3f', $result->medianCpuMs),
                    $delta,
                    sprintf('%.1f%%', $result->spreadPercent),
                    $status,
                ];
            }

            return [
                'headers' => ['benchmark', 'suite', 'ops', 'base ms', 'curr ms', 'speedup', 'spread', 'status'],
                'rows' => $rows,
            ];
        }

        $rows = [];

        foreach ($run->results as $result) {
            $parity = ! $result->parityPassed
                ? 'FAIL'
                : ($result->parityChecked ? 'exact' : 'ok');

            $rows[] = [
                $result->id,
                $result->suite,
                number_format($result->iterations),
                sprintf('%.3f', $result->medianCpuMs),
                sprintf('%.3f', $result->medianWallMs),
                sprintf('%.2f', $result->microsecondsPerOp()),
                sprintf('%.1f%%', $result->spreadPercent),
                $parity,
            ];
        }

        return [
            'headers' => ['benchmark', 'suite', 'ops', 'cpu ms', 'wall ms', 'us/op', 'spread', 'parity'],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $comparison
     */
    public function render(BenchmarkBaseline $run, ?array $comparison = null): string
    {
        ['headers' => $headers, 'rows' => $rows] = $this->tableData($run, $comparison);
        $lines = [implode(' | ', $headers)];

        foreach ($rows as $row) {
            $lines[] = implode(' | ', $row);
        }

        return implode("\n", $lines);
    }
}

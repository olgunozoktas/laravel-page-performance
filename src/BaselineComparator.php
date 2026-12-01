<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use JsonException;

/**
 * Deterministic CI performance regression gate for `perf:pages`.
 *
 * Compares deterministic per-page counters ONLY (`queries`, `duplicates`,
 * `n_plus_one`, `html_defects`, `blade_unoptimized`, `wire_bytes`, and
 * `snapshot_bytes`) — NEVER wall-clock milliseconds or memory, which vary
 * across machines and parallel CI runners.
 */
final readonly class BaselineComparator
{
    public const int FORMAT_VERSION = 1;

    private const array STRICT_METRICS = [
        'queries',
        'duplicates',
        'n_plus_one',
        'html_defects',
        'blade_unoptimized',
    ];

    private const array BYTE_METRICS = [
        'wire_bytes',
        'snapshot_bytes',
    ];

    /**
     * Extract deterministic per-page metrics from measured {@see PageResult}s.
     *
     * @param  list<PageResult>  $results
     * @return array{
     *   version: int,
     *   generated_at: string,
     *   pages: array<string, array{
     *     queries: int,
     *     duplicates: int,
     *     n_plus_one: int,
     *     wire_bytes: int,
     *     snapshot_bytes: int,
     *     html_defects: int,
     *     blade_unoptimized: int,
     *   }>
     * }
     */
    public static function extract(array $results): array
    {
        $pages = [];

        foreach ($results as $result) {
            $run = $result->representative();

            if (! $run instanceof RequestMeasurement || ! $run->answeredWithThePage()) {
                continue;
            }

            $strategies = is_array($run->bladeProfile['strategies'] ?? null)
                ? $run->bladeProfile['strategies']
                : [];
            $bladeUnoptimized = is_numeric($strategies['blade'] ?? null) ? (int) $strategies['blade'] : 0;

            $pages[$result->route->label()] = [
                'queries' => $run->queries->count(),
                'duplicates' => $run->queries->avoidableExecutions(),
                'n_plus_one' => count($run->queries->nPlusOne()),
                'wire_bytes' => $run->compressedBytes(),
                'snapshot_bytes' => $run->snapshots->totalBytes(),
                'html_defects' => $run->htmlAudit !== null ? count($run->htmlAudit->defects()) : 0,
                'blade_unoptimized' => $bladeUnoptimized,
            ];
        }

        ksort($pages);

        return [
            'version' => self::FORMAT_VERSION,
            'generated_at' => gmdate('c'),
            'pages' => $pages,
        ];
    }

    /**
     * @param  array<string, mixed>  $baseline
     */
    public static function save(string $path, array $baseline): void
    {
        $dir = dirname($path);

        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $encoded = json_encode($baseline, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $tmp = $path.'.'.getmypid().'.tmp';
        file_put_contents($tmp, $encoded);
        @rename($tmp, $path);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function load(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ! is_array($decoded['pages'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Compare `$current` against `$baseline`.
     *
     * @param  array<string, mixed>  $baseline
     * @param  array<string, mixed>  $current
     * @return array{
     *   passed: bool,
     *   regressions: list<array{page: string, metric: string, baseline: int, current: int, delta: int}>,
     *   improvements: list<array{page: string, metric: string, baseline: int, current: int, delta: int}>,
     *   new_pages: list<string>,
     * }
     */
    public static function compare(
        array $baseline,
        array $current,
        float $byteTolerancePercent = 5.0,
        int $minByteDelta = 256,
    ): array {
        /** @var array<string, array<string, mixed>> $basePages */
        $basePages = is_array($baseline['pages'] ?? null) ? $baseline['pages'] : [];
        /** @var array<string, array<string, mixed>> $currPages */
        $currPages = is_array($current['pages'] ?? null) ? $current['pages'] : [];

        $regressions = [];
        $improvements = [];
        $newPages = [];

        foreach ($currPages as $page => $metrics) {
            if (! isset($basePages[$page])) {
                $newPages[] = $page;

                continue;
            }

            $baseMetrics = $basePages[$page];

            foreach (self::STRICT_METRICS as $metric) {
                $before = is_numeric($baseMetrics[$metric] ?? null) ? (int) $baseMetrics[$metric] : 0;
                $after = is_numeric($metrics[$metric] ?? null) ? (int) $metrics[$metric] : 0;
                $delta = $after - $before;

                if ($delta > 0) {
                    $regressions[] = ['page' => $page, 'metric' => $metric, 'baseline' => $before, 'current' => $after, 'delta' => $delta];
                } elseif ($delta < 0) {
                    $improvements[] = ['page' => $page, 'metric' => $metric, 'baseline' => $before, 'current' => $after, 'delta' => $delta];
                }
            }

            foreach (self::BYTE_METRICS as $metric) {
                $before = is_numeric($baseMetrics[$metric] ?? null) ? (int) $baseMetrics[$metric] : 0;
                $after = is_numeric($metrics[$metric] ?? null) ? (int) $metrics[$metric] : 0;
                $delta = $after - $before;
                $allowedBytes = max($minByteDelta, (int) ceil($before * (max(0.0, $byteTolerancePercent) / 100.0)));

                if ($delta > $allowedBytes) {
                    $regressions[] = ['page' => $page, 'metric' => $metric, 'baseline' => $before, 'current' => $after, 'delta' => $delta];
                } elseif ($delta < -$minByteDelta) {
                    $improvements[] = ['page' => $page, 'metric' => $metric, 'baseline' => $before, 'current' => $after, 'delta' => $delta];
                }
            }
        }

        return [
            'passed' => $regressions === [],
            'regressions' => $regressions,
            'improvements' => $improvements,
            'new_pages' => $newPages,
        ];
    }
}

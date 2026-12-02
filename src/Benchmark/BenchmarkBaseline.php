<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark;

/**
 * Immutable benchmark run snapshot and A/B comparator.
 *
 * Pattern: **Memento** — captures the complete state of a benchmark run
 * (environment metadata + per-case CPU/wall/memory/parity-hash stats) into an
 * opaque JSON artifact (`--save=`) and compares any future run against it
 * (`--compare=`) without coupling the runner to storage details.
 */
final readonly class BenchmarkBaseline
{
    public const int SCHEMA_VERSION = 1;

    /** Minimum absolute CPU delta in ms before calling a percentage change a regression. */
    public const float MIN_REGRESSION_DELTA_MS = 0.25;

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, BenchmarkResult>  $results  keyed by case ID
     */
    public function __construct(
        public array $meta,
        public array $results,
    ) {}

    public function hasParityFailures(): bool
    {
        foreach ($this->results as $result) {
            if (! $result->parityPassed) {
                return true;
            }
        }

        return false;
    }

    public function save(string $path): void
    {
        $dir = dirname($path);

        if ($dir !== '' && $dir !== '.' && ! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $json = json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($path, $json."\n");
    }

    public static function load(string $path): ?self
    {
        if (! is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! is_array($decoded['results'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $meta */
        $meta = is_array($decoded['meta'] ?? null) ? $decoded['meta'] : [];
        $results = [];

        foreach ($decoded['results'] as $id => $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $typed */
                $typed = $entry;
                $result = BenchmarkResult::fromArray($typed);
                $key = is_string($id) && $id !== '' ? $id : $result->id;
                $results[$key] = $result;
            }
        }

        return new self($meta, $results);
    }

    /**
     * Compare this run (candidate) against an earlier saved baseline snapshot.
     *
     * @return array{
     *   passed: bool,
     *   threshold_percent: float,
     *   baseline_meta: array<string, mixed>,
     *   rows: list<array{
     *     id: string,
     *     label: string,
     *     baseline_cpu_ms: float,
     *     current_cpu_ms: float,
     *     speedup: float,
     *     delta_percent: float,
     *     parity_match: bool,
     *     status: string,
     *   }>,
     *   regressions: list<string>,
     *   parity_mismatches: list<string>,
     * }
     */
    public function compareAgainst(self $baseline, float $regressionThresholdPercent = 15.0): array
    {
        $rows = [];
        $regressions = [];
        $parityMismatches = [];

        foreach ($this->results as $id => $current) {
            if (! isset($baseline->results[$id])) {
                continue;
            }

            $base = $baseline->results[$id];
            $baseCpu = max(0.001, $base->medianCpuMs);
            $currCpu = max(0.001, $current->medianCpuMs);
            $speedup = round($baseCpu / $currCpu, 2);
            $deltaPct = round((($currCpu - $baseCpu) / $baseCpu) * 100.0, 1);
            $deltaMs = $currCpu - $baseCpu;

            $sameIterations = $base->iterations === $current->iterations;
            $parityMatch = ! $sameIterations
                || $base->outputHash === ''
                || $current->outputHash === ''
                || $base->outputHash === $current->outputHash;

            if (! $parityMatch) {
                $status = 'parity-mismatch';
                $parityMismatches[] = $id;
            } elseif ($deltaPct > $regressionThresholdPercent && $deltaMs >= self::MIN_REGRESSION_DELTA_MS) {
                $status = 'regression';
                $regressions[] = $id;
            } elseif ($deltaPct <= -5.0 && $deltaMs <= -self::MIN_REGRESSION_DELTA_MS) {
                $status = 'faster';
            } else {
                $status = 'same';
            }

            $rows[] = [
                'id' => $id,
                'label' => $current->label,
                'baseline_cpu_ms' => round($base->medianCpuMs, 3),
                'current_cpu_ms' => round($current->medianCpuMs, 3),
                'speedup' => $speedup,
                'delta_percent' => $deltaPct,
                'parity_match' => $parityMatch,
                'status' => $status,
            ];
        }

        return [
            'passed' => $regressions === [] && $parityMismatches === [] && ! $this->hasParityFailures(),
            'threshold_percent' => $regressionThresholdPercent,
            'baseline_meta' => $baseline->meta,
            'rows' => $rows,
            'regressions' => $regressions,
            'parity_mismatches' => $parityMismatches,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $serialized = [];

        foreach ($this->results as $id => $result) {
            $serialized[$id] = $result->toArray();
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'meta' => $this->meta,
            'results' => $serialized,
        ];
    }
}

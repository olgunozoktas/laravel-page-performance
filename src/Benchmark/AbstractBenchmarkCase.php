<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark;

/**
 * Base class fixing the benchmark measurement protocol across all cases.
 *
 * Pattern: **Template Method** — `execute()` locks the statistically sound order
 * (prepare -> reference parity check -> warmup -> GC settle -> N timed runs
 * capturing `getrusage()` CPU + `hrtime()` wall + memory delta + SHA-256 hash ->
 * median/spread statistics -> cleanup in `finally`). Concrete subclasses override
 * only `prepare()`, `runOnce()`, and optionally `referenceOutput()` / `cleanup()`.
 */
abstract class AbstractBenchmarkCase implements BenchmarkCase
{
    public function prepare(int $iterations): void {}

    public function referenceOutput(int $iterations): ?string
    {
        return null;
    }

    public function cleanup(): void {}

    final public function execute(int $runs = 7, int $warmup = 1, float $scale = 1.0): BenchmarkResult
    {
        $measuredRuns = max(1, $runs);
        $warmupRuns = max(1, $warmup);
        $iterations = max(1, (int) round($this->defaultIterations() * max(0.01, $scale)));

        $this->prepare($iterations);

        try {
            $reference = $this->referenceOutput($iterations);
            $referenceHash = $reference !== null ? hash('sha256', $reference) : null;

            $output = '';

            for ($w = 0; $w < $warmupRuns; $w++) {
                $output = $this->runOnce($iterations);
            }

            $outputHash = hash('sha256', $output);
            $outputBytes = strlen($output);
            $parityChecked = $referenceHash !== null;
            $parityPassed = $referenceHash === null || hash_equals($referenceHash, $outputHash);

            // Settle setup/warmup garbage before starting timed samples.
            gc_collect_cycles();

            $cpuSamples = [];
            $wallSamples = [];
            $memoryDeltas = [];

            for ($i = 0; $i < $measuredRuns; $i++) {
                $memBefore = memory_get_usage(false);
                $ruStart = getrusage();
                $wallStart = hrtime(true);

                $sampleOutput = $this->runOnce($iterations);

                $wallMs = (hrtime(true) - $wallStart) / 1e6;
                $ruEnd = getrusage();
                $memDelta = max(0, memory_get_usage(false) - $memBefore);

                $cpuMs = self::cpuMsBetween($ruStart, $ruEnd);

                if ($cpuMs <= 0.0 && $wallMs > 0.0) {
                    $cpuMs = $wallMs;
                }

                if ($parityPassed && hash('sha256', $sampleOutput) !== $outputHash) {
                    $parityPassed = false;
                }

                $cpuSamples[] = $cpuMs;
                $wallSamples[] = $wallMs;
                $memoryDeltas[] = $memDelta;
            }

            $sortedCpu = $cpuSamples;
            $sortedWall = $wallSamples;
            $sortedMem = $memoryDeltas;
            sort($sortedCpu);
            sort($sortedWall);
            sort($sortedMem);

            $medianCpu = self::median($sortedCpu);
            $minCpu = $sortedCpu[0];
            $maxCpu = $sortedCpu[count($sortedCpu) - 1];
            $medianWall = self::median($sortedWall);
            $medianMemKb = self::median($sortedMem) / 1_024.0;
            $spread = $medianCpu > 0.0 ? (($maxCpu - $minCpu) / $medianCpu) * 100.0 : 0.0;

            return new BenchmarkResult(
                id: $this->id(),
                suite: $this->suite(),
                label: $this->label(),
                iterations: $iterations,
                runs: $measuredRuns,
                medianCpuMs: $medianCpu,
                minCpuMs: $minCpu,
                maxCpuMs: $maxCpu,
                medianWallMs: $medianWall,
                spreadPercent: $spread,
                memoryDeltaKb: $medianMemKb,
                outputBytes: $outputBytes,
                outputHash: substr($outputHash, 0, 12),
                parityChecked: $parityChecked,
                parityPassed: $parityPassed,
                cpuSamplesMs: $cpuSamples,
                wallSamplesMs: $wallSamples,
            );
        } finally {
            $this->cleanup();
        }
    }

    /**
     * @param  array<array-key, mixed>|false  $start
     * @param  array<array-key, mixed>|false  $end
     */
    private static function cpuMsBetween(array|false $start, array|false $end): float
    {
        if (! is_array($start) || ! is_array($end)) {
            return 0.0;
        }

        $num = static fn (array $ru, string $key): float => is_numeric($ru[$key] ?? null) ? (float) $ru[$key] : 0.0;

        $userStart = $num($start, 'ru_utime.tv_sec') * 1000.0 + $num($start, 'ru_utime.tv_usec') / 1000.0;
        $sysStart = $num($start, 'ru_stime.tv_sec') * 1000.0 + $num($start, 'ru_stime.tv_usec') / 1000.0;
        $userEnd = $num($end, 'ru_utime.tv_sec') * 1000.0 + $num($end, 'ru_utime.tv_usec') / 1000.0;
        $sysEnd = $num($end, 'ru_stime.tv_sec') * 1000.0 + $num($end, 'ru_stime.tv_usec') / 1000.0;

        return max(0.0, ($userEnd - $userStart) + ($sysEnd - $sysStart));
    }

    /**
     * @param  non-empty-list<int|float>  $sorted
     */
    private static function median(array $sorted): float
    {
        $count = count($sorted);
        $mid = intdiv($count, 2);

        return $count % 2 === 1
            ? (float) $sorted[$mid]
            : ((float) $sorted[$mid - 1] + (float) $sorted[$mid]) / 2.0;
    }
}

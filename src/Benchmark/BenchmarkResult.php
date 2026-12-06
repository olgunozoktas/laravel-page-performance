<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark;

/**
 * Immutable statistical summary of one executed {@see BenchmarkCase}.
 */
final readonly class BenchmarkResult
{
    /**
     * @param  list<float>  $cpuSamplesMs
     * @param  list<float>  $wallSamplesMs
     */
    public function __construct(
        public string $id,
        public string $suite,
        public string $label,
        public int $iterations,
        public int $runs,
        public float $medianCpuMs,
        public float $minCpuMs,
        public float $maxCpuMs,
        public float $medianWallMs,
        public float $spreadPercent,
        public float $memoryDeltaKb,
        public int $outputBytes,
        public string $outputHash,
        public bool $parityChecked,
        public bool $parityPassed,
        public array $cpuSamplesMs = [],
        public array $wallSamplesMs = [],
        public ?float $loadAtStart = null,
    ) {}

    /** The same result with the 1-minute load that the runner read just before the case started. */
    public function withLoadAtStart(?float $load): self
    {
        return new self(
            id: $this->id,
            suite: $this->suite,
            label: $this->label,
            iterations: $this->iterations,
            runs: $this->runs,
            medianCpuMs: $this->medianCpuMs,
            minCpuMs: $this->minCpuMs,
            maxCpuMs: $this->maxCpuMs,
            medianWallMs: $this->medianWallMs,
            spreadPercent: $this->spreadPercent,
            memoryDeltaKb: $this->memoryDeltaKb,
            outputBytes: $this->outputBytes,
            outputHash: $this->outputHash,
            parityChecked: $this->parityChecked,
            parityPassed: $this->parityPassed,
            cpuSamplesMs: $this->cpuSamplesMs,
            wallSamplesMs: $this->wallSamplesMs,
            loadAtStart: $load,
        );
    }

    public function microsecondsPerOp(): float
    {
        return $this->iterations > 0 ? ($this->medianCpuMs * 1000.0) / $this->iterations : 0.0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'suite' => $this->suite,
            'label' => $this->label,
            'iterations' => $this->iterations,
            'runs' => $this->runs,
            'median_cpu_ms' => round($this->medianCpuMs, 3),
            'min_cpu_ms' => round($this->minCpuMs, 3),
            'max_cpu_ms' => round($this->maxCpuMs, 3),
            'median_wall_ms' => round($this->medianWallMs, 3),
            'us_per_op' => round($this->microsecondsPerOp(), 3),
            'spread_percent' => round($this->spreadPercent, 1),
            'memory_delta_kb' => round($this->memoryDeltaKb, 1),
            'output_bytes' => $this->outputBytes,
            'output_hash' => $this->outputHash,
            'parity_checked' => $this->parityChecked,
            'parity_passed' => $this->parityPassed,
            'load_at_start' => $this->loadAtStart === null ? null : round($this->loadAtStart, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: self::str($data['id'] ?? ''),
            suite: self::str($data['suite'] ?? 'custom'),
            label: self::str($data['label'] ?? ''),
            iterations: self::int($data['iterations'] ?? 1),
            runs: self::int($data['runs'] ?? 1),
            medianCpuMs: self::flt($data['median_cpu_ms'] ?? 0.0),
            minCpuMs: self::flt($data['min_cpu_ms'] ?? 0.0),
            maxCpuMs: self::flt($data['max_cpu_ms'] ?? 0.0),
            medianWallMs: self::flt($data['median_wall_ms'] ?? 0.0),
            spreadPercent: self::flt($data['spread_percent'] ?? 0.0),
            memoryDeltaKb: self::flt($data['memory_delta_kb'] ?? 0.0),
            outputBytes: self::int($data['output_bytes'] ?? 0),
            outputHash: self::str($data['output_hash'] ?? ''),
            parityChecked: (bool) ($data['parity_checked'] ?? false),
            parityPassed: (bool) ($data['parity_passed'] ?? true),
            loadAtStart: is_numeric($data['load_at_start'] ?? null) ? (float) $data['load_at_start'] : null,
        );
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : (is_numeric($value) ? (string) $value : '');
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function flt(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
}

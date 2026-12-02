<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark;

/**
 * Strategy contract for one repeatable performance benchmark scenario.
 *
 * Pattern: **Strategy** — adding a new benchmark (or a host-specific workload)
 * is a single class implementing this interface, with zero edits to the runner,
 * baseline comparator, or output reporters.
 */
interface BenchmarkCase
{
    /** Stable machine identifier, e.g. `blade.leaf-static-slot`. */
    public function id(): string;

    /** Logical suite group, e.g. `blade`, `html`, `query`, `audit`. */
    public function suite(): string;

    /** Short human-readable description shown in reports. */
    public function label(): string;

    /** Number of inner operations executed per measured sample at scale 1.0. */
    public function defaultIterations(): int;

    /** Prepare fixtures outside the timed window. */
    public function prepare(int $iterations): void;

    /** Execute `$iterations` inner operations and return canonical output for byte/hash checks. */
    public function runOnce(int $iterations): string;

    /**
     * Optional reference output (e.g. stock Laravel Blade render) verified byte-for-byte
     * via SHA-256 against `runOnce()`. Return `null` when no external reference applies.
     */
    public function referenceOutput(int $iterations): ?string;

    /** Release temporary files and state; always invoked in `finally`. */
    public function cleanup(): void;

    /** Execute the full warmup + measured sampling lifecycle and return immutable statistics. */
    public function execute(int $runs = 7, int $warmup = 1, float $scale = 1.0): BenchmarkResult;
}

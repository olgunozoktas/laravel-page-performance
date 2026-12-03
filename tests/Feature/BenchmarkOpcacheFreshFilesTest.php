<?php

declare(strict_types=1);

use Olgun\PagePerformance\Benchmark\BenchmarkCase;
use Olgun\PagePerformance\Benchmark\BenchmarkResult;
use Olgun\PagePerformance\Benchmark\BenchmarkRunner;

/**
 * A case that records the `opcache.file_update_protection` value that it sees while it runs.
 */
final class FileProtectionProbeCase implements BenchmarkCase
{
    public ?string $seen = null;

    public function __construct(private readonly bool $fails = false) {}

    public function id(): string
    {
        return 'probe.file-protection';
    }

    public function suite(): string
    {
        return 'probe';
    }

    public function label(): string
    {
        return 'File update protection probe';
    }

    public function defaultIterations(): int
    {
        return 1;
    }

    public function prepare(int $iterations): void {}

    public function runOnce(int $iterations): string
    {
        return '';
    }

    public function referenceOutput(int $iterations): ?string
    {
        return null;
    }

    public function cleanup(): void {}

    public function execute(int $runs = 7, int $warmup = 1, float $scale = 1.0): BenchmarkResult
    {
        $this->seen = (string) ini_get(BenchmarkRunner::FILE_UPDATE_PROTECTION);

        if ($this->fails) {
            throw new RuntimeException('probe failed');
        }

        return new BenchmarkResult(
            id: $this->id(), suite: $this->suite(), label: $this->label(), iterations: 1, runs: 1,
            medianCpuMs: 0.0, minCpuMs: 0.0, maxCpuMs: 0.0, medianWallMs: 0.0, spreadPercent: 0.0,
            memoryDeltaKb: 0.0, outputBytes: 0, outputHash: '', parityChecked: false, parityPassed: true,
        );
    }
}

beforeEach(function (): void {
    if (ini_get(BenchmarkRunner::FILE_UPDATE_PROTECTION) === false) {
        $this->markTestSkipped('OPcache is not loaded, so opcache.file_update_protection does not exist.');
    }

    $this->original = ini_get(BenchmarkRunner::FILE_UPDATE_PROTECTION);
});

afterEach(function (): void {
    if (isset($this->original) && $this->original !== false) {
        ini_set(BenchmarkRunner::FILE_UPDATE_PROTECTION, $this->original);
    }
});

it('runs each case with opcache.file_update_protection 0, records it, and puts the old value back', function (): void {
    ini_set(BenchmarkRunner::FILE_UPDATE_PROTECTION, '2');
    $probe = new FileProtectionProbeCase;

    $baseline = (new BenchmarkRunner)->run([$probe], runs: 1);

    expect($probe->seen)->toBe('0')
        ->and($baseline->meta['opcache_file_update_protection'])->toBe(0)
        ->and(ini_get(BenchmarkRunner::FILE_UPDATE_PROTECTION))->toBe('2');
});

it('puts the old value back when a case throws', function (): void {
    ini_set(BenchmarkRunner::FILE_UPDATE_PROTECTION, '5');
    $probe = new FileProtectionProbeCase(fails: true);

    expect(fn () => (new BenchmarkRunner)->run([$probe], runs: 1))->toThrow(RuntimeException::class, 'probe failed');

    expect($probe->seen)->toBe('0')
        ->and(ini_get(BenchmarkRunner::FILE_UPDATE_PROTECTION))->toBe('5');
});

it('keeps a value of 0 that the caller set', function (): void {
    ini_set(BenchmarkRunner::FILE_UPDATE_PROTECTION, '0');
    $probe = new FileProtectionProbeCase;

    (new BenchmarkRunner)->run([$probe], runs: 1);

    expect($probe->seen)->toBe('0')
        ->and(ini_get(BenchmarkRunner::FILE_UPDATE_PROTECTION))->toBe('0');
});

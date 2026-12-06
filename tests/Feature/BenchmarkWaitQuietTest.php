<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Olgun\PagePerformance\Benchmark\BenchmarkCase;
use Olgun\PagePerformance\Benchmark\BenchmarkResult;
use Olgun\PagePerformance\Benchmark\BenchmarkRunner;
use Olgun\PagePerformance\Benchmark\QuietMachineWait;

/**
 * A case that does no work, so a runner test measures only the wait and the load bookkeeping.
 */
final class QuietWaitProbeCase implements BenchmarkCase
{
    public function __construct(private readonly string $id = 'probe.quiet-wait') {}

    public function id(): string
    {
        return $this->id;
    }

    public function suite(): string
    {
        return 'probe';
    }

    public function label(): string
    {
        return 'Quiet wait probe';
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
        return new BenchmarkResult(
            id: $this->id, suite: 'probe', label: 'Quiet wait probe', iterations: 1, runs: 1,
            medianCpuMs: 0.0, minCpuMs: 0.0, maxCpuMs: 0.0, medianWallMs: 0.0, spreadPercent: 0.0,
            memoryDeltaKb: 0.0, outputBytes: 0, outputHash: '', parityChecked: false, parityPassed: true,
        );
    }
}

/**
 * A wait on a fake machine: each read takes the next load of the list (the last one repeats),
 * and a sleep moves the fake clock forward, so no test sleeps for real.
 *
 * @param  list<?float>  $loads
 * @return array{wait: QuietMachineWait, sleeps: ArrayObject<int, int>}
 */
function fakeQuietWait(array $loads, ?float $limit = 4.0, int $timeout = 60, ?int $cores = null): array
{
    $now = 0.0;
    $sleeps = new ArrayObject;

    $wait = new QuietMachineWait(
        limit: $limit,
        timeoutSeconds: $timeout,
        pollSeconds: 5,
        readLoad: static function () use (&$loads): ?float {
            return count($loads) > 1 ? array_shift($loads) : $loads[0];
        },
        sleep: static function (int $seconds) use (&$now, $sleeps): void {
            $sleeps[] = $seconds;
            $now += $seconds;
        },
        clock: static function () use (&$now): float {
            return $now;
        },
        cores: $cores,
    );

    return ['wait' => $wait, 'sleeps' => $sleeps];
}

it('waits while the load is over the limit and stops when it falls', function (): void {
    ['wait' => $wait, 'sleeps' => $sleeps] = fakeQuietWait([9.0, 7.5, 3.9]);
    $lines = [];

    $outcome = $wait->untilQuiet(function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    expect($outcome)->toBe(['load' => 3.9, 'waited_seconds' => 10.0, 'timed_out' => false])
        ->and($sleeps->getArrayCopy())->toBe([5, 5])
        ->and($lines)->toHaveCount(1)
        ->and($lines[0])->toContain('at most 4.0 (now 9.0)');
});

it('does not wait when the load is at the limit', function (): void {
    ['wait' => $wait, 'sleeps' => $sleeps] = fakeQuietWait([4.0]);

    expect($wait->untilQuiet())->toBe(['load' => 4.0, 'waited_seconds' => 0.0, 'timed_out' => false])
        ->and($sleeps->getArrayCopy())->toBe([]);
});

it('stops at the timeout on a machine that stays busy, and says that it timed out', function (): void {
    ['wait' => $wait, 'sleeps' => $sleeps] = fakeQuietWait([20.0], timeout: 12);

    expect($wait->untilQuiet())->toBe(['load' => 20.0, 'waited_seconds' => 12.0, 'timed_out' => true])
        ->and($sleeps->getArrayCopy())->toBe([5, 5, 2]);
});

it('does not wait when the load is unknown', function (): void {
    ['wait' => $wait, 'sleeps' => $sleeps] = fakeQuietWait([null]);

    expect($wait->untilQuiet())->toBe(['load' => null, 'waited_seconds' => 0.0, 'timed_out' => false])
        ->and($sleeps->getArrayCopy())->toBe([]);
});

it('uses the core count as the limit when no limit is given', function (): void {
    ['wait' => $wait] = fakeQuietWait([13.0], limit: null, cores: 14);

    expect($wait->limit())->toBe(14.0)
        ->and($wait->untilQuiet()['waited_seconds'])->toBe(0.0);
});

it('waits before each case, records the wait in the meta and the load in each result', function (): void {
    ['wait' => $wait] = fakeQuietWait([9.0, 3.0, 20.0], timeout: 5);

    $baseline = (new BenchmarkRunner(readLoad: static fn (): ?float => 2.5))->run(
        [new QuietWaitProbeCase('probe.first'), new QuietWaitProbeCase('probe.second')],
        runs: 1,
        wait: $wait,
    );

    expect($baseline->meta['quiet_wait'])->toBe([
        'limit' => 4.0,
        'timeout_seconds' => 5,
        'waited_seconds' => 10.0,
        'timed_out' => ['probe.second'],
    ])
        ->and($baseline->results['probe.first']->loadAtStart)->toBe(2.5)
        ->and($baseline->results['probe.second']->toArray()['load_at_start'])->toBe(2.5);
});

it('records the load of each case without a wait, and the meta has no wait', function (): void {
    $baseline = (new BenchmarkRunner(readLoad: static fn (): ?float => 17.25))->run([new QuietWaitProbeCase], runs: 1);

    expect($baseline->meta['quiet_wait'])->toBeNull()
        ->and($baseline->results['probe.quiet-wait']->loadAtStart)->toBe(17.25);
});

it('keeps load_at_start through a saved JSON baseline', function (): void {
    $result = (new QuietWaitProbeCase)->execute(1)->withLoadAtStart(6.789);

    expect($result->toArray()['load_at_start'])->toBe(6.79)
        ->and(BenchmarkResult::fromArray($result->toArray())->loadAtStart)->toBe(6.79)
        ->and(BenchmarkResult::fromArray(['id' => 'old.case'])->loadAtStart)->toBeNull();
});

it('passes --wait-quiet, --quiet-load and --wait-timeout of perf:benchmark to the runner', function (): void {
    $code = Artisan::call('perf:benchmark', [
        '--only' => 'blade.leaf-static-slot',
        '--runs' => 1,
        '--scale' => 0.01,
        '--format' => 'json',
        '--wait-quiet' => true,
        '--quiet-load' => 100000,
        '--wait-timeout' => 7,
    ]);

    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($code)->toBe(0)
        ->and($payload['meta']['quiet_wait'])->toEqual([
            'limit' => 100000.0,
            'timeout_seconds' => 7,
            'waited_seconds' => 0.0,
            'timed_out' => [],
        ])
        ->and($payload['results']['blade.leaf-static-slot'])->toHaveKey('load_at_start');
});

it('does not wait and writes no quiet_wait without --wait-quiet', function (): void {
    Artisan::call('perf:benchmark', [
        '--only' => 'blade.leaf-static-slot',
        '--runs' => 1,
        '--scale' => 0.01,
        '--format' => 'json',
        '--quiet-load' => 0,
    ]);

    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($payload['meta']['quiet_wait'])->toBeNull();
});

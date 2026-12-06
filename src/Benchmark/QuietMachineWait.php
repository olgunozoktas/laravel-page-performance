<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark;

use Closure;
use Olgun\PagePerformance\LoadState;

/**
 * Waits before a benchmark case until the machine is quiet: the 1-minute load
 * is at most a limit (by default the core count, the same line as the BUSY
 * warning of {@see LoadState}), for at most a timeout.
 *
 * WHY THIS EXISTS. A release benchmark of 41 runs (2026-12-06, load 8.6 to
 * 22.2 on 14 cores) got the BUSY warning on 31 runs, and two runs of the same
 * code differed by 27% to 63%. A warning after the fact does not help; a short
 * wait before each case keeps most busy periods out of the samples.
 *
 * The load reader, the sleep and the clock are injected, so a test drives a
 * load that falls over time without a real wait. After the timeout the case
 * runs anyway, and the outcome says that it timed out.
 */
final readonly class QuietMachineWait
{
    public const DEFAULT_TIMEOUT_SECONDS = 120;

    public const POLL_SECONDS = 5;

    /** @var Closure(): ?float */
    private Closure $readLoad;

    /** @var Closure(int): void */
    private Closure $sleep;

    /** @var Closure(): float */
    private Closure $clock;

    private ?float $resolvedLimit;

    /**
     * @param  float|null  $limit  The highest quiet 1-minute load; null means the core count (read once, here).
     * @param  (Closure(): ?float)|null  $readLoad
     * @param  (Closure(int): void)|null  $sleep
     * @param  (Closure(): float)|null  $clock
     */
    public function __construct(
        ?float $limit = null,
        private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private int $pollSeconds = self::POLL_SECONDS,
        ?Closure $readLoad = null,
        ?Closure $sleep = null,
        ?Closure $clock = null,
        ?int $cores = null,
    ) {
        if ($limit === null) {
            $cores ??= (new LoadState)->cores();
            $limit = $cores !== null ? (float) $cores : null;
        }

        $this->resolvedLimit = $limit;
        $this->readLoad = $readLoad ?? static fn (): ?float => (new LoadState)->load();
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** The limit in use: the given one, else the core count; null when neither is known (then nothing waits). */
    public function limit(): ?float
    {
        return $this->resolvedLimit;
    }

    public function timeoutSeconds(): int
    {
        return max(0, $this->timeoutSeconds);
    }

    /**
     * Wait until the load is at most the limit, or until the timeout.
     *
     * An unknown load or an unknown limit does not wait: the runner cannot
     * judge what it cannot measure.
     *
     * @param  (Closure(string): void)|null  $notify  Gets one line when a wait starts.
     * @return array{load: ?float, waited_seconds: float, timed_out: bool}
     */
    public function untilQuiet(?Closure $notify = null): array
    {
        $limit = $this->limit();
        $start = ($this->clock)();
        $timeout = $this->timeoutSeconds();
        $notified = false;

        while (true) {
            $load = ($this->readLoad)();
            $elapsed = ($this->clock)() - $start;

            if ($load === null || $limit === null || $load <= $limit) {
                return ['load' => $load, 'waited_seconds' => round($elapsed, 1), 'timed_out' => false];
            }

            if ($elapsed >= $timeout) {
                return ['load' => $load, 'waited_seconds' => round($elapsed, 1), 'timed_out' => true];
            }

            if (! $notified && $notify !== null) {
                $notify(sprintf(
                    'Waiting for a 1-minute load of at most %.1f (now %.1f), for at most %d s.',
                    $limit,
                    $load,
                    $timeout,
                ));
                $notified = true;
            }

            ($this->sleep)(max(1, min(max(1, $this->pollSeconds), (int) ceil($timeout - $elapsed))));
        }
    }
}

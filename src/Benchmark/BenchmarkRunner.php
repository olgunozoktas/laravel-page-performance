<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark;

use Closure;
use Olgun\PagePerformance\LoadState;
use Olgun\PagePerformance\OpcacheState;

/**
 * Single entry point that executes a set of {@see BenchmarkCase} strategies and
 * captures environment metadata into an immutable {@see BenchmarkBaseline}.
 *
 * Pattern: **Facade** — shields CLI commands and host scripts from sampling
 * setup, environment capture, and per-case orchestration.
 *
 * During a run it sets `opcache.file_update_protection` to `0` and then puts
 * the old value back. With the PHP default (2 seconds), OPcache does not cache
 * a compiled view that is younger than 2 seconds, so a case that compiles its
 * views at run time includes them uncached, and two runs with different values
 * give a false difference (up to 9% on `blade.button-multikey-merge`).
 *
 * Each result records the 1-minute load just before its case (`load_at_start`).
 * With a {@see QuietMachineWait}, the runner first waits for a quiet machine
 * before each case, and the meta records the wait (`quiet_wait`).
 */
final readonly class BenchmarkRunner
{
    public const FILE_UPDATE_PROTECTION = 'opcache.file_update_protection';

    /** @var Closure(): ?float */
    private Closure $readLoad;

    /** @param  (Closure(): ?float)|null  $readLoad  The 1-minute load now; a test gives a fixed one. */
    public function __construct(?Closure $readLoad = null)
    {
        $this->readLoad = $readLoad ?? static fn (): ?float => (new LoadState)->load();
    }

    /**
     * @param  list<BenchmarkCase>  $cases
     * @param  (callable(BenchmarkResult): void)|null  $onCaseComplete
     * @param  (Closure(string): void)|null  $onWait  Gets one line when a wait for a quiet machine starts.
     */
    public function run(
        array $cases,
        int $runs = 7,
        int $warmup = 1,
        float $scale = 1.0,
        ?callable $onCaseComplete = null,
        ?QuietMachineWait $wait = null,
        ?Closure $onWait = null,
    ): BenchmarkBaseline {
        $previous = ini_get(self::FILE_UPDATE_PROTECTION);

        if ($previous !== false && $previous !== '0') {
            ini_set(self::FILE_UPDATE_PROTECTION, '0');
        }

        try {
            $results = [];
            $waitedSeconds = 0.0;
            $timedOut = [];

            foreach ($cases as $case) {
                if ($wait instanceof QuietMachineWait) {
                    $outcome = $wait->untilQuiet($onWait);
                    $waitedSeconds += $outcome['waited_seconds'];

                    if ($outcome['timed_out']) {
                        $timedOut[] = $case->id();
                    }
                }

                $load = ($this->readLoad)();
                $result = $case->execute($runs, $warmup, $scale)->withLoadAtStart($load);
                $results[$result->id] = $result;

                if ($onCaseComplete !== null) {
                    $onCaseComplete($result);
                }
            }

            $quietWait = $wait instanceof QuietMachineWait ? [
                'limit' => $wait->limit(),
                'timeout_seconds' => $wait->timeoutSeconds(),
                'waited_seconds' => round($waitedSeconds, 1),
                'timed_out' => $timedOut,
            ] : null;

            return new BenchmarkBaseline(
                meta: self::captureMeta($runs, $warmup, $scale, $quietWait),
                results: $results,
            );
        } finally {
            if ($previous !== false && $previous !== '0') {
                ini_set(self::FILE_UPDATE_PROTECTION, $previous);
            }
        }
    }

    /**
     * @param  array{limit: ?float, timeout_seconds: int, waited_seconds: float, timed_out: list<string>}|null  $quietWait
     * @return array<string, mixed>
     */
    public static function captureMeta(int $runs, int $warmup, float $scale, ?array $quietWait = null): array
    {
        $opcacheEnabled = (new OpcacheState)->enabled();
        $load = (new LoadState)->measured();

        return [
            'timestamp' => gmdate('c'),
            'php_version' => PHP_VERSION,
            'os' => PHP_OS_FAMILY,
            'opcache_cli' => $opcacheEnabled,
            'opcache_file_update_protection' => self::fileUpdateProtection(),
            'load_warning' => $load->warning(),
            'quiet_wait' => $quietWait,
            'runs' => max(1, $runs),
            'warmup' => max(1, $warmup),
            'scale' => round(max(0.01, $scale), 3),
            'git_commit' => self::gitValue('rev-parse --short HEAD'),
            'git_branch' => self::gitValue('rev-parse --abbrev-ref HEAD'),
        ];
    }

    /** The seconds of `opcache.file_update_protection` now, or null when OPcache is not loaded. */
    private static function fileUpdateProtection(): ?int
    {
        $value = ini_get(self::FILE_UPDATE_PROTECTION);

        return $value === false ? null : (int) $value;
    }

    private static function gitValue(string $args): ?string
    {
        $base = function_exists('base_path') ? base_path() : (getcwd() ?: '.');
        $output = [];
        $code = 0;
        exec(sprintf('git -C %s %s 2>/dev/null', escapeshellarg($base), $args), $output, $code);

        if ($code !== 0 || $output === []) {
            return null;
        }

        $value = trim($output[0]);

        return $value !== '' ? $value : null;
    }
}

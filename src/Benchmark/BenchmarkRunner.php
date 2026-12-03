<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark;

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
 */
final readonly class BenchmarkRunner
{
    public const FILE_UPDATE_PROTECTION = 'opcache.file_update_protection';

    /**
     * @param  list<BenchmarkCase>  $cases
     * @param  (callable(BenchmarkResult): void)|null  $onCaseComplete
     */
    public function run(
        array $cases,
        int $runs = 7,
        int $warmup = 1,
        float $scale = 1.0,
        ?callable $onCaseComplete = null,
    ): BenchmarkBaseline {
        $previous = ini_get(self::FILE_UPDATE_PROTECTION);

        if ($previous !== false && $previous !== '0') {
            ini_set(self::FILE_UPDATE_PROTECTION, '0');
        }

        try {
            $results = [];

            foreach ($cases as $case) {
                $result = $case->execute($runs, $warmup, $scale);
                $results[$result->id] = $result;

                if ($onCaseComplete !== null) {
                    $onCaseComplete($result);
                }
            }

            return new BenchmarkBaseline(
                meta: self::captureMeta($runs, $warmup, $scale),
                results: $results,
            );
        } finally {
            if ($previous !== false && $previous !== '0') {
                ini_set(self::FILE_UPDATE_PROTECTION, $previous);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function captureMeta(int $runs, int $warmup, float $scale): array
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

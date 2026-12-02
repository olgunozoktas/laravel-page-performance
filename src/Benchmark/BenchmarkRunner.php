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
 */
final readonly class BenchmarkRunner
{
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
            'load_warning' => $load->warning(),
            'runs' => max(1, $runs),
            'warmup' => max(1, $warmup),
            'scale' => round(max(0.01, $scale), 3),
            'git_commit' => self::gitValue('rev-parse --short HEAD'),
            'git_branch' => self::gitValue('rev-parse --abbrev-ref HEAD'),
        ];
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

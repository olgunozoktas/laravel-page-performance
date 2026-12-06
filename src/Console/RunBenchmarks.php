<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Olgun\PagePerformance\Benchmark\BenchmarkBaseline;
use Olgun\PagePerformance\Benchmark\BenchmarkRegistry;
use Olgun\PagePerformance\Benchmark\BenchmarkRunner;
use Olgun\PagePerformance\Benchmark\QuietMachineWait;
use Olgun\PagePerformance\Benchmark\Reporters\BenchmarkReporter;
use Olgun\PagePerformance\Benchmark\Reporters\JsonBenchmarkReporter;
use Olgun\PagePerformance\Benchmark\Reporters\MarkdownBenchmarkReporter;
use Olgun\PagePerformance\Benchmark\Reporters\TableBenchmarkReporter;
use Olgun\PagePerformance\OpcacheState;

/**
 * Repeatable, extensible benchmark suite covering Blade compilation, HTML
 * compaction/auditing, SQL bottleneck analysis, tracing, and static auditing.
 *
 * Supports Memento baseline snapshots (`--save=` / `--compare=`) and pluggable
 * Strategy reporters (`table`, `json`, `markdown`). Refuses to run in production.
 */
final class RunBenchmarks extends Command
{
    protected $signature = 'perf:benchmark
        {--suite=all : Comma-separated suites to run (all, blade, html, query, audit, or custom)}
        {--only= : Substring filter on benchmark ID or label}
        {--runs=7 : Measured samples per benchmark case (median reported)}
        {--warmup=1 : Discarded warmup runs per benchmark case}
        {--scale=1 : Iteration scale multiplier (e.g. 0.1 for quick smoke runs)}
        {--format=table : Output format strategy (table, json, markdown)}
        {--save= : Save immutable JSON baseline snapshot to this path}
        {--compare= : Compare results against a saved JSON baseline snapshot}
        {--fail-on-regression= : Fail with exit code 1 if any benchmark regresses above this % (e.g. 15)}
        {--wait-quiet : Before each case, wait until the 1-minute load is at most --quiet-load}
        {--quiet-load= : The highest quiet 1-minute load for --wait-quiet (default: the core count)}
        {--wait-timeout=120 : The most seconds that --wait-quiet waits before one case; then the case runs}
        {--list : List matching benchmark cases without executing them}';

    protected $description = 'Run repeatable CPU, parity, and baseline-diff benchmarks across Blade, HTML, SQL, and Audit subsystems';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->components->error('perf:benchmark compiles temporary views and flushes optimizer caches. It will not run in production.');

            return self::FAILURE;
        }

        try {
            $registry = BenchmarkRegistry::defaults();
        } catch (InvalidArgumentException $invalid) {
            $this->components->error($invalid->getMessage());

            return self::INVALID;
        }

        $suite = is_string($this->option('suite')) ? $this->option('suite') : 'all';
        $only = is_string($this->option('only')) ? $this->option('only') : '';
        $cases = $registry->filter($suite, $only);

        if ($cases === []) {
            $this->components->error(sprintf('No benchmark cases matched (available suites: %s).', implode(', ', $registry->suites())));

            return self::INVALID;
        }

        if ($this->option('list') === true) {
            $rows = array_map(
                static fn ($c): array => [$c->id(), $c->suite(), number_format($c->defaultIterations()), $c->label()],
                $cases,
            );
            $this->table(['id', 'suite', 'default ops', 'label'], $rows);

            return self::SUCCESS;
        }

        $format = strtolower(is_string($this->option('format')) ? $this->option('format') : 'table');
        $reporter = $this->resolveReporter($format);

        if (! $reporter instanceof BenchmarkReporter) {
            $this->components->error(sprintf('Unsupported --format="%s". Use table, json, or markdown.', $format));

            return self::INVALID;
        }

        $baseline = null;
        $comparePath = $this->option('compare');

        if (is_string($comparePath) && $comparePath !== '') {
            $baseline = BenchmarkBaseline::load($comparePath);

            if (! $baseline instanceof BenchmarkBaseline) {
                $this->components->error(sprintf('Benchmark baseline file not found or invalid JSON: %s', $comparePath));

                return self::INVALID;
            }
        }

        $runs = max(1, (int) $this->option('runs'));
        $warmup = max(1, (int) $this->option('warmup'));
        $scale = is_numeric($this->option('scale')) ? max(0.01, (float) $this->option('scale')) : 1.0;

        $wait = $this->option('wait-quiet') === true ? new QuietMachineWait(
            limit: is_numeric($this->option('quiet-load')) ? max(0.0, (float) $this->option('quiet-load')) : null,
            timeoutSeconds: is_numeric($this->option('wait-timeout')) ? max(0, (int) $this->option('wait-timeout')) : QuietMachineWait::DEFAULT_TIMEOUT_SECONDS,
        ) : null;

        if ($wait instanceof QuietMachineWait && $wait->limit() === null) {
            $this->components->warn('--wait-quiet: the core count is unknown and --quiet-load is not set, so nothing waits.');
        }

        $runner = new BenchmarkRunner;
        $snapshot = $runner->run(
            $cases,
            $runs,
            $warmup,
            $scale,
            wait: $wait,
            onWait: $wait instanceof QuietMachineWait && $reporter instanceof TableBenchmarkReporter
                ? fn (string $line) => $this->line('  '.$line)
                : null,
        );

        $savePath = $this->option('save');

        if (is_string($savePath) && $savePath !== '') {
            $snapshot->save($savePath);
        }

        $thresholdOpt = $this->option('fail-on-regression');
        $threshold = is_numeric($thresholdOpt) ? max(0.0, (float) $thresholdOpt) : 15.0;
        $comparison = $baseline instanceof BenchmarkBaseline
            ? $snapshot->compareAgainst($baseline, $threshold)
            : null;

        if ($reporter instanceof TableBenchmarkReporter) {
            $this->renderTable($snapshot, $comparison, $reporter, is_string($savePath) ? $savePath : '');
        } else {
            $this->line($reporter->render($snapshot, $comparison));
        }

        if ($snapshot->hasParityFailures()) {
            return self::FAILURE;
        }

        if ($comparison !== null && is_numeric($thresholdOpt) && ! $comparison['passed']) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<mixed>  $wait
     */
    private function renderQuietWait(array $wait): void
    {
        $timedOut = is_array($wait['timed_out'] ?? null) ? array_values(array_filter($wait['timed_out'], 'is_string')) : [];

        $this->components->twoColumnDetail(
            '<options=bold>Quiet wait</>',
            sprintf(
                'load at most %s · waited %s s in total%s',
                is_numeric($wait['limit'] ?? null) ? number_format((float) $wait['limit'], 1) : 'unknown',
                is_numeric($wait['waited_seconds'] ?? null) ? number_format((float) $wait['waited_seconds'], 1) : '0.0',
                $timedOut === [] ? '' : sprintf(' · %d case(s) timed out', count($timedOut)),
            ),
        );

        if ($timedOut !== []) {
            $this->line(sprintf(
                '  <bg=yellow;fg=black> WARN </> These cases ran after the %s s timeout on a busy machine: %s',
                is_numeric($wait['timeout_seconds'] ?? null) ? (string) (int) $wait['timeout_seconds'] : '?',
                implode(', ', $timedOut),
            ));
        }
    }

    private function resolveReporter(string $format): ?BenchmarkReporter
    {
        return match ($format) {
            'table' => new TableBenchmarkReporter,
            'json' => new JsonBenchmarkReporter,
            'markdown', 'md' => new MarkdownBenchmarkReporter,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>|null  $comparison
     */
    private function renderTable(
        BenchmarkBaseline $snapshot,
        ?array $comparison,
        TableBenchmarkReporter $reporter,
        string $savedTo,
    ): void {
        $meta = $snapshot->meta;
        $opcacheOn = ($meta['opcache_cli'] ?? false) === true;

        $this->components->twoColumnDetail(
            '<options=bold>Environment</>',
            sprintf(
                'PHP %s · opcache %s · %d warmup + %d runs · scale %sx',
                PHP_VERSION,
                $opcacheOn ? 'on' : 'off',
                is_numeric($meta['warmup'] ?? null) ? (int) $meta['warmup'] : 1,
                is_numeric($meta['runs'] ?? null) ? (int) $meta['runs'] : 1,
                is_numeric($meta['scale'] ?? null) ? (string) $meta['scale'] : '1',
            ),
        );

        if (! $opcacheOn) {
            $warning = (new OpcacheState)->warning();

            if ($warning !== null) {
                $this->line(sprintf('  <bg=yellow;fg=black> WARN </> %s', $warning));
            }
        }

        if (is_string($meta['load_warning'] ?? null) && $meta['load_warning'] !== '') {
            $this->line(sprintf('  <bg=yellow;fg=black> WARN </> %s', $meta['load_warning']));
        }

        if (is_array($meta['quiet_wait'] ?? null)) {
            $this->renderQuietWait($meta['quiet_wait']);
        }

        ['headers' => $headers, 'rows' => $rows] = $reporter->tableData($snapshot, $comparison);
        $this->newLine();
        $this->table($headers, $rows);

        if ($savedTo !== '') {
            $this->components->info(sprintf('Saved benchmark baseline snapshot to %s', $savedTo));
        }

        if ($snapshot->hasParityFailures()) {
            $this->components->error('One or more benchmarks FAILED byte-for-byte parity verification.');
        }

        if ($comparison !== null) {
            /** @var list<string> $regressions */
            $regressions = is_array($comparison['regressions'] ?? null) ? $comparison['regressions'] : [];
            /** @var list<string> $mismatches */
            $mismatches = is_array($comparison['parity_mismatches'] ?? null) ? $comparison['parity_mismatches'] : [];

            if ($mismatches !== []) {
                $this->components->error('Baseline parity mismatch on: '.implode(', ', $mismatches));
            } elseif ($regressions !== []) {
                $this->components->warn('Regressions over threshold: '.implode(', ', $regressions));
            } else {
                $this->components->info('Baseline comparison PASSED (0 regressions, 100% parity).');
            }
        }
    }
}

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Olgun\PagePerformance\Audit\Html\HtmlAuditContext;
use Olgun\PagePerformance\Audit\Html\HtmlCheck;
use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Audit\HtmlFinding;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Benchmark\BenchmarkBaseline;
use Olgun\PagePerformance\Benchmark\BenchmarkRegistry;
use Olgun\PagePerformance\Benchmark\BenchmarkResult;
use Olgun\PagePerformance\Benchmark\Reporters\JsonBenchmarkReporter;
use Olgun\PagePerformance\Benchmark\Reporters\MarkdownBenchmarkReporter;
use Olgun\PagePerformance\Benchmark\Reporters\TableBenchmarkReporter;
use Olgun\PagePerformance\LoadState;
use Olgun\PagePerformance\MeasurableRoute;
use Olgun\PagePerformance\OpcacheState;
use Olgun\PagePerformance\PageReport;
use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\QueryDigest;
use Olgun\PagePerformance\Report\FindingCollector;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;
use Olgun\PagePerformance\SnapshotReader;
use Olgun\PagePerformance\Support\EditorLink;

final class DummyCustomBenchmarkCase extends AbstractBenchmarkCase
{
    public static int $cleanups = 0;

    public function __construct(
        private readonly string $caseId = 'custom.echo',
        private readonly ?string $expectedRef = null,
        private readonly bool $shouldThrow = false,
    ) {}

    public function id(): string
    {
        return $this->caseId;
    }

    public function suite(): string
    {
        return 'custom';
    }

    public function label(): string
    {
        return 'Custom benchmark fixture';
    }

    public function defaultIterations(): int
    {
        return 100;
    }

    public function referenceOutput(int $iterations): ?string
    {
        return $this->expectedRef;
    }

    public function runOnce(int $iterations): string
    {
        if ($this->shouldThrow) {
            throw new RuntimeException('boom');
        }

        return str_repeat('x', $iterations);
    }

    public function cleanup(): void
    {
        self::$cleanups++;
    }
}

it('executes AbstractBenchmarkCase template lifecycle with parity verification and guaranteed cleanup', function (): void {
    DummyCustomBenchmarkCase::$cleanups = 0;

    $passing = new DummyCustomBenchmarkCase('custom.ok', str_repeat('x', 50));
    $result = $passing->execute(runs: 3, warmup: 1, scale: 0.5);

    expect($result->id)->toBe('custom.ok')
        ->and($result->iterations)->toBe(50)
        ->and($result->runs)->toBe(3)
        ->and($result->parityChecked)->toBeTrue()
        ->and($result->parityPassed)->toBeTrue()
        ->and($result->outputBytes)->toBe(50)
        ->and(strlen($result->outputHash))->toBe(12)
        ->and(DummyCustomBenchmarkCase::$cleanups)->toBe(1);

    $mismatch = new DummyCustomBenchmarkCase('custom.bad', 'different-output');
    $badResult = $mismatch->execute(runs: 2, warmup: 1, scale: 0.5);

    expect($badResult->parityChecked)->toBeTrue()
        ->and($badResult->parityPassed)->toBeFalse()
        ->and(DummyCustomBenchmarkCase::$cleanups)->toBe(2);

    $throwing = new DummyCustomBenchmarkCase('custom.throw', null, true);

    expect(fn (): BenchmarkResult => $throwing->execute(runs: 1, warmup: 1, scale: 0.1))
        ->toThrow(RuntimeException::class, 'boom');
    expect(DummyCustomBenchmarkCase::$cleanups)->toBe(3);
});

it('saves, loads, and diffs Memento benchmark baselines and detects regressions and parity mismatches', function (): void {
    $path = sys_get_temp_dir().'/perf-bench-baseline-'.uniqid().'.json';

    try {
        $base = new BenchmarkBaseline(
            meta: ['php_version' => PHP_VERSION, 'opcache_cli' => true, 'runs' => 7],
            results: [
                'case.fast' => new BenchmarkResult('case.fast', 'blade', 'Fast', 1000, 7, 10.0, 9.5, 10.5, 10.0, 10.0, 0.0, 500, 'aaaaaaaaaaaa', true, true),
                'case.slow' => new BenchmarkResult('case.slow', 'html', 'Slow', 1000, 7, 10.0, 9.5, 10.5, 10.0, 10.0, 0.0, 500, 'bbbbbbbbbbbb', true, true),
                'case.jitter' => new BenchmarkResult('case.jitter', 'query', 'Jitter', 1000, 7, 0.10, 0.09, 0.11, 0.10, 20.0, 0.0, 500, 'cccccccccccc', false, true),
                'case.diff' => new BenchmarkResult('case.diff', 'blade', 'Diff', 1000, 7, 5.0, 4.8, 5.2, 5.0, 8.0, 0.0, 500, 'dddddddddddd', true, true),
            ],
        );
        $base->save($path);

        $loaded = BenchmarkBaseline::load($path);
        expect($loaded)->not->toBeNull()
            ->and(array_keys($loaded->results))->toBe(['case.fast', 'case.slow', 'case.jitter', 'case.diff']);

        $candidate = new BenchmarkBaseline(
            meta: ['php_version' => PHP_VERSION, 'opcache_cli' => true, 'runs' => 7],
            results: [
                'case.fast' => new BenchmarkResult('case.fast', 'blade', 'Fast', 1000, 7, 5.0, 4.8, 5.2, 5.0, 8.0, 0.0, 500, 'aaaaaaaaaaaa', true, true),
                'case.slow' => new BenchmarkResult('case.slow', 'html', 'Slow', 1000, 7, 13.0, 12.5, 13.5, 13.0, 7.7, 0.0, 500, 'bbbbbbbbbbbb', true, true),
                // +40% relative on 0.10 ms is only +0.04 ms (< 0.25 ms floor), so NOT called a regression.
                'case.jitter' => new BenchmarkResult('case.jitter', 'query', 'Jitter', 1000, 7, 0.14, 0.12, 0.15, 0.14, 21.4, 0.0, 500, 'cccccccccccc', false, true),
                'case.diff' => new BenchmarkResult('case.diff', 'blade', 'Diff', 1000, 7, 5.0, 4.8, 5.2, 5.0, 8.0, 0.0, 500, 'eeeeeeeeeeee', true, true),
            ],
        );

        $cmp = $candidate->compareAgainst($loaded, 15.0);
        $byId = [];

        foreach ($cmp['rows'] as $row) {
            $byId[$row['id']] = $row;
        }

        expect($cmp['passed'])->toBeFalse()
            ->and($cmp['regressions'])->toBe(['case.slow'])
            ->and($cmp['parity_mismatches'])->toBe(['case.diff'])
            ->and($byId['case.fast']['status'])->toBe('faster')
            ->and($byId['case.fast']['speedup'])->toBe(2.0)
            ->and($byId['case.slow']['status'])->toBe('regression')
            ->and($byId['case.jitter']['status'])->toBe('same')
            ->and($byId['case.diff']['status'])->toBe('parity-mismatch');

        // All three Strategy reporters render cleanly with comparison data.
        expect((new TableBenchmarkReporter)->render($candidate, $cmp))->toContain('case.fast')
            ->and((new MarkdownBenchmarkReporter)->render($candidate, $cmp))->toContain('| Benchmark | Ops | Baseline CPU |')
            ->and(json_decode((new JsonBenchmarkReporter)->render($candidate, $cmp), true, flags: JSON_THROW_ON_ERROR))
            ->toHaveKey('comparison');
    } finally {
        if (is_file($path)) {
            @unlink($path);
        }
    }
});

it('registers all 21 built-in benchmarks, merges custom config benchmarks, and runs perf:benchmark CLI', function (): void {
    config()->set('page-performance.benchmarks', [DummyCustomBenchmarkCase::class]);

    $registry = BenchmarkRegistry::defaults();
    expect($registry->all())->toHaveCount(22)
        ->and($registry->suites())->toBe(['blade', 'html', 'query', 'report', 'audit', 'custom'])
        ->and($registry->filter('custom'))->toHaveCount(1)
        ->and($registry->filter('blade', 'multikey'))->toHaveCount(1);

    $this->artisan('perf:benchmark', ['--list' => true, '--suite' => 'blade'])
        ->expectsOutputToContain('blade.leaf-static-slot')
        ->expectsOutputToContain('blade.button-multikey-merge')
        ->expectsOutputToContain('blade.bound-attrs-leaf')
        ->assertSuccessful();

    $savePath = sys_get_temp_dir().'/perf-cli-bench-'.uniqid().'.json';

    try {
        $exit = Artisan::call('perf:benchmark', [
            '--suite' => 'blade,query,custom',
            '--only' => 'leaf-static-slot',
            '--runs' => 2,
            '--warmup' => 1,
            '--scale' => '0.02',
            '--format' => 'json',
            '--save' => $savePath,
        ]);

        expect($exit)->toBe(0);

        /** @var array<string, mixed> $json */
        $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        expect($json['results']['blade.leaf-static-slot']['parity_checked'] ?? null)->toBeTrue()
            ->and($json['results']['blade.leaf-static-slot']['parity_passed'] ?? null)->toBeTrue()
            ->and(is_file($savePath))->toBeTrue();

        $mdExit = Artisan::call('perf:benchmark', [
            '--only' => 'leaf-static-slot',
            '--runs' => 2,
            '--warmup' => 1,
            '--scale' => '0.02',
            '--format' => 'markdown',
            '--compare' => $savePath,
        ]);

        $mdOutput = Artisan::output();

        expect($mdExit)->toBe(0)
            ->and($mdOutput)->toContain('| Benchmark | Ops | Baseline CPU |')
            ->and($mdOutput)->toContain('blade.leaf-static-slot');

        $this->artisan('perf:benchmark', ['--format' => 'xml'])->assertExitCode(2);
    } finally {
        if (is_file($savePath)) {
            @unlink($savePath);
        }
    }
});

it('supports custom HtmlCheck strategies on HtmlAuditor and custom FindingExtractor strategies on PageReport', function (): void {
    $customCheck = new class implements HtmlCheck
    {
        public function check(HtmlAuditContext $context): array
        {
            if ($context->isEnabled('missing-viewport') && stripos($context->head(), 'name="viewport"') === false) {
                return [new HtmlFinding('missing-viewport', 'missing viewport meta tag', true)];
            }

            return [];
        }
    };

    $html = '<!doctype html><html lang="en"><head><title>Test</title><meta name="description" content="desc"><link rel="canonical" href="https://example.test/"></head><body><h1>Title</h1></body></html>';

    $audit = HtmlAuditor::audit($html, [], [...HtmlAuditor::defaultChecks(), $customCheck]);
    expect(array_column($audit->findings, 'label'))->toContain('missing-viewport');

    $suppressed = HtmlAuditor::audit($html, ['missing-viewport' => false], [...HtmlAuditor::defaultChecks(), $customCheck]);
    expect(array_column($suppressed->findings, 'label'))->not->toContain('missing-viewport');

    // Custom FindingExtractor composed into FindingCollector -> PageReport
    $customExtractor = new class implements FindingExtractor
    {
        public function extract(PageResult $result, RequestMeasurement $run, array $labels, ?float $runMedianMs): array
        {
            return [new PageFinding('custom-signal', 'custom evidence', 'app/Custom.php:12')];
        }
    };

    $run = new RequestMeasurement(
        status: 200,
        wallMs: 30.0,
        livewireMs: 0.0,
        queries: QueryDigest::of([
            ['sql' => 'select 1', 'bindings' => '[1]', 'ms' => 1.0, 'location' => 'app/Home.php:5'],
            ['sql' => 'select 1', 'bindings' => '[1]', 'ms' => 1.0, 'location' => 'app/Home.php:5'],
        ]),
        snapshots: SnapshotReader::read(''),
        components: [],
        bytes: 1024,
        precomputedCompressedBytes: 512,
    );

    $report = new PageReport(
        results: [new PageResult(MeasurableRoute::measurable('home', '/'), 40.0, [$run])],
        skipped: [],
        livewireTimingAvailable: false,
        opcache: new OpcacheState,
        loadState: new LoadState,
        findingCollector: new FindingCollector([$customExtractor]),
    );

    $plain = new EditorLink(null, '', false);
    $chars = $report->characteristicRows($plain);

    expect($chars)->toHaveCount(1)
        ->and($chars[0][2])->toBe('custom-signal')
        ->and($chars[0][4])->toBe('app/Custom.php:12')
        ->and($report->locations())->toBe([1 => 'app/Custom.php:12']);
});

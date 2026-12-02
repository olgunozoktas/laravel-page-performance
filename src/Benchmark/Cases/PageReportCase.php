<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\LoadState;
use Olgun\PagePerformance\MeasurableRoute;
use Olgun\PagePerformance\OpcacheState;
use Olgun\PagePerformance\OutboundCalls;
use Olgun\PagePerformance\PageReport;
use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\QueryDigest;
use Olgun\PagePerformance\RequestMeasurement;
use Olgun\PagePerformance\SnapshotReader;
use Olgun\PagePerformance\Support\EditorLink;

/**
 * Benchmarks {@see PageReport} sorting, finding extraction, cross-page grouping,
 * and JSON projection across 30 realistic page results — also verifying exact
 * output-hash stability across architecture refactors.
 */
final class PageReportCase extends AbstractBenchmarkCase
{
    /** @var list<PageResult> */
    private array $results = [];

    private OpcacheState $opcache;

    private LoadState $loadState;

    public function __construct()
    {
        $this->opcache = new OpcacheState;
        $this->loadState = new LoadState;
    }

    public function id(): string
    {
        return 'report.page-report';
    }

    public function suite(): string
    {
        return 'report';
    }

    public function label(): string
    {
        return 'PageReport finding extraction + grouping (30 pages)';
    }

    public function defaultIterations(): int
    {
        return 50;
    }

    public function prepare(int $iterations): void
    {
        $this->results = [];

        $htmlAudit = HtmlAuditor::audit('<!doctype html><html><head><title>Page</title></head><body><img src="/a.jpg"></body></html>');

        for ($p = 0; $p < 30; $p++) {
            $queries = [];

            if ($p % 2 === 0) {
                $queries[] = ['sql' => 'select * from "settings" where "id" = ?', 'bindings' => '[1]', 'ms' => 4.2, 'location' => 'app/Settings.php:20'];
                $queries[] = ['sql' => 'select * from "settings" where "id" = ?', 'bindings' => '[1]', 'ms' => 3.8, 'location' => 'app/Settings.php:20'];
            }

            if ($p % 5 === 0) {
                for ($i = 1; $i <= 6; $i++) {
                    $queries[] = ['sql' => 'select * from "profiles" where "user_id" = ?', 'bindings' => '['.$i.']', 'ms' => 3.5, 'location' => 'app/Directory.php:48'];
                }
            }

            $run = new RequestMeasurement(
                status: 200,
                wallMs: 22.0 + ($p * 2.5),
                livewireMs: 5.0,
                queries: QueryDigest::of($queries),
                snapshots: SnapshotReader::read(''),
                components: [],
                bytes: 95_000 + ($p * 1_500),
                outbound: new OutboundCalls,
                cacheControl: ($p % 3 === 0) ? 'no-store' : '',
                html: '',
                childMs: [],
                htmlAudit: $htmlAudit,
                precomputedCompressedBytes: 18_000 + ($p * 300),
            );

            $route = MeasurableRoute::measurable('bench.page.'.$p, '/bench/page-'.$p);
            $this->results[] = new PageResult($route, 48.0, [$run]);
        }
    }

    public function runOnce(int $iterations): string
    {
        $links = new EditorLink(null, '', false);
        $last = '';

        for ($i = 0; $i < $iterations; $i++) {
            $report = new PageReport(
                results: $this->results,
                skipped: [],
                livewireTimingAvailable: true,
                opcache: $this->opcache,
                loadState: $this->loadState,
            );

            $last = json_encode([
                'rows' => $report->rows(),
                'findings' => $report->findingRows($links),
                'characteristics' => $report->characteristicRows($links),
                'finding_pages' => $report->findingPages(),
                'locations' => $report->locations(),
            ], JSON_THROW_ON_ERROR);
        }

        return $last;
    }
}

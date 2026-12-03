<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Illuminate\Support\Facades\DB;
use Olgun\PagePerformance\Report\FindingCollector;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\Support\EditorLink;

/**
 * The measured pages, rendered so a reader knows what to open.
 *
 * MILLISECONDS ARE A COLUMN, NEVER THE SORT KEY. Rows are ordered by repeated
 * queries, then by database share, then by bytes, and only then by time.
 *
 * Finding extraction is delegated to {@see FindingCollector} (Composite /
 * Strategy over {@see FindingExtractor}), and
 * sorting + run-median + diagnosis are computed ONCE per report instead of
 * redundantly across every table method.
 */
final readonly class PageReport
{
    public const array COLUMNS = ['page', 'st', 'ms', 'spread', 'cold', 'db', 'lw', 'q', 'dup', 'snap', 'html', 'wire', 'diagnosis'];

    public const array FINDING_COLUMNS = ['#', 'pages', 'finding', 'evidence', 'where'];

    /** @var list<PageResult> */
    private array $sortedResults;

    /** @var array<int, PageDiagnosis> */
    private array $diagnoses;

    /** @var list<array{page: string, findings: list<PageFinding>}> */
    private array $collectedFindings;

    /**
     * @param  list<PageResult>  $results
     * @param  list<MeasurableRoute>  $skipped
     * @param  bool  $requests  true for the named requests of `perf:requests` ({@see RequestConditions})
     */
    public function __construct(
        private array $results,
        private array $skipped,
        private bool $livewireTimingAvailable,
        private string $filter = '',
        private int $watchdogSeconds = 15,
        private ?OpcacheState $opcache = null,
        private ?LoadState $loadState = null,
        private bool $requests = false,
        private ?string $host = null,
        ?FindingCollector $findingCollector = null,
    ) {
        $this->sortedResults = self::sortResults($results);
        $runMedianMs = self::computeRunMedianMs($this->sortedResults);

        $diagnoses = [];

        foreach ($this->sortedResults as $index => $result) {
            $diagnoses[$index] = $result->diagnosis($runMedianMs);
        }

        $this->diagnoses = $diagnoses;
        $collector = $findingCollector ?? FindingCollector::defaults();
        $this->collectedFindings = $collector->collectAll($this->sortedResults, $this->diagnoses, $runMedianMs);
    }

    /**
     * The table header: a named request is a `request`, a page is a `page`.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        return $this->requests ? ['request', ...array_slice(self::COLUMNS, 1)] : self::COLUMNS;
    }

    /** The warning that the machine was busy when the run started, or null (`LoadState`). */
    public function loadWarning(): ?string
    {
        return ($this->loadState ?? app(LoadState::class))->warning();
    }

    /** The warning that opcache is off in the measuring CLI, or null when it is on (`OpcacheState`). */
    public function opcacheWarning(): ?string
    {
        return $this->opcacheState()->warning();
    }

    /**
     * @return array<string, string>
     */
    public function conditions(): array
    {
        return $this->requests ? RequestConditions::apply($this->pageConditions()) : $this->pageConditions();
    }

    /**
     * @return list<array<int, string>>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->sortedResults as $index => $result) {
            $run = $result->representative();

            if (! $run instanceof RequestMeasurement) {
                $rows[] = [$result->route->label(), '—', '—', '—', '—', '—', '—', '—', '—', '—', '—', '—', 'COULD NOT MEASURE: '.$result->failure];

                continue;
            }

            $rows[] = [
                $result->route->label(),
                (string) $run->status,
                sprintf('%.1f', $run->wallMs),
                sprintf('%.0f%%', $result->spreadPercent()),
                sprintf('%.0f', $result->coldMs),
                sprintf('%.1f', $run->dbMs()),
                sprintf('%.1f', $run->livewireMs),
                (string) $run->queries->count(),
                (string) $run->queries->avoidableExecutions(),
                self::kb($run->snapshots->totalBytes()),
                self::kb($run->bytes),
                self::kb($run->compressedBytes()),
                $run->answeredWithThePage()
                    ? implode(' · ', $this->diagnoses[$index]->labels())
                    : sprintf('NOT THE PAGE — answered %d', $run->status),
            ];
        }

        return $rows;
    }

    /**
     * Every actionable defect, grouped across pages, worst page first.
     *
     * @return list<array<int, string>>
     */
    public function findingRows(EditorLink $links): array
    {
        return FindingCollector::groupedRows($this->collectedFindings, $links, true);
    }

    /**
     * Characteristics (where time goes / measurement trust), kept apart from defects.
     *
     * @return list<array<int, string>>
     */
    public function characteristicRows(EditorLink $links): array
    {
        return FindingCollector::groupedRows($this->collectedFindings, $links, false);
    }

    /**
     * The pages behind each grouped finding, for `--json`.
     *
     * @return array<string, list<string>>
     */
    public function findingPages(): array
    {
        return FindingCollector::findingPages($this->collectedFindings);
    }

    /**
     * Finding number => its location, for `--open=N`.
     *
     * @return array<int, string>
     */
    public function locations(): array
    {
        return FindingCollector::locations($this->collectedFindings);
    }

    /** Nothing measured is NOT a pass — the command turns this into exit 2. */
    public function everythingMeasured(): bool
    {
        foreach ($this->results as $result) {
            if (! $result->measured()) {
                return false;
            }
        }

        return $this->results !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $blade = [];
        $resources = [];
        $eloquent = [];
        $cache = [];
        $bundles = [];

        foreach ($this->sortedResults as $result) {
            $run = $result->representative();

            if (! $run instanceof RequestMeasurement) {
                continue;
            }

            $label = $result->route->label();

            if ($run->bladeProfile !== []) {
                $blade[$label] = $run->bladeProfile;
            }

            if ($run->eloquentProfile !== []) {
                $eloquent[$label] = $run->eloquentProfile;
            }

            if ($run->cacheProfile !== []) {
                $cache[$label] = $run->cacheProfile;
            }

            if ($run->bundleMetrics !== []) {
                $bundles[$label] = $run->bundleMetrics;
            }

            if ($run->cpuMs > 0.0 || $run->peakMemoryMb > 0.0) {
                $resources[$label] = [
                    'cpu_ms' => round($run->cpuMs, 2),
                    'peak_memory_mb' => round($run->peakMemoryMb, 2),
                ];
            }
        }

        $plain = new EditorLink(null, '', false);

        $data = [
            'conditions' => $this->conditions(),
            'opcache_warning' => $this->opcacheWarning(),
            'load_warning' => $this->loadWarning(),
            'columns' => $this->columns(),
            'rows' => $this->rows(),
            'finding_columns' => self::FINDING_COLUMNS,
            'findings' => $this->findingRows($plain),
            'characteristics' => $this->characteristicRows($plain),
            'finding_pages' => $this->findingPages(),
            'blade' => $blade,
            'resources' => $resources,
            'skipped' => array_map(static fn (MeasurableRoute $r): array => ['route' => $r->name, 'reason' => $r->skipReason], $this->skipped),
        ];

        if ($eloquent !== []) {
            $data['eloquent'] = $eloquent;
        }

        if ($cache !== []) {
            $data['cache'] = $cache;
        }

        if ($bundles !== []) {
            $data['bundles'] = $bundles;
        }

        return $data;
    }

    private function opcacheState(): OpcacheState
    {
        return $this->opcache ?? app(OpcacheState::class);
    }

    /**
     * @return array<string, string>
     */
    private function pageConditions(): array
    {
        $failures = count(array_filter($this->results, static fn (PageResult $r): bool => ! $r->measured()));

        $conditions = [
            'Mode' => sprintf(
                'in-process · %d warmup + %d measured · median reported · cold shown separately',
                config()->integer('page-performance.warmup', 1),
                count($this->results[0]->runs ?? []),
            ),
            'Database' => sprintf('%s "%s" — the REAL local data, not the test fixture', DB::getDefaultConnection(), DB::connection()->getDatabaseName()),
            'Runtime' => sprintf(
                'PHP %s · opcache %s · APP_DEBUG=%s · Livewire phase timing %s',
                PHP_VERSION,
                $this->opcacheState()->enabled() ? 'on' : 'off',
                config()->boolean('app.debug') ? 'true' : 'false',
                $this->livewireTimingAvailable ? 'ON' : 'OFF — '.LivewireProfile::unavailableReason(),
            ),
            'Answered' => sprintf(
                '%d returned the page · %d answered a non-2xx and are reported as NOT THE PAGE',
                $this->answeredCount(true),
                $this->answeredCount(false),
            ),
            'Coverage' => $this->filter === ''
                ? sprintf('%d measured · %d not requestable, each with a reason · %d could not be measured', count($this->results) - $failures, count($this->skipped), $failures)
                : sprintf('FILTERED to "%s" — %d measured. This is NOT a sweep of the application.', $this->filter, count($this->results) - $failures),
            'Watchdog' => match (true) {
                ! Watchdog::available() => 'OFF — ext-pcntl is absent, so a page with a loop will hang this sweep',
                $this->watchdogSeconds <= 0 => 'OFF by --timeout=0 — a page with a loop will hang this sweep',
                default => sprintf('%d s per page — over that is reported as a loop, not as slowness', $this->watchdogSeconds),
            },
            'Budgets' => 'NOT evaluated here — they are calibrated on the seeded fixture, this reads live data',
            'Not measured' => 'network, TLS, browser render, opcache-warm production, concurrency, mutations',
        ];

        if ($this->host !== null && $this->host !== '') {
            $conditions['Host'] = $this->host;
        }

        return $conditions;
    }

    private function answeredCount(bool $withThePage): int
    {
        $n = 0;

        foreach ($this->results as $result) {
            $run = $result->representative();

            if ($run instanceof RequestMeasurement && $run->answeredWithThePage() === $withThePage) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Median wall time across healthy 2xx pages (null when fewer than 3 answered).
     *
     * @param  list<PageResult>  $results
     */
    private static function computeRunMedianMs(array $results): ?float
    {
        $times = [];

        foreach ($results as $result) {
            $run = $result->representative();

            if ($run instanceof RequestMeasurement && $run->answeredWithThePage()) {
                $times[] = $run->wallMs;
            }
        }

        if (count($times) < 3) {
            return null;
        }

        sort($times);
        $middle = intdiv(count($times), 2);

        return count($times) % 2 === 1
            ? $times[$middle]
            : ($times[$middle - 1] + $times[$middle]) / 2;
    }

    /**
     * Schwartzian pre-keyed sort: worst first by evidence, computing each page's
     * sort tuple once instead of O(P log P) times inside `usort`.
     *
     * @param  list<PageResult>  $results
     * @return list<PageResult>
     */
    private static function sortResults(array $results): array
    {
        $keyed = [];

        foreach ($results as $result) {
            $run = $result->representative();
            $measured = $run instanceof RequestMeasurement;
            $keyed[] = [
                'result' => $result,
                'measured' => $measured,
                'avoidable' => $measured ? $run->queries->avoidableExecutions() : -1,
                'dbMs' => $measured ? $run->dbMs() : -1.0,
                'bytes' => $measured ? $run->bytes : -1,
                'wallMs' => $measured ? $run->wallMs : -1.0,
            ];
        }

        usort($keyed, static function (array $a, array $b): int {
            if (! $a['measured'] || ! $b['measured']) {
                return $b['measured'] ? 1 : -1;
            }

            return [$b['avoidable'], $b['dbMs'], $b['bytes'], $b['wallMs']]
                <=> [$a['avoidable'], $a['dbMs'], $a['bytes'], $a['wallMs']];
        });

        return array_column($keyed, 'result');
    }

    private static function kb(int $bytes): string
    {
        return $bytes >= 1_024 ? sprintf('%.0fK', $bytes / 1_024) : (string) $bytes;
    }
}

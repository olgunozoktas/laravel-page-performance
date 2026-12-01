<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Illuminate\Support\Facades\DB;
use Olgun\PagePerformance\Support\EditorLink;

/**
 * The measured pages, rendered so a reader knows what to open.
 *
 * MILLISECONDS ARE A COLUMN, NEVER THE SORT KEY. Rows are ordered by repeated
 * queries, then by database share, then by bytes, and only then by time. That
 * single rule is what stops the cold-process trap producing a confident wrong
 * ranking: the deterministic evidence decides the order and the clock is the
 * tiebreak of last resort.
 *
 * IT STATES ITS OWN CONDITIONS FIRST. A number that does not say what it
 * measured cannot be re-audited, and half the numbers here would be different
 * on another machine or another database. What was NOT measured is printed too,
 * because absence stated as a decision is the difference between a scope and a
 * blind spot.
 *
 * AN `ok` PAGE STILL PRINTS ITS NUMBERS. A healthy row and a row the tool
 * failed to measure must not look the same.
 */
final readonly class PageReport
{
    public const array COLUMNS = ['page', 'st', 'ms', 'spread', 'cold', 'db', 'lw', 'q', 'dup', 'snap', 'html', 'wire', 'diagnosis'];

    /**
     * The median page in this run, which is what `runaway` compares against.
     *
     * A NON-2XX IS EXCLUDED. An error page is small and fast, and five of them
     * on one real board dragged the median down far enough to make a healthy
     * page look like an outlier. The baseline must be built from pages.
     *
     * Null when fewer than three pages answered: two pages have no meaningful
     * middle, and calling one of them the outlier is arithmetic, not evidence.
     */
    private function runMedianMs(): ?float
    {
        // Recomputed rather than memoised: this class is readonly on purpose,
        // and a sweep is tens of pages, not thousands.
        $times = [];

        foreach ($this->results as $result) {
            $run = $result->representative();

            if ($run instanceof RequestMeasurement && $run->answeredWithThePage()) {
                $times[] = $result->medianWallMs();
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
    ) {}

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

    private function opcacheState(): OpcacheState
    {
        return $this->opcache ?? app(OpcacheState::class);
    }

    /**
     * @return array<string, string>
     */
    public function conditions(): array
    {
        return $this->requests ? RequestConditions::apply($this->pageConditions()) : $this->pageConditions();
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
            // A guard that is off must say so. Silence about a watchdog reads
            // as an armed one, and the whole point of it is what happens when
            // nobody is watching the terminal.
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
     * @return list<array<int, string>>
     */
    public function rows(): array
    {
        $sorted = $this->sorted();

        return array_map(function (PageResult $result): array {
            $run = $result->representative();

            if (! $run instanceof RequestMeasurement) {
                return [$result->route->label(), '—', '—', '—', '—', '—', '—', '—', '—', '—', '—', '—', 'COULD NOT MEASURE: '.$result->failure];
            }

            return [
                $result->route->label(),
                (string) $run->status,
                sprintf('%.1f', $result->medianWallMs()),
                sprintf('%.0f%%', $result->spreadPercent()),
                sprintf('%.0f', $result->coldMs),
                sprintf('%.1f', $run->dbMs()),
                sprintf('%.1f', $run->livewireMs),
                (string) $run->queries->count(),
                (string) $run->queries->avoidableExecutions(),
                $this->kb($run->snapshots->totalBytes()),
                $this->kb($run->bytes),
                $this->kb($run->compressedBytes()),
                // A non-2xx is NOT the page. Five routes on one real board
                // answered 404 because their flags were off, and every one was
                // reported as a healthy page that sorted to the bottom of an
                // evidence-first ranking — which reads as the healthiest pages
                // in the application.
                $run->answeredWithThePage()
                    ? implode(' · ', $result->diagnosis($this->runMedianMs())->labels())
                    : sprintf('NOT THE PAGE — answered %d', $run->status),
            ];
        }, $sorted);
    }

    public const array FINDING_COLUMNS = ['#', 'pages', 'finding', 'evidence', 'where'];

    /**
     * Every finding, GROUPED, worst page first.
     *
     * ONE DEFECT IS ONE ROW, however many pages carry it. A real sweep produced
     * 77 rows, and 28 of them were the same table-existence check from the same
     * line of the same shared-data class — one defect, printed once per page,
     * burying the six that were distinct. A report you have to de-duplicate by
     * eye is a report that gets skimmed.
     *
     * Grouping is by finding, evidence and location together, so two pages
     * repeating DIFFERENT queries stay two rows.
     *
     * @return list<array<int, string>>
     */
    public function findingRows(EditorLink $links): array
    {
        return $this->rowsFor($links, true);
    }

    /**
     * Where the time goes, and where a measurement should not be trusted.
     *
     * NOT defects, and kept apart from them for a reason: a board with every
     * duplicate query fixed still had five rows, none of which anybody should
     * act on. A findings count that cannot reach zero is a count people stop
     * reading.
     *
     * @return list<array<int, string>>
     */
    public function characteristicRows(EditorLink $links): array
    {
        return $this->rowsFor($links, false);
    }

    /**
     * @return list<array<int, string>>
     */
    private function rowsFor(EditorLink $links, bool $defectsOnly): array
    {
        $groups = [];

        foreach ($this->sorted() as $result) {
            foreach ($this->findingsFor($result) as $finding) {
                if (in_array($finding['finding'], PageDiagnosis::DEFECTS, true) !== $defectsOnly) {
                    continue;
                }

                $key = $finding['finding'].'|'.$finding['evidence'].'|'.$finding['where'];

                $groups[$key] ??= [...$finding, 'pages' => []];
                $groups[$key]['pages'][] = $result->route->label();
            }
        }

        $rows = [];
        $n = 0;

        foreach ($groups as $group) {
            $pages = $group['pages'];

            $rows[] = [
                (string) ++$n,
                count($pages) === 1 ? $pages[0] : sprintf('%d pages', count($pages)),
                $group['finding'],
                $group['evidence'],
                // An em dash for a finding that HAS no location, never
                // "location unknown" — that phrase means we looked and failed,
                // and a payload size has no line of code to point at.
                $group['where'] === '' ? '—' : $links->render($group['where']),
            ];
        }

        return $rows;
    }

    /**
     * The pages behind a grouped finding, for `--json` and for anyone who needs
     * the list rather than the count.
     *
     * @return array<string, list<string>>
     */
    public function findingPages(): array
    {
        $groups = [];

        foreach ($this->sorted() as $result) {
            foreach ($this->findingsFor($result) as $finding) {
                $groups[$finding['finding'].' · '.$finding['evidence']][] = $result->route->label();
            }
        }

        return $groups;
    }

    /**
     * @return list<array{finding: string, evidence: string, where: string}>
     */
    private function findingsFor(PageResult $result): array
    {
        $run = $result->representative();

        // A 404 is not a fast page; it is not the page. Nothing measured on a
        // non-2xx response says anything about the route it was requested for.
        if (! $run instanceof RequestMeasurement || ! $run->answeredWithThePage() || $result->diagnosis($this->runMedianMs())->isOk()) {
            return [];
        }

        $labels = $result->diagnosis($this->runMedianMs())->labels();
        $defects = PageDiagnosis::DEFECTS;
        $found = [];

        foreach ($run->queries->repeated() as $repeat) {
            $found[] = [
                'finding' => 'repeated-query',
                'evidence' => sprintf('x%d %s', $repeat['runs'], mb_strimwidth($repeat['sql'], 0, 58, '…')),
                'where' => $repeat['location'] ?? '',
            ];
        }

        foreach ($run->queries->nPlusOne() as $loop) {
            $found[] = [
                'finding' => 'n-plus-one',
                'evidence' => sprintf('%d distinct bindings · %s', $loop['distinct_bindings'], mb_strimwidth($loop['sql'], 0, 44, '…')),
                'where' => $loop['location'] ?? '',
            ];
        }

        if (in_array('runaway', $labels, true)) {
            $median = $this->runMedianMs() ?? 0.0;
            $found[] = [
                'finding' => 'runaway',
                // No file, deliberately. Every other finding names one because a
                // query or a component reported its own call site. Nothing
                // reports a loop, so pointing anywhere would be a guess.
                'evidence' => sprintf(
                    '%.0f ms — %.0fx the run median of %.1f ms, with no query, vendor call or component to explain it. Read the controller.',
                    $result->medianWallMs(),
                    $result->medianWallMs() / max($median, 0.01),
                    $median,
                ),
                'where' => '',
            ];
        }

        if (in_array('vendor-bound', $labels, true)) {
            $found[] = [
                'finding' => 'vendor-bound',
                'evidence' => sprintf('outbound HTTP inside the render — %s', $run->outbound->summary()),
                'where' => '',
            ];
        }

        if (in_array('uncacheable', $labels, true)) {
            $found[] = [
                'finding' => 'uncacheable',
                'evidence' => $run->carriesPerSessionState()
                    // The important half. Removing the header would publish one
                    // visitor's token to the next.
                    ? 'no-store — and this page carries a per-session token, so it could NOT be shared-cached anyway'
                    : 'Livewire set no-store; nothing per-session is on the page, so this one is worth questioning',
                'where' => '',
            ];
        }

        if (in_array('db-bound', $labels, true)) {
            $slowest = $run->queries->slowest();
            $found[] = [
                'finding' => 'db-bound',
                'evidence' => sprintf('%.0f%% of the request is the database · slowest %.1f ms', $run->dbMs() / max($run->wallMs, 0.01) * 100, $slowest['ms'] ?? 0.0),
                'where' => $slowest['location'] ?? '',
            ];
        }

        if (in_array('livewire-bound', $labels, true)) {
            $found[] = [
                'finding' => 'livewire-bound',
                'evidence' => sprintf('%.0f%% of the request is Livewire', $run->livewireMs / max($run->wallMs, 0.01) * 100),
                'where' => '',
            ];
        }

        foreach ($run->components as $component) {
            if ($component->isChildHeavy($run->childMs)) {
                $largest = $component->largestChildMs($run->childMs);
                $childId = $component->largestChildId($run->childMs);

                $found[] = [
                    'finding' => 'child-heavy',
                    // The child is NAMED. The previous wording said "one child"
                    // while summing all of them, which is a false sentence
                    // about any normally composed page.
                    'evidence' => sprintf(
                        '%s spends %.0f%% of its %.1f ms render inside %s',
                        $component->name,
                        $largest / max($component->renderMs(), 0.01) * 100,
                        $component->renderMs(),
                        $childId === null ? 'a child' : $run->componentName($childId),
                    ),
                    'where' => '',
                ];
            }
        }

        if (in_array('payload-heavy', $labels, true) || in_array('oversized-html', $labels, true)) {
            $found[] = [
                'finding' => 'payload-heavy',
                'evidence' => sprintf('%s over the wire (%s uncompressed)', $this->kb($run->compressedBytes()), $this->kb($run->bytes)),
                'where' => '',
            ];
        }

        $heaviest = $run->snapshots->heaviest();

        if (in_array('snapshot-heavy', $labels, true) && $heaviest !== null) {
            $found[] = [
                'finding' => 'snapshot-heavy',
                'evidence' => sprintf('%s carries %s, sent up AND back per interaction', $heaviest['name'], $this->kb($heaviest['bytes'])),
                'where' => '',
            ];
        }

        if ($run->htmlAudit !== null) {
            foreach ($run->htmlAudit->findings as $htmlFinding) {
                $found[] = [
                    'finding' => $htmlFinding->label,
                    'evidence' => $htmlFinding->evidence,
                    'where' => '',
                ];
            }
        }

        if ($result->isNoisy()) {
            $found[] = [
                'finding' => 'noisy-measurement',
                'evidence' => sprintf('%.0f%% spread — this row\'s position is not trustworthy', $result->spreadPercent()),
                'where' => '',
            ];
        }

        return $found;
    }

    /**
     * Finding number => its location, for `--open=N`.
     *
     * Numbered exactly as the two tables print them, so the number a reader
     * types is the number they are looking at.
     *
     * @return array<int, string>
     */
    public function locations(): array
    {
        $plain = new EditorLink(null, '', false);
        $found = [];
        $n = 0;

        foreach ([$this->findingRows($plain), $this->characteristicRows($plain)] as $table) {
            foreach ($table as $row) {
                $n++;

                if ($row[4] !== '—' && $row[4] !== 'location unknown') {
                    $found[$n] = $row[4];
                }
            }
        }

        return $found;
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

        foreach ($this->sorted() as $result) {
            $run = $result->representative();

            if (! $run instanceof RequestMeasurement) {
                continue;
            }

            $label = $result->route->label();

            if ($run->bladeProfile !== []) {
                $blade[$label] = $run->bladeProfile;
            }

            if ($run->cpuMs > 0.0 || $run->peakMemoryMb > 0.0) {
                $resources[$label] = [
                    'cpu_ms' => round($run->cpuMs, 2),
                    'peak_memory_mb' => round($run->peakMemoryMb, 2),
                ];
            }
        }

        return [
            'conditions' => $this->conditions(),
            'opcache_warning' => $this->opcacheWarning(),
            'load_warning' => $this->loadWarning(),
            'columns' => $this->columns(),
            'rows' => $this->rows(),
            'finding_columns' => self::FINDING_COLUMNS,
            'findings' => $this->findingRows(new EditorLink(null, '', false)),
            'characteristics' => $this->characteristicRows(new EditorLink(null, '', false)),
            'finding_pages' => $this->findingPages(),
            'blade' => $blade,
            'resources' => $resources,
            'skipped' => array_map(static fn (MeasurableRoute $r): array => ['route' => $r->name, 'reason' => $r->skipReason], $this->skipped),
        ];
    }

    /**
     * Worst first, by EVIDENCE rather than by clock.
     *
     * @return list<PageResult>
     */
    private function sorted(): array
    {
        $sorted = $this->results;

        usort($sorted, function (PageResult $a, PageResult $b): int {
            $runA = $a->representative();
            $runB = $b->representative();

            if (! $runA instanceof RequestMeasurement || ! $runB instanceof RequestMeasurement) {
                return $runB instanceof RequestMeasurement ? 1 : -1;
            }

            return [$runB->queries->avoidableExecutions(), $runB->dbMs(), $runB->bytes, $b->medianWallMs()]
                <=> [$runA->queries->avoidableExecutions(), $runA->dbMs(), $runA->bytes, $a->medianWallMs()];
        });

        return $sorted;
    }

    private function kb(int $bytes): string
    {
        return $bytes >= 1_024 ? sprintf('%.0fK', $bytes / 1_024) : (string) $bytes;
    }
}

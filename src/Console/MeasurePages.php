<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Olgun\PagePerformance\BaselineComparator;
use Olgun\PagePerformance\LivewireProfile;
use Olgun\PagePerformance\LoadState;
use Olgun\PagePerformance\MeasurableRoute;
use Olgun\PagePerformance\PageMeasurer;
use Olgun\PagePerformance\PageReport;
use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\QueryBottleneckAnalyzer;
use Olgun\PagePerformance\RequestMeasurement;
use Olgun\PagePerformance\RouteCatalogue;
use Olgun\PagePerformance\SessionGuardHelper;
use Olgun\PagePerformance\Watchdog;

/**
 * What does each page cost, and why?
 *
 * READ-ONLY, AND IT REFUSES TO RUN IN PRODUCTION. It requests GET routes only
 * (with no parameters, or with the values the host names), so nothing it does
 * can change what it is measuring.
 *
 * IT MEASURES THE REAL LOCAL DATABASE, NOT THE TEST FIXTURE, and that is the
 * decision that makes it worth running. On an empty database the board home
 * renders no promotions — about 30 KB instead of 248 KB and 8 queries instead
 * of 20 — which is not a pessimistic version of the truth, it is a number about
 * software nobody ships. A budget test against a seeded fixture covers that case, which is the
 * right shape for a gate; this is the instrument.
 *
 * IT DOES NOT JUDGE BUDGETS. Budgets are calibrated on the seeded fixture and
 * this reads live data, so comparing them would mark almost every page over and
 * the label would stop meaning anything.
 */
final class MeasurePages extends Command
{
    use RendersPageReport;

    protected $signature = 'perf:pages
        {--as= : Sign in as this local user (id or email) so authenticated pages are measured}
        {--host= : Request host (for multi-tenant apps that resolve the tenant from the domain)}
        {--repeat=5 : Timed iterations per page; the first is always discarded}
        {--only= : Substring filter on the route name}
        {--param=* : A value for a route parameter, as route.name:parameter=value (repeatable; wins over page-performance.parameters)}
        {--shuffle : Randomise page order, so an ordering effect becomes visible}
        {--timeout=15 : Seconds one page may take before it is called a loop; 0 switches the watchdog off}
        {--no-html-audit : Skip SEO, Core Web Vitals, and DOM HTML checks}
        {--queries : Display per-page database query bottleneck breakdown (normalized SQL, timings, flags, call sites; zero raw bindings)}
        {--explain : Run read-only SQL EXPLAIN on the slowest SELECT queries per page (detects full table scans, filesorts, missing indexes)}
        {--slow-query-ms= : Threshold in ms above which a query is flagged SLOW (default page-performance.slow_query_ms)}
        {--snapshot-breakdown : Display top Livewire snapshot properties by byte size (property names only, never values)}
        {--save-baseline= : Save deterministic per-page counters to a JSON baseline file for CI regression checks}
        {--compare= : Compare deterministic per-page counters against a saved JSON baseline file and fail on regressions}
        {--byte-tolerance=5 : Allowed percentage growth for wire_bytes and snapshot_bytes when using --compare}
        {--open= : Open finding N in the configured editor (for terminals with no clickable links)}
        {--json : Machine-readable report}';

    protected $description = 'Measure every GET page whose parameters are known and report what it costs, worst first';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->components->error('perf:pages measures by making requests. It will not do that against production.');

            return self::FAILURE;
        }

        $this->raiseMemoryLimit();

        try {
            $catalogue = RouteCatalogue::fromConfig($this->parameterOptions());
        } catch (InvalidArgumentException $invalid) {
            $this->components->error($invalid->getMessage());

            return self::INVALID;
        }

        $routes = $this->routes($catalogue);

        if ($routes === []) {
            $this->components->error('No measurable routes matched. Nothing was measured, which is NOT a pass.');

            return 2;
        }

        // Before the first page: the load that the measurement itself makes must not count.
        $load = app(LoadState::class)->measured();

        $hostOption = $this->option('host');
        $configuredHost = config('page-performance.host');
        $host = is_string($hostOption) && $hostOption !== ''
            ? $hostOption
            : (is_string($configuredHost) && $configuredHost !== '' ? $configuredHost : null);

        $auditHtml = $this->option('no-html-audit') !== true
            && config()->boolean('page-performance.audit_html', true);
        $explain = $this->option('explain') === true;

        $measurer = new PageMeasurer(
            warmup: config()->integer('page-performance.warmup', 1),
            iterations: max(1, (int) $this->option('repeat')),
            actingAs: $this->actor(),
            watchdog: new Watchdog((int) $this->option('timeout')),
            host: $host,
            auditHtml: $auditHtml,
            explain: $explain,
        );

        $results = [];

        foreach ($routes as $route) {
            $results[] = $measurer->measure($route);
        }

        $only = $this->option('only');

        $report = new PageReport(
            $results,
            $catalogue->skipped(),
            LivewireProfile::available(),
            is_string($only) ? $only : '',
            watchdogSeconds: (int) $this->option('timeout'),
            loadState: $load,
            host: $host,
        );

        $baselineSnapshot = BaselineComparator::extract($results);
        $saveBaseline = $this->option('save-baseline');

        if (is_string($saveBaseline) && $saveBaseline !== '') {
            BaselineComparator::save($saveBaseline, $baselineSnapshot);
        }

        $comparison = null;
        $comparePath = $this->option('compare');

        if (is_string($comparePath) && $comparePath !== '') {
            $loaded = BaselineComparator::load($comparePath);

            if ($loaded === null) {
                $this->components->error(sprintf('Baseline file not found or invalid JSON: %s', $comparePath));

                return self::INVALID;
            }

            $tolerance = is_numeric($this->option('byte-tolerance')) ? (float) $this->option('byte-tolerance') : 5.0;
            $comparison = BaselineComparator::compare($loaded, $baselineSnapshot, $tolerance);
        }

        $showQueries = $this->option('queries') === true;
        $slowQueryMs = $this->resolveSlowQueryThresholdMs();

        if ($this->option('json') === true) {
            $payload = $report->toArray();

            if ($showQueries) {
                $payload['query_breakdown'] = QueryBottleneckAnalyzer::collectAcrossPages($results, $slowQueryMs);
            }

            if ($explain) {
                $payload['explain_plans'] = $this->collectExplainPlans($results);
            }

            if ($this->option('snapshot-breakdown') === true) {
                $payload['snapshot_breakdown'] = $this->collectSnapshotBreakdown($results);
            }

            if ($comparison !== null) {
                $payload['baseline_comparison'] = $comparison;
            }

            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            if ($comparison !== null && ! $comparison['passed']) {
                return self::FAILURE;
            }

            return $report->everythingMeasured() ? self::SUCCESS : 2;
        }

        $this->render($report);

        if ($showQueries) {
            $this->renderQueryBreakdown($results, $slowQueryMs, 'page');
        }

        if ($explain) {
            $this->renderExplainPlans($results, 'page');
        }

        if ($this->option('snapshot-breakdown') === true) {
            $this->renderSnapshotBreakdown($results);
        }

        if (is_string($saveBaseline) && $saveBaseline !== '') {
            $this->components->info(sprintf('Saved deterministic baseline to %s', $saveBaseline));
        }

        if ($comparison !== null) {
            $this->renderBaselineComparison($comparison);

            if (! $comparison['passed']) {
                return self::FAILURE;
            }
        }

        return $report->everythingMeasured() ? self::SUCCESS : 2;
    }

    /**
     * @return list<MeasurableRoute>
     */
    private function routes(RouteCatalogue $catalogue): array
    {
        $routes = $catalogue->measurable();

        $only = $this->option('only');

        if (is_string($only) && $only !== '') {
            $routes = array_values(array_filter($routes, static fn (MeasurableRoute $r): bool => str_contains($r->name, $only)));
        }

        if ($this->option('shuffle') === true) {
            shuffle($routes);
        }

        return $routes;
    }

    /**
     * @return list<string>
     */
    private function parameterOptions(): array
    {
        $options = $this->option('param');

        return is_array($options) ? array_values(array_filter($options, is_string(...))) : [];
    }

    /**
     * The user to measure authenticated pages as, resolved through the HOST's
     * own auth provider.
     *
     * A package cannot name `App\Models\User` — plenty of applications do not
     * have one, and the ones that do may not call it that. The configured
     * provider already knows what a user is here, so it is asked instead.
     */
    private function actor(): ?Authenticatable
    {
        $as = $this->option('as');

        if (! is_string($as) || $as === '') {
            return null;
        }

        $user = SessionGuardHelper::resolveActor($as);

        if (! $user instanceof Authenticatable) {
            $this->components->warn(sprintf('No user matched "%s" through the configured provider. Only public pages will be measured.', $as));
        }

        return $user;
    }

    /**
     * @param  list<PageResult>  $results
     * @return array<string, list<array{component: string, bytes: int, properties: list<array{name: string, bytes: int}>}>>
     */
    private function collectSnapshotBreakdown(array $results): array
    {
        $breakdown = [];

        foreach ($results as $result) {
            $run = $result->representative();

            if (! $run instanceof RequestMeasurement || $run->snapshots->count() === 0) {
                continue;
            }

            $breakdown[$result->route->label()] = $run->snapshots->propertyBreakdown();
        }

        return $breakdown;
    }

    /**
     * @param  list<PageResult>  $results
     */
    private function renderSnapshotBreakdown(array $results): void
    {
        $rows = [];

        foreach ($this->collectSnapshotBreakdown($results) as $page => $components) {
            foreach ($components as $comp) {
                $props = array_map(
                    static fn (array $p): string => sprintf('%s (%s)', $p['name'], $p['bytes'] >= 1024 ? sprintf('%.1fK', $p['bytes'] / 1024) : $p['bytes'].'B'),
                    $comp['properties'],
                );

                $rows[] = [
                    $page,
                    $comp['component'],
                    sprintf('%.1f KB', $comp['bytes'] / 1024),
                    $props === [] ? '-' : implode(', ', $props),
                ];
            }
        }

        if ($rows === []) {
            return;
        }

        $this->newLine();
        $this->components->twoColumnDetail('<options=bold>Livewire Snapshot Breakdown</>', 'property names and byte sizes only (zero values read)');
        $this->table(['page', 'component', 'snapshot', 'top properties'], $rows);
    }

    /**
     * @param  array{
     *   passed: bool,
     *   regressions: list<array{page: string, metric: string, baseline: int, current: int, delta: int}>,
     *   improvements: list<array{page: string, metric: string, baseline: int, current: int, delta: int}>,
     *   new_pages: list<string>,
     * }  $comparison
     */
    private function renderBaselineComparison(array $comparison): void
    {
        $this->newLine();

        if ($comparison['passed']) {
            $this->components->info(sprintf(
                'Baseline gate PASSED (0 regressions, %d improvements).',
                count($comparison['improvements']),
            ));
        } else {
            $this->components->error(sprintf(
                'Baseline gate FAILED (%d deterministic %s detected).',
                count($comparison['regressions']),
                count($comparison['regressions']) === 1 ? 'regression' : 'regressions',
            ));

            $rows = array_map(
                static fn (array $r): array => [
                    $r['page'],
                    $r['metric'],
                    (string) $r['baseline'],
                    (string) $r['current'],
                    '+'.$r['delta'],
                ],
                $comparison['regressions'],
            );

            $this->table(['page', 'metric', 'baseline', 'current', 'delta'], $rows);
        }
    }
}

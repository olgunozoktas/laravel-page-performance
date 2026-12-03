<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Olgun\PagePerformance\Audit\BundleBudgetAnalyzer;
use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Blade\BladeProfiler;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\ExternalBladeBridge;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Requests one page several times and reports what it costs (warmup excluded,
 * one redirect hop followed, GET-only or sandboxed writes, query bindings hashed).
 *
 * NOT `readonly`: holds a mutable query buffer so `listenOnce()` registers one
 * DB listener per measurer instead of leaking a closure per request.
 */
final class PageMeasurer
{
    /**
     * Queries seen since the buffer was last cleared.
     *
     * @var list<array{sql: string, bindings: string, ms: float, location: string|null}>
     */
    private array $records = [];

    private bool $listening = false;

    private bool $capturingQueries = false;

    private ?string $basePathPrefix = null;

    private ?string $defaultGuard = null;

    private OutboundCalls $outbound;

    private ?MeasurementObservers $observers = null;

    public function __construct(
        private int $warmup = 1,
        private int $iterations = 5,
        private ?Authenticatable $actingAs = null,
        private ?Watchdog $watchdog = null,
        private ?RequestSandbox $sandbox = null,
        private ?string $host = null,
        private bool $auditHtml = true,
        private bool $explain = false,
    ) {}

    public function measure(MeasurableRoute $route): PageResult
    {
        return $this->measureAs($route, MeasurableRequest::page($route->name, $route->path(), $this->host));
    }

    /**
     * One named request of `perf:requests`, with the values of the fixture.
     *
     * ITS BUDGET IS JUDGED, unlike a page's. The request runs on the rows that
     * the host's fixture makes, which is the fixture that its budget is
     * measured on, so `query-heavy` and `unbudgeted` mean something here.
     *
     * @param  array<string, string|int|float|bool>  $values
     */
    public function measureRequest(MeasurableRequest $request, array $values = [], ?int $queryBudget = null, bool $budgetsApply = false): PageResult
    {
        try {
            $resolved = $request->resolve($values);
        } catch (InvalidArgumentException $invalid) {
            return PageResult::failed($request->route(), Str::limit($invalid->getMessage(), 120));
        }

        return $this->measureAs($request->route(), $resolved, $queryBudget, $budgetsApply);
    }

    private function measureAs(MeasurableRoute $route, MeasurableRequest $request, ?int $queryBudget = null, bool $budgetsApply = false): PageResult
    {
        $this->outbound ??= new OutboundCalls;
        $this->defaultGuard ??= Auth::getDefaultDriver();

        $profile = new LivewireProfile;
        $profile->subscribe();

        $observers = new MeasurementObservers(explain: $this->explain);
        $this->observers = $observers;
        $observers->subscribe();

        $bladeProfiler = new BladeProfiler;
        $bladeRuntime = app()->bound(BladeRuntime::class) ? app(BladeRuntime::class) : null;

        if ($bladeRuntime instanceof BladeRuntime) {
            $bladeRuntime->attachProfiler($bladeProfiler);
        }

        ExternalBladeBridge::attachProfiler($bladeProfiler);

        try {
            $cold = 0.0;

            for ($i = 0; $i < max(1, $this->warmup); $i++) {
                $warmMs = $this->onceWarmup($request, $profile, $bladeProfiler, $bladeRuntime);
                $cold = $i === 0 ? $warmMs : $cold;
            }

            $runs = [];

            for ($i = 0; $i < max(1, $this->iterations); $i++) {
                $runs[] = $this->once($request, $profile, $bladeProfiler, $bladeRuntime, $observers, $i);
            }

            $runs = $this->finalizeRuns($runs, $observers);

            return new PageResult($route, $cold, $runs, queryBudget: $queryBudget, budgetsApply: $budgetsApply);
        } catch (PageTimedOut $timedOut) {
            // Named apart from the generic failure so the report can say a loop,
            // not "something went wrong". They are different problems.
            return PageResult::failed($route, $timedOut->getMessage());
        } catch (Throwable $throwable) {
            return PageResult::failed($route, Str::limit($throwable->getMessage(), 120));
        } finally {
            $this->capturingQueries = false;
            $profile->unsubscribe();
            $observers->unsubscribe();
            $this->observers = null;

            if ($bladeRuntime instanceof BladeRuntime) {
                $bladeRuntime->attachProfiler(null);
            }

            ExternalBladeBridge::detachTracer();
            SessionGuardHelper::reset($this->defaultGuard);
        }
    }

    /** Register the DB + outbound HTTP listeners ONCE per measurer to prevent quadratic listener leaks. */
    private function listenOnce(): void
    {
        if ($this->listening) {
            return;
        }

        $this->listening = true;

        Event::listen(RequestSending::class, function (RequestSending $event): void {
            $this->outbound->record($event->request->url());
        });

        DB::listen(function (QueryExecuted $query): void {
            if (! $this->capturingQueries) {
                return;
            }

            $location = $this->callSite();
            $this->records[] = [
                'sql' => $query->sql,
                'bindings' => QueryDigest::bindingKey($query->bindings),
                'ms' => (float) $query->time,
                'location' => $location,
            ];
            $this->observers?->recordQuery($query, $location);
        });
    }

    private function onceWarmup(MeasurableRequest $request, LivewireProfile $profile, BladeProfiler $bladeProfiler, ?BladeRuntime $bladeRuntime): float
    {
        $this->capturingQueries = false;
        [, $wallMs] = $this->executeWithOneRedirect($request, $profile, $bladeProfiler, $bladeRuntime, measureCpu: false);

        return $wallMs;
    }

    /**
     * Audit HTML and precompute gzip bytes ONLY on the median representative run,
     * and release duplicate raw HTML buffers on non-representative runs.
     *
     * @param  list<RequestMeasurement>  $runs
     * @return list<RequestMeasurement>
     */
    private function finalizeRuns(array $runs, MeasurementObservers $observers): array
    {
        if ($runs === []) {
            return [];
        }

        $indices = array_keys($runs);
        usort($indices, static fn (int $a, int $b): int => $runs[$a]->wallMs <=> $runs[$b]->wallMs);
        $medianIdx = $indices[intdiv(count($indices), 2)];

        /** @var array<string, bool> $htmlChecks */
        $htmlChecks = $this->auditHtml ? config()->array('page-performance.html_checks', []) : [];
        $explainPlans = $observers->explainAndClear($medianIdx);

        foreach ($runs as $idx => $run) {
            if ($idx === $medianIdx) {
                $audit = $this->auditHtml ? HtmlAuditor::audit($run->html, $htmlChecks) : null;
                $bundles = $this->auditHtml ? BundleBudgetAnalyzer::analyzeHtml($run->html) : [];
                $bundleData = ($bundles['js_files'] ?? 0) > 0 || ($bundles['css_files'] ?? 0) > 0 ? $bundles : [];
                $runs[$idx] = $run->finalizeRepresentative($audit, $run->compressedBytes(), $explainPlans, $bundleData);
            } else {
                $runs[$idx] = $run->withoutHtmlBody();
            }
        }

        return $runs;
    }

    private function once(MeasurableRequest $request, LivewireProfile $profile, BladeProfiler $bladeProfiler, ?BladeRuntime $bladeRuntime, MeasurementObservers $observers, int $runIndex): RequestMeasurement
    {
        $this->capturingQueries = true;
        $observers->beginRun(true);
        [$response, $wallMs, $cpuMs, $followed] = $this->executeWithOneRedirect($request, $profile, $bladeProfiler, $bladeRuntime, measureCpu: true);
        $this->capturingQueries = false;
        $observers->endRun($runIndex);

        $body = $response->getContent();
        $html = is_string($body) ? $body : '';

        return new RequestMeasurement(
            status: $response->getStatusCode(),
            wallMs: $wallMs,
            livewireMs: $profile->livewireMs(),
            queries: QueryDigest::of($this->records),
            snapshots: SnapshotReader::read($html),
            components: $profile->timings(),
            bytes: strlen($html),
            outbound: $this->outbound,
            cacheControl: (string) $response->headers->get('Cache-Control'),
            html: $html,
            followedTo: $followed,
            childMs: $profile->childMilliseconds(),
            htmlAudit: null,
            bladeProfile: $bladeProfiler->totalRenders() > 0 || $bladeProfiler->foldedCount() > 0
                ? $bladeProfiler->toArray()
                : [],
            cpuMs: $cpuMs,
            peakMemoryMb: memory_get_peak_usage(true) / 1_048_576,
            eloquentProfile: $observers->eloquentSnapshot(),
            cacheProfile: $observers->cacheSnapshot(),
        );
    }

    /**
     * @return array{0: Response, 1: float, 2: float, 3: string|null}
     */
    private function executeWithOneRedirect(
        MeasurableRequest $request,
        LivewireProfile $profile,
        BladeProfiler $bladeProfiler,
        ?BladeRuntime $bladeRuntime,
        bool $measureCpu,
    ): array {
        $path = $request->path;
        $followed = null;
        $this->listenOnce();
        $this->resetRunState($profile, $bladeProfiler, $bladeRuntime);

        $cpuBefore = $measureCpu ? self::processCpuMs() : 0.0;
        $started = hrtime(true);
        $response = $this->send($request);
        $wallMs = (hrtime(true) - $started) / 1e6;
        $cpuMs = $measureCpu ? max(0.0, self::processCpuMs() - $cpuBefore) : 0.0;
        $this->refuseOutbound();

        if ($response->isRedirection() && $request->method === 'GET') {
            $location = (string) $response->headers->get('Location');
            $next = parse_url($location, PHP_URL_PATH);

            if (is_string($next) && $next !== '' && $next !== $path) {
                $followed = $next;
                $this->resetRunState($profile, $bladeProfiler, $bladeRuntime);
                $cpuBefore = $measureCpu ? self::processCpuMs() : 0.0;
                $started = hrtime(true);
                $response = $this->send($request->withPath($next));
                $wallMs = (hrtime(true) - $started) / 1e6;
                $cpuMs = $measureCpu ? max(0.0, self::processCpuMs() - $cpuBefore) : 0.0;
                $this->refuseOutbound();
            }
        }

        return [$response, $wallMs, $cpuMs, $followed];
    }

    private function resetRunState(LivewireProfile $profile, BladeProfiler $bladeProfiler, ?BladeRuntime $bladeRuntime): void
    {
        $profile->reset();
        $bladeRuntime?->flushState();
        $bladeProfiler->reset();
        $this->observers?->beginRun($this->capturingQueries);
        $this->records = [];
        $this->outbound->reset();
        SessionGuardHelper::reset($this->defaultGuard);
    }

    private static function processCpuMs(): float
    {
        $ru = function_exists('getrusage') ? getrusage() : false;

        if (! is_array($ru)) {
            return 0.0;
        }

        $sec = (is_int($ru['ru_utime.tv_sec'] ?? null) ? $ru['ru_utime.tv_sec'] : 0)
            + (is_int($ru['ru_stime.tv_sec'] ?? null) ? $ru['ru_stime.tv_sec'] : 0);
        $usec = (is_int($ru['ru_utime.tv_usec'] ?? null) ? $ru['ru_utime.tv_usec'] : 0)
            + (is_int($ru['ru_stime.tv_usec'] ?? null) ? $ru['ru_stime.tv_usec'] : 0);

        return $sec * 1_000.0 + $usec / 1_000.0;
    }

    /**
     * A named request may not call out: its row fails, and the call never left.
     *
     * The sandbox turned on `Http::preventStrayRequests()`, so Laravel's client
     * threw before it sent and the kernel rendered a 500. That 500 alone would
     * read as a broken request; the row names the call instead.
     */
    private function refuseOutbound(): void
    {
        if ($this->sandbox instanceof RequestSandbox && $this->outbound->count() > 0) {
            throw new RuntimeException('outbound call refused: '.$this->outbound->summary());
        }
    }

    private function send(MeasurableRequest $request): Response
    {
        $watchdog = $this->watchdog ??= new Watchdog;
        $watchdog->arm();

        try {
            $response = $this->sandbox instanceof RequestSandbox
                ? $this->sandbox->isolate(fn (): Response => $this->handle($request))
                : $this->handle($request);
        } finally {
            $watchdog->disarm();
        }

        // Read AFTER the kernel returns. The kernel catches the thrown
        // PageTimedOut and renders a 500, so the exception alone would surface
        // as an ordinary error row that says nothing about time.
        throw_if($watchdog->fired(), new PageTimedOut($watchdog->seconds()));

        return $response;
    }

    private function handle(MeasurableRequest $measurable): Response
    {
        // A page has no header and no body: the same request as before.
        $request = Request::create($measurable->path, $measurable->method, server: $measurable->server(), content: $measurable->content());

        if ($this->actingAs instanceof Authenticatable) {
            SessionGuardHelper::authenticate($request, $this->actingAs);
        }

        return resolve(Kernel::class)->handle($request);
    }

    /**
     * The first frame in this application, so a finding names a file to open.
     *
     * Vendor frames are skipped because "it happened inside Eloquent" is true of
     * every query and tells nobody anything.
     */
    private function callSite(): ?string
    {
        $prefix = $this->basePathPrefix ??= base_path().'/';

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            $file = $frame['file'] ?? null;
            if (! is_string($file)) {
                continue;
            }
            if (str_contains($file, '/vendor/')) {
                continue;
            }
            if (str_contains($file, '/Performance/')) {
                continue;
            }

            return str_replace($prefix, '', $file).':'.($frame['line'] ?? 0);
        }

        return null;
    }
}

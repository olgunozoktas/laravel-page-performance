<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Blade\BladeProfiler;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\ExternalBladeBridge;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Requests one page several times and reports what it costs.
 *
 * WARM FIRST, ALWAYS. The first request handled in a PHP process resolves
 * singletons, reads the schema and primes the permission cache. Measured here:
 * about 90 ms, on whichever page happens to go first. `/` read 150 ms first and
 * 42 ms on its third run. A sweep without a warmup ranks pages by visit order
 * and presents it as a ranking by cost.
 *
 * ONE REDIRECT IS FOLLOWED. `/dashboard` answers 302 to a workspace-scoped URL,
 * and the page worth measuring is the one after the hop. More than one hop is
 * not followed: a chain is a finding of its own, not something to measure past.
 *
 * A PAGE NEVER WRITES. `perf:pages` sends GET only, and both commands refuse to
 * run in production. A named request of `perf:requests` may write: it runs
 * only with a {@see RequestSandbox}, which rolls each run back and refuses each
 * outbound call. The query log records SHAPES and a location; bindings are hashed by
 * {@see QueryDigest} before anything is kept, because a binding is a payer's
 * name or email and this output reaches a report file and a terminal.
 */
/*
 * NOT `readonly`, and Rector will try to make it so again.
 *
 * It holds a mutable query buffer on purpose — see `listenOnce()`. A readonly
 * class cannot, which is how the buffer came to be a fresh closure capture per
 * request and how the whole command came to die of memory exhaustion.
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

    private OutboundCalls $outbound;

    public function __construct(
        private int $warmup = 1,
        private int $iterations = 5,
        private ?Authenticatable $actingAs = null,
        private ?Watchdog $watchdog = null,
        private ?RequestSandbox $sandbox = null,
        private ?string $host = null,
        private bool $auditHtml = true,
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

        $profile = new LivewireProfile;
        $profile->subscribe();

        $bladeProfiler = new BladeProfiler;
        $bladeRuntime = app()->bound(BladeRuntime::class) ? app(BladeRuntime::class) : null;

        if ($bladeRuntime instanceof BladeRuntime) {
            $bladeRuntime->attachProfiler($bladeProfiler);
        }

        ExternalBladeBridge::attachProfiler($bladeProfiler);

        try {
            $cold = 0.0;

            for ($i = 0; $i < max(1, $this->warmup); $i++) {
                $warm = $this->once($request, $profile, $bladeProfiler, $bladeRuntime);
                $cold = $i === 0 ? $warm->wallMs : $cold;
            }

            $runs = [];

            for ($i = 0; $i < max(1, $this->iterations); $i++) {
                $runs[] = $this->once($request, $profile, $bladeProfiler, $bladeRuntime);
            }

            return new PageResult($route, $cold, $runs, queryBudget: $queryBudget, budgetsApply: $budgetsApply);
        } catch (PageTimedOut $timedOut) {
            // Named apart from the generic failure so the report can say a loop,
            // not "something went wrong". They are different problems.
            return PageResult::failed($route, $timedOut->getMessage());
        } catch (Throwable $throwable) {
            return PageResult::failed($route, Str::limit($throwable->getMessage(), 120));
        } finally {
            $profile->unsubscribe();

            if ($bladeRuntime instanceof BladeRuntime) {
                $bladeRuntime->attachProfiler(null);
            }

            ExternalBladeBridge::detachTracer();
        }
    }

    /**
     * Register the query listener EXACTLY ONCE per measurer.
     *
     * `DB::listen()` has no counterpart that removes a listener. Registering
     * one per request looked harmless and was not: a full sweep is 26 pages by
     * 6 runs, so the process finished with 156 live listeners, every one still
     * appending to the array its own closure had captured. Growth is quadratic
     * in queries, and the bare `perf:pages` died with
     * `Allowed memory size of 134217728 bytes exhausted` while printing NOTHING
     * and exiting 255 — a PHP memory fatal cannot be caught, so the only fix is
     * not to reach it.
     *
     * One listener, one buffer, cleared per run.
     */
    private function listenOnce(): void
    {
        if ($this->listening) {
            return;
        }

        $this->listening = true;

        /*
         * Outbound HTTP, on the same once-only terms and for the same reason.
         *
         * This is the costliest thing a render can do: a query is as slow as
         * your database, a third party's API is as slow as somebody else's
         * afternoon. Only Laravel's own client is visible here — a raw curl
         * handle or a vendor SDK with its own Guzzle goes unseen, so the label
         * firing is proof and its silence is not.
         */
        Event::listen(RequestSending::class, function (RequestSending $event): void {
            $this->outbound->record($event->request->url());
        });

        DB::listen(function (QueryExecuted $query): void {
            $this->records[] = [
                'sql' => $query->sql,
                'bindings' => QueryDigest::bindingKey($query->bindings),
                'ms' => (float) $query->time,
                'location' => $this->callSite(),
            ];
        });
    }

    private function once(MeasurableRequest $request, LivewireProfile $profile, BladeProfiler $bladeProfiler, ?BladeRuntime $bladeRuntime): RequestMeasurement
    {
        $path = $request->path;
        $followed = null;
        $profile->reset();
        $bladeRuntime?->flushState();
        $bladeProfiler->reset();
        $this->listenOnce();
        $this->records = [];
        $this->outbound->reset();

        $cpuBefore = self::processCpuMs();
        $started = hrtime(true);
        $response = $this->send($request);
        $wallMs = (hrtime(true) - $started) / 1e6;
        $cpuMs = max(0.0, self::processCpuMs() - $cpuBefore);
        $this->refuseOutbound();

        // One hop only — see the class docblock. A write is not followed: its
        // redirect is the answer, and the next page is a GET of its own.
        if ($response->isRedirection() && $request->method === 'GET') {
            $location = (string) $response->headers->get('Location');
            $next = parse_url($location, PHP_URL_PATH);

            if (is_string($next) && $next !== '' && $next !== $path) {
                $followed = $next;
                // Outbound was missing from this reset, so a vendor call made
                // by the REDIRECTING request was attributed to the target page.
                // `vendor-bound` is a defect label that claims to be proof, and
                // after a hop it was not.
                $this->outbound->reset();
                $this->records = [];
                $profile->reset();
                $bladeRuntime?->flushState();
                $bladeProfiler->reset();
                $cpuBefore = self::processCpuMs();
                $started = hrtime(true);
                $response = $this->send($request->withPath($next));
                $wallMs = (hrtime(true) - $started) / 1e6;
                $cpuMs = max(0.0, self::processCpuMs() - $cpuBefore);
                $this->refuseOutbound();
            }
        }

        $body = $response->getContent();
        $html = is_string($body) ? $body : '';

        /** @var array<string, bool> $htmlChecks */
        $htmlChecks = config()->array('page-performance.html_checks', []);
        $htmlAudit = $this->auditHtml ? HtmlAuditor::audit($html, $htmlChecks) : null;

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
            // Named so a row cannot silently report another URL's numbers.
            followedTo: $followed,
            childMs: $profile->childMilliseconds(),
            htmlAudit: $htmlAudit,
            bladeProfile: $bladeProfiler->totalRenders() > 0 || $bladeProfiler->foldedCount() > 0
                ? $bladeProfiler->toArray()
                : [],
            cpuMs: $cpuMs,
            peakMemoryMb: memory_get_peak_usage(true) / 1_048_576,
        );
    }

    private static function processCpuMs(): float
    {
        if (! function_exists('getrusage')) {
            return 0.0;
        }

        $ru = getrusage();

        if (! is_array($ru)) {
            return 0.0;
        }

        $uSec = is_int($ru['ru_utime.tv_sec'] ?? null) ? $ru['ru_utime.tv_sec'] : 0;
        $uUsec = is_int($ru['ru_utime.tv_usec'] ?? null) ? $ru['ru_utime.tv_usec'] : 0;
        $sSec = is_int($ru['ru_stime.tv_sec'] ?? null) ? $ru['ru_stime.tv_sec'] : 0;
        $sUsec = is_int($ru['ru_stime.tv_usec'] ?? null) ? $ru['ru_stime.tv_usec'] : 0;

        return ($uSec + $sSec) * 1_000.0 + ($uUsec + $sUsec) / 1_000.0;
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
            Auth::guard('web')->setUser($this->actingAs);

            $session = resolve(SessionManager::class)->driver();

            // The manager types its driver as mixed. A request without a real
            // session simply measures the guest page, which is a wrong answer
            // rather than a missing one, so this refuses instead.
            throw_unless($session instanceof Session, RuntimeException::class, 'The session driver is not a session, so an authenticated page cannot be measured.');

            $session->setId(Str::random(40));
            $session->start();
            $session->put(Auth::getName(), $this->actingAs->getAuthIdentifier());
            $request->setLaravelSession($session);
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

            return str_replace(base_path().'/', '', $file).':'.($frame['line'] ?? 0);
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Trace;

use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\ExternalBladeBridge;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Local/debug HTTP middleware that records unified Blade + SQL + memory traces
 * and optionally injects the floating debug card on HTML responses.
 *
 * Never registered unless debug tracing is explicitly enabled, and refuses to
 * run in production unless `page-performance.trace.allow_in_production` is true.
 */
final class TraceMiddleware
{
    public static function register(): void
    {
        Route::get('/_perf/trace', static function (Request $request): JsonResponse {
            /** @var TraceStore $store */
            $store = app(TraceStore::class);
            $id = $request->query('id');
            $trace = is_string($id) && $id !== '' ? $store->get($id) : $store->latest();

            return response()->json($trace ?? ['entries' => [], 'components' => [], 'url' => null]);
        })->middleware('web');

        Route::get('/_perf/traces', static function (): JsonResponse {
            /** @var TraceStore $store */
            $store = app(TraceStore::class);

            return response()->json($store->list());
        })->middleware('web');

        Route::get('/_perf/profiler', static function (): Response {
            $html = ProfilerHtmlRenderer::renderProfilerPage();

            return response($html)->header('Content-Type', 'text/html; charset=UTF-8');
        })->middleware('web');

        DB::listen(static function (QueryExecuted $query): void {
            if (! app()->resolved(TraceRecorder::class)) {
                return;
            }

            /** @var TraceRecorder $recorder */
            $recorder = app(TraceRecorder::class);

            if ($recorder->isActive()) {
                $recorder->recordQuery($query->sql, (float) $query->time);
            }
        });

        /** @var Kernel $kernel */
        $kernel = app(Kernel::class);

        if (method_exists($kernel, 'pushMiddleware')) {
            $kernel->pushMiddleware(self::class);
        }
    }

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $url = '/'.ltrim($request->path(), '/');

        if (str_starts_with($url, '/_perf/')) {
            /** @var SymfonyResponse $passthrough */
            $passthrough = $next($request);

            return $passthrough;
        }

        /** @var TraceRecorder $recorder */
        $recorder = app(TraceRecorder::class);

        if ($recorder->isActive()) {
            /** @var SymfonyResponse $nested */
            $nested = $next($request);

            return $nested;
        }

        /** @var BladeRuntime $runtime */
        $runtime = app(BladeRuntime::class);
        /** @var TraceStore $store */
        $store = app(TraceStore::class);
        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);

        $recorder->startRequest($url, $request->method());
        $runtime->attachTraceRecorder($recorder);
        ExternalBladeBridge::attachTracer($recorder);

        try {
            /** @var SymfonyResponse $response */
            $response = $next($request);
        } finally {
            $recorder->stopRequest();
            $runtime->attachTraceRecorder(null);
            ExternalBladeBridge::detachTracer();
        }

        if ($this->shouldSkipResponse($request, $response)) {
            return $response;
        }

        $content = $response->getContent();
        $rawHtml = is_string($content) ? $content : '';
        $rawBytes = strlen($rawHtml);
        $compressed = $rawBytes > 0 ? gzencode($rawHtml, 6) : '';
        $gzipBytes = is_string($compressed) ? strlen($compressed) : 0;

        $trace = $recorder->finalize($rawBytes, $gzipBytes, $compiler->isEnabled());

        if ($recorder->hasEntries()) {
            $traceId = $store->store($trace);

            if (config()->boolean('page-performance.trace.inject_widget', true)) {
                $this->injectWidget($response, $rawHtml, $trace, $traceId);
            }
        }

        return $response;
    }

    private function shouldSkipResponse(Request $request, SymfonyResponse $response): bool
    {
        if ($response->getStatusCode() !== 200) {
            return true;
        }

        if ($response instanceof JsonResponse) {
            return true;
        }

        if (
            $request->isXmlHttpRequest()
            || $request->headers->has('X-Livewire')
            || ($request->headers->has('Hx-Request') && $request->headers->has('Hx-Target'))
        ) {
            return true;
        }

        $contentType = (string) $response->headers->get('Content-Type', 'text/html');

        return ! str_contains(strtolower($contentType), 'html');
    }

    /**
     * @param  array<string, mixed>  $trace
     */
    private function injectWidget(SymfonyResponse $response, string $content, array $trace, string $traceId): void
    {
        $widget = ProfilerHtmlRenderer::renderWidget($trace, $traceId);
        $pos = strripos($content, '</body>');

        $updated = $pos !== false
            ? substr($content, 0, $pos).$widget.substr($content, $pos)
            : $content.$widget;

        $original = $response instanceof Response ? $response->getOriginalContent() : null;

        $response->setContent($updated);
        $response->headers->remove('Content-Length');

        if ($response instanceof Response && $original !== null) {
            $response->original = $original;
        }
    }
}

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\PagePerformance;
use Olgun\PagePerformance\Trace\ProfilerHtmlRenderer;
use Olgun\PagePerformance\Trace\TraceMiddleware;
use Olgun\PagePerformance\Trace\TraceRecorder;
use Olgun\PagePerformance\Trace\TraceStore;

beforeEach(function (): void {
    Artisan::call('view:clear');
    $this->compDir = storage_path('framework/testing-trace-comp-'.uniqid());
    $this->traceDir = storage_path('framework/testing-trace-store-'.uniqid());
    File::ensureDirectoryExists($this->compDir);
    File::ensureDirectoryExists($this->traceDir);

    Blade::anonymousComponentPath($this->compDir, 'trc');
    config()->set('page-performance.trace.path', $this->traceDir);
    app()->singleton(TraceStore::class, fn (): TraceStore => new TraceStore($this->traceDir));

    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::flushState();
});

afterEach(function (): void {
    PagePerformance::optimize()->clear();
    PagePerformance::flushState();
    BladeRuntime::clearInstance();

    if (is_dir($this->compDir)) {
        File::deleteDirectory($this->compDir);
    }

    if (is_dir($this->traceDir)) {
        File::deleteDirectory($this->traceDir);
    }
});

it('records hierarchical component spans with self-time, SQL duplicates, memory, and recommendations', function (): void {
    $recorder = new TraceRecorder;
    $recorder->startRequest('/catalog', 'GET');

    $recorder->startSpan('x-layout', 'compiled', 'resources/views/components/layout.blade.php');
    usleep(1000);
    for ($i = 0; $i < 12; $i++) {
        $recorder->startSpan('x-badge', 'compiled', 'resources/views/components/badge.blade.php');
        usleep(100);
        $recorder->stopSpan();
    }
    $recorder->stopSpan();

    $recorder->recordQuery('select * from products where id = 1', 1.2);
    $recorder->recordQuery('select * from products where id = 2', 1.4);
    $recorder->recordQuery('select * from categories', 0.8);

    $trace = $recorder->finalize(responseBytes: 180_000, gzipBytes: 24_000, optimizerEnabled: true);

    expect($trace['url'])->toBe('/catalog')
        ->and($trace['mode'])->toBe('optimized')
        ->and($trace['total_components'])->toBe(13)
        ->and($trace['sql_count'])->toBe(3)
        ->and($trace['sql_duplicates'])->toBe(1)
        ->and($trace['peak_memory_mb'])->toBeGreaterThan(0.0)
        ->and($trace['entries'][0]['name'])->toBe('x-layout')
        ->and($trace['entries'][0]['depth'])->toBe(0)
        ->and($trace['entries'][0]['children'])->toBe(12)
        ->and($trace['entries'][1]['depth'])->toBe(1)
        ->and($trace['entries'][0]['self_time'])->toBeLessThan($trace['entries'][0]['duration'])
        ->and($trace['recommendations'])->not->toBeEmpty()
        ->and(implode(' ', $trace['recommendations']))->toContain('x-badge')
        ->and(implode(' ', $trace['recommendations']))->toContain('duplicate SQL')
        ->and(implode(' ', $trace['recommendations']))->toContain('minifyWhitespace');
});

it('stores, lists, retrieves, clears traces and rejects path traversal trace IDs', function (): void {
    $store = new TraceStore($this->traceDir, maxFiles: 5, ttlHours: 24);

    $id1 = $store->store(['url' => '/first', 'render_ms' => 2.5, 'sql_count' => 1]);
    usleep(2000);
    $id2 = $store->store(['url' => '/second', 'render_ms' => 4.2, 'sql_count' => 3]);

    expect(TraceStore::isValidId($id1))->toBeTrue()
        ->and(TraceStore::isValidId('../../etc/passwd'))->toBeFalse()
        ->and(TraceStore::isValidId('../secret'))->toBeFalse()
        ->and(TraceStore::isValidId('foo/bar'))->toBeFalse()
        ->and($store->get('../../etc/passwd'))->toBeNull()
        ->and($store->get($id1)['url'] ?? null)->toBe('/first')
        ->and($store->latest()['id'] ?? null)->toBe($id2)
        ->and(array_column($store->list(10), 'id'))->toBe([$id2, $id1]);

    expect($store->clear())->toBe(2)
        ->and($store->list())->toBe([]);
});

it('traces live HTTP requests, injects debug card, serves profiler UI, and runs trace artisan commands', function (): void {
    File::put($this->compDir.'/card.blade.php', '<div class="card">{{ $slot }}</div>');
    File::put($this->compDir.'/chip.blade.php', '<span class="chip">{{ $slot }}</span>');

    PagePerformance::optimize()
        ->in($this->compDir)
        ->in($this->compDir.'/chip.blade.php', memo: true)
        ->debug(true);

    TraceMiddleware::register();

    Route::get('/trace-demo', function () {
        DB::select('select 1 as ok');
        $html = Blade::render(
            '<html><body><x-trc::card><x-trc::chip>One</x-trc::chip><x-trc::chip>One</x-trc::chip></x-trc::card></body></html>',
        );

        return response($html)->header('Content-Type', 'text/html');
    });

    $response = $this->get('/trace-demo');
    $response->assertOk();
    expect($response->getContent())->toContain('pp-dbg')
        ->and($response->getContent())->toContain('/_perf/profiler?id=');

    /** @var TraceStore $store */
    $store = app(TraceStore::class);
    $latest = $store->latest();

    expect($latest)->not->toBeNull()
        ->and($latest['url'])->toBe('/trace-demo')
        ->and($latest['total_components'])->toBe(3)
        ->and($latest['sql_count'])->toBeGreaterThanOrEqual(1)
        ->and($latest['strategies']['compiled'])->toBe(1)
        ->and($latest['strategies']['memoized'])->toBe(2);

    // Profiler JSON and HTML endpoints.
    $this->get('/_perf/traces')->assertOk()->assertJsonFragment(['url' => '/trace-demo']);
    $this->get('/_perf/trace?id='.$latest['id'])->assertOk()->assertJsonFragment(['url' => '/trace-demo']);
    $this->get('/_perf/trace?id=../../etc/passwd')->assertOk()->assertJsonFragment(['url' => null]);
    $this->get('/_perf/profiler')->assertOk()->assertSee('Component Flame Chart');

    // Artisan trace commands: list, show (default latest + --tree + --json), clear.
    $this->artisan('perf:trace:list')
        ->assertSuccessful()
        ->expectsOutputToContain('/trace-demo');

    $this->artisan('perf:trace:show', ['--tree' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Flame Tree:')
        ->expectsOutputToContain('trc::card')
        ->expectsOutputToContain('trc::chip');

    $this->artisan('perf:trace:show', ['id' => 'NONEXISTENT123'])
        ->assertFailed();

    $this->artisan('perf:trace:clear')
        ->assertSuccessful()
        ->expectsOutputToContain('Cleared 1 recorded trace');

    expect($store->latest())->toBeNull();
});

it('includes CSP nonce attributes when rendering debug widget and profiler HTML', function (): void {
    $widget = ProfilerHtmlRenderer::renderWidget([
        'mode' => 'optimized',
        'render_ms' => 1.25,
        'request_ms' => 4.5,
        'sql_count' => 2,
        'sql_duplicates' => 0,
        'sql_ms' => 0.9,
        'peak_memory_mb' => 24.0,
        'response_bytes' => 12_288,
        'components' => [],
    ], 'TESTULID01', 'abc-nonce');

    $profiler = ProfilerHtmlRenderer::renderProfilerPage('abc-nonce');

    expect($widget)->toContain('<style nonce="abc-nonce">')
        ->and($widget)->toContain('<script nonce="abc-nonce">')
        ->and($profiler)->toContain('<style nonce="abc-nonce">')
        ->and($profiler)->toContain('<script nonce="abc-nonce">');
});

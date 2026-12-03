<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Olgun\PagePerformance\Audit\AssetSizeCache;
use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeProfiler;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Cache\CacheProfiler;
use Olgun\PagePerformance\Eloquent\EloquentProfiler;
use Olgun\PagePerformance\Http\Middleware\AddPerformanceHints;
use Olgun\PagePerformance\MeasurementObservers;
use Olgun\PagePerformance\PagePerformance;

beforeEach(function (): void {
    $this->fixtureDir = storage_path('framework/testing-hints-'.uniqid());
    File::ensureDirectoryExists($this->fixtureDir);
});

afterEach(function (): void {
    AddPerformanceHints::flushState();
    AssetSizeCache::flush();
    config()->set('page-performance.auto_early_hints', false);
    PagePerformance::optimize()->clear();
    PagePerformance::flushState();
    app(BladeCompiler::class)->resetCaches();
    app(BladeRuntime::class)->clearCompiledPaths();
    app(BladeRuntime::class)->attachProfiler(null);
    File::deleteDirectory($this->fixtureDir);
});

function hintsPage(string $hero): string
{
    return '<!doctype html><html><head></head><body><img src="'.$hero.'" fetchpriority="high" alt="Hero"></body></html>';
}

function publicCacheFor(Request $request, ?Response $response = null): string
{
    $response ??= new Response('<html><body>Public page</body></html>', 200);
    $out = (new AddPerformanceHints)->handle($request, static fn (): Response => $response, 60);

    return (string) $out->headers->get('Cache-Control');
}

it('keys auto Early Hints by host and path, so two hosts never share one Link header', function (): void {
    config()->set('page-performance.auto_early_hints', true);
    $mw = new AddPerformanceHints;

    $a = $mw->handle(Request::create('http://a.test/landing'), static fn (): Response => new Response(hintsPage('/a-hero.webp')));
    $b = $mw->handle(Request::create('http://b.test/landing'), static fn (): Response => new Response(hintsPage('/b-hero.webp')));
    $aAgain = $mw->handle(Request::create('http://a.test/landing'), static fn (): Response => new Response(hintsPage('/other.webp')));

    expect((string) $a->headers->get('Link'))->toContain('</a-hero.webp>')
        ->and((string) $b->headers->get('Link'))->toContain('</b-hero.webp>')
        ->and((string) $b->headers->get('Link'))->not->toContain('a-hero')
        ->and((string) $aAgain->headers->get('Link'))->toContain('</a-hero.webp>');
});

it('applies the public cache to an anonymous page that set no policy of its own', function (): void {
    expect(publicCacheFor(Request::create('/about')))->toContain('public')
        ->toContain('max-age=60');
});

it('keeps an explicit private, no-store or no-cache policy that the app set', function (string $policy): void {
    $response = new Response('<html><body>Account</body></html>', 200);
    $response->headers->set('Cache-Control', $policy);

    $header = publicCacheFor(Request::create('/account'), $response);

    expect($header)->not->toContain('public')
        ->and($header)->toContain(explode(',', $policy)[0]);
})->with(['no-store', 'private, max-age=30', 'no-cache, must-revalidate', 'no-cache']);

it('keeps a bare no-cache that the app set, by its raw directives, not the computed header', function (): void {
    $response = new Response('<html><body>Feed</body></html>', 200);
    $response->headers->set('Cache-Control', 'no-cache');

    expect((string) $response->headers->get('Cache-Control'))->toBe('no-cache, private')
        ->and(publicCacheFor(Request::create('/feed'), $response))->toBe('no-cache, private');
});

it('still public-caches a page whose only cache header is Symfony\'s Last-Modified default', function (): void {
    $response = new Response('<html><body>Docs</body></html>', 200);
    $response->setLastModified(new DateTimeImmutable('2026-01-01 00:00:00'));

    expect(publicCacheFor(Request::create('/docs'), $response))->toContain('public')
        ->toContain('max-age=60');
});

it('falls back to the computed header when Symfony keeps no raw directives', function (): void {
    (new ReflectionProperty(AddPerformanceHints::class, 'rawCacheControlReader'))->setValue(null, false);

    $bare = new Response('<html><body>Feed</body></html>', 200);
    $bare->headers->set('Cache-Control', 'no-cache');
    $noStore = new Response('<html><body>Account</body></html>', 200);
    $noStore->headers->set('Cache-Control', 'no-store');

    expect(publicCacheFor(Request::create('/feed'), $bare))->toContain('public')
        ->and(publicCacheFor(Request::create('/account'), $noStore))->not->toContain('public')
        ->and(publicCacheFor(Request::create('/about')))->toContain('public');
});

it('never public-caches a request with an Authorization header', function (): void {
    $request = Request::create('/api-page', server: ['HTTP_AUTHORIZATION' => 'Bearer token']);

    expect(publicCacheFor($request))->not->toContain('public');
});

it('never public-caches a request whose session holds a login key', function (): void {
    $request = Request::create('/dashboard');
    $session = new Store('member', new ArraySessionHandler(10));
    $session->put('login_web_'.sha1('guard'), 7);
    $request->setLaravelSession($session);

    expect(publicCacheFor($request))->not->toContain('public');

    $guest = Request::create('/dashboard');
    $guest->setLaravelSession(new Store('guest', new ArraySessionHandler(10)));
    $guest->session()->put('url.intended', '/x');

    expect(publicCacheFor($guest))->toContain('public');
});

it('keeps one set of cache and hydration listeners across many sweep targets', function (): void {
    $cacheBefore = count(Event::getListeners(CacheHit::class));
    $hydrateBefore = count(Event::getListeners('eloquent.retrieved: App\\Models\\User'));

    for ($i = 0; $i < 5; $i++) {
        $observers = new MeasurementObservers;
        $observers->subscribe();
        $observers->unsubscribe();
    }

    expect(count(Event::getListeners(CacheHit::class)) - $cacheBefore)->toBe(1)
        ->and(count(Event::getListeners('eloquent.retrieved: App\\Models\\User')) - $hydrateBefore)->toBe(1);
});

it('sends cache events only to the profiler that is subscribed now', function (): void {
    config()->set('cache.default', 'array');
    Cache::put('settings', 'value');

    $old = new CacheProfiler;
    $old->subscribe();
    $old->startCapture();
    $old->unsubscribe();

    $current = new CacheProfiler;
    $current->subscribe();
    $current->startCapture();

    Cache::get('settings');

    expect($current->toArray()['hits'])->toBe(1)
        ->and($old->toArray()['hits'])->toBe(0);

    $current->unsubscribe();
    Cache::get('settings');

    expect($current->toArray()['hits'])->toBe(1);
});

it('sends hydration events only to the Eloquent profiler that is subscribed now', function (): void {
    $model = new class extends Model {};

    $old = new EloquentProfiler;
    $old->subscribe();
    $old->startCapture();
    $old->unsubscribe();

    $current = new EloquentProfiler;
    $current->subscribe();
    $current->startCapture();

    Event::dispatch('eloquent.retrieved: '.$model::class, [$model]);
    Event::dispatch('eloquent.retrieved: '.$model::class, [$model]);

    expect($current->totalHydrated())->toBe(2)
        ->and($old->totalHydrated())->toBe(0);

    $current->unsubscribe();
});

it('gives events to the newest subscriber, and an older profiler cannot detach it', function (): void {
    config()->set('cache.default', 'array');
    Cache::put('settings', 'value');
    $model = new class extends Model {};

    $oldCache = new CacheProfiler;
    $oldCache->subscribe();
    $oldCache->startCapture();
    $oldEloquent = new EloquentProfiler;
    $oldEloquent->subscribe();
    $oldEloquent->startCapture();

    $newCache = new CacheProfiler;
    $newCache->subscribe();
    $newCache->startCapture();
    $newEloquent = new EloquentProfiler;
    $newEloquent->subscribe();
    $newEloquent->startCapture();

    Cache::get('settings');
    Event::dispatch('eloquent.retrieved: '.$model::class, [$model]);

    $oldCache->unsubscribe();
    $oldEloquent->unsubscribe();

    Cache::get('settings');
    Event::dispatch('eloquent.retrieved: '.$model::class, [$model]);

    expect($newCache->toArray()['hits'])->toBe(2)
        ->and($oldCache->toArray()['hits'])->toBe(0)
        ->and($newEloquent->totalHydrated())->toBe(2)
        ->and($oldEloquent->totalHydrated())->toBe(0);

    $newCache->unsubscribe();
    $newEloquent->unsubscribe();
});

it('measures a shared asset once per sweep and again after a rebuild', function (): void {
    $path = $this->fixtureDir.'/app.js';
    File::put($path, str_repeat('a', 4_000));
    touch($path, 1_700_000_000);
    $first = AssetSizeCache::measure((string) realpath($path));

    // Same size and same mtime: the memo answers, so the new (incompressible) bytes are not read.
    File::put($path, random_bytes(4_000));
    touch($path, 1_700_000_000);
    clearstatcache();
    $cached = AssetSizeCache::measure((string) realpath($path));

    // A rebuild changes the mtime: the file is measured again.
    touch($path, 1_700_000_100);
    clearstatcache();
    $rebuilt = AssetSizeCache::measure((string) realpath($path));

    expect($first)->not->toBeNull()
        ->and($cached)->toBe($first)
        ->and($rebuilt['gzip'] ?? 0)->toBeGreaterThan(3_000)
        ->and($first['gzip'] ?? PHP_INT_MAX)->toBeLessThan(200);
});

it('serves static memo hits with one lookup and still records hits for an attached profiler', function (): void {
    File::put($this->fixtureDir.'/badge.blade.php', <<<'BLADE'
@perf(memo: true)
@props(['label' => 'none'])
<b class="badge">{{ $label }}</b>
BLADE);
    Blade::anonymousComponentPath($this->fixtureDir, 'hm');
    PagePerformance::optimize()->in($this->fixtureDir);

    $compiled = Blade::compileString('<x-hm::badge label="New" />');

    expect($compiled)->toContain('$__perfRt->observing ? $__perfRt->memoFetch(')
        ->and($compiled)->not->toContain('isset($__perfRt->memoStore->entries[');

    $plain = Blade::render('@for ($i = 0; $i < 3; $i++)<x-hm::badge label="New" />@endfor');

    $profiler = new BladeProfiler;
    app(BladeRuntime::class)->attachProfiler($profiler);
    $observed = Blade::render('@for ($i = 0; $i < 3; $i++)<x-hm::badge label="New" />@endfor');

    expect($plain)->toBe(str_repeat('<b class="badge">New</b>', 3))
        ->and($observed)->toBe($plain)
        ->and($profiler->memoHitCount())->toBeGreaterThanOrEqual(2);

    // Without a profiler, a hit comes straight from the store: a marker put there is what renders.
    app(BladeRuntime::class)->attachProfiler(null);
    $store = app(BladeRuntime::class)->memoStore;
    expect($store->entries)->not->toBeEmpty();
    foreach (array_keys($store->entries) as $key) {
        $store->entries[$key] = '<i>from-store</i>';
    }

    expect(Blade::render('<x-hm::badge label="New" />'))->toBe('<i>from-store</i>');
});

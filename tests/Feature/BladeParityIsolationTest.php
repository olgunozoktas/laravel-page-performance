<?php

declare(strict_types=1);

use Illuminate\Foundation\Events\Terminating;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\PagePerformance;

if (! class_exists('ParityIsoHeadCollector')) {
    final class ParityIsoHeadCollector
    {
        /** @var list<string> */
        private array $blocks = [];

        public function push(string $jsonLd): void
        {
            $this->blocks[] = $jsonLd;
        }

        public function render(): string
        {
            return implode("\n", $this->blocks);
        }
    }
}

if (! class_exists('ParityIsoHeadFacade')) {
    final class ParityIsoHeadFacade extends Facade
    {
        protected static function getFacadeAccessor(): string
        {
            return 'parity.iso.head';
        }
    }
}

if (! class_exists('ParityIsoScopedCollector')) {
    final class ParityIsoScopedCollector
    {
        /** @var list<string> */
        private array $tags = [];

        public function add(string $tag): void
        {
            $this->tags[] = $tag;
        }

        public function render(): string
        {
            return implode(',', $this->tags);
        }
    }
}

if (! class_exists('ParityIsoBootRegistry')) {
    final class ParityIsoBootRegistry
    {
        /** @var list<string> */
        public array $items = [];

        public function register(string $item): void
        {
            $this->items[] = $item;
        }
    }
}

if (! class_exists('ParityIsoStaticBag')) {
    final class ParityIsoStaticBag
    {
        /** @var list<string> */
        public static array $entries = [];

        public static function reset(): void
        {
            self::$entries = [];
        }
    }
}

beforeEach(function (): void {
    Artisan::call('view:clear');
    $this->compDir = storage_path('framework/testing-parity-iso-'.uniqid());
    $this->pageDir = $this->compDir.'/pages';
    File::ensureDirectoryExists($this->pageDir);
    Blade::anonymousComponentPath($this->compDir, 'iso');
    view()->addNamespace('isopage', $this->pageDir);
    PagePerformance::optimize()->clear();
    PagePerformance::optimize()->in($this->compDir);
    PagePerformance::enable();
    PagePerformance::strictFold(false);
    PagePerformance::flushState();
    ParityIsoStaticBag::reset();
    config()->set('page-performance.parity_reset', []);
});

afterEach(function (): void {
    PagePerformance::optimize()->clear();
    PagePerformance::strictFold(false);
    PagePerformance::flushState();
    BladeRuntime::clearInstance();
    ParityIsoStaticBag::reset();
    config()->set('page-performance.parity_reset', []);

    if (is_dir($this->compDir)) {
        File::deleteDirectory($this->compDir);
    }
});

it('passes perf:blade-parity when a page body pushes JSON-LD blocks into a singleton collector printed by the layout @head directive', function (): void {
    app()->singleton(ParityIsoHeadCollector::class, static fn (): ParityIsoHeadCollector => new ParityIsoHeadCollector);
    app()->alias(ParityIsoHeadCollector::class, 'parity.iso.head');
    Facade::clearResolvedInstance(ParityIsoHeadCollector::class);
    Facade::clearResolvedInstance('parity.iso.head');

    Blade::directive('isoHead', static fn (): string => '<?php echo \\ParityIsoHeadFacade::render(); ?>');

    File::put($this->compDir.'/shell.blade.php', <<<'BLADE'
@props(['title' => 'Site'])
<!doctype html>
<html>
<head>
<title>{{ $title }}</title>
@isoHead
</head>
<body>{{ $slot }}</body>
</html>
BLADE);

    File::put($this->compDir.'/tag.blade.php', <<<'BLADE'
@props(['label' => ''])
<span {{ $attributes->merge(['class' => 'tag']) }}>{{ $label }}</span>
BLADE);

    File::put($this->pageDir.'/blog.blade.php', <<<'BLADE'
<x-iso::shell title="Blog">
    @php
        \ParityIsoHeadFacade::push('<script type="application/ld+json">{"@type":"Blog"}</script>');
        \ParityIsoHeadFacade::push('<script type="application/ld+json">{"@type":"ItemList"}</script>');
        \ParityIsoHeadFacade::push('<script type="application/ld+json">{"@type":"BreadcrumbList"}</script>');
    @endphp
    <main>
        <x-iso::tag label="Articles" class="accent" />
    </main>
</x-iso::shell>
BLADE);

    Route::get('/iso-blog', static fn () => view('isopage::blog'));

    $exit = Artisan::call('perf:blade-parity', ['urls' => ['/iso-blog'], '--json' => true]);
    $json = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0)
        ->and($json['passed'])->toBeTrue()
        ->and($json['results'][0]['equal'])->toBeTrue()
        ->and($json['results'][0]['blade_status'])->toBe(200)
        ->and($json['results'][0]['optimized_status'])->toBe(200)
        ->and($json['results'][0]['blade_bytes'])->toBe($json['results'][0]['optimized_bytes']);

    // Verify the rendered HTML actually carries all 3 JSON-LD blocks (neither dropped nor duplicated).
    $html = $this->get('/iso-blog')->assertOk()->getContent();
    expect($html)->toContain('{"@type":"Blog"}')
        ->and($html)->toContain('{"@type":"ItemList"}')
        ->and($html)->toContain('{"@type":"BreadcrumbList"}')
        ->and(substr_count((string) $html, 'application/ld+json'))->toBe(3);
});

it('gives identical per-URL parity results for 2 URLs in one run as running each URL alone', function (): void {
    app()->singleton(ParityIsoHeadCollector::class, static fn (): ParityIsoHeadCollector => new ParityIsoHeadCollector);
    app()->alias(ParityIsoHeadCollector::class, 'parity.iso.head');
    Facade::clearResolvedInstance(ParityIsoHeadCollector::class);
    Facade::clearResolvedInstance('parity.iso.head');

    Blade::directive('isoHead', static fn (): string => '<?php echo app(\\ParityIsoHeadCollector::class)->render(); ?>');

    File::put($this->compDir.'/shell.blade.php', <<<'BLADE'
@props(['title' => 'Site', 'section' => 'none'])
<!doctype html>
<html>
<head><title>{{ $title }}</title>@isoHead @stack('iso_head')</head>
<body data-section="{{ $section }}">{{ $slot }}</body>
</html>
BLADE);

    File::put($this->pageDir.'/blog.blade.php', <<<'BLADE'
<x-iso::shell title="Blog" :section="$sharedSection ?? 'none'">
    @php
        app(\ParityIsoHeadCollector::class)->push('<script type="application/ld+json">{"@type":"Blog"}</script>');
        app(\ParityIsoHeadCollector::class)->push('<script type="application/ld+json">{"@type":"ItemList"}</script>');
    @endphp
    @pushOnce('iso_head')<meta name="iso-blog" content="1">@endPushOnce
    <article>Blog Body</article>
</x-iso::shell>
BLADE);

    File::put($this->pageDir.'/pricing.blade.php', <<<'BLADE'
<x-iso::shell title="Pricing" :section="$sharedSection ?? 'none'">
    @php
        app(\ParityIsoHeadCollector::class)->push('<script type="application/ld+json">{"@type":"WebPage","name":"Pricing"}</script>');
    @endphp
    @pushOnce('iso_head')<meta name="iso-pricing" content="1">@endPushOnce
    <section>Pricing Body</section>
</x-iso::shell>
BLADE);

    Route::get('/iso-multi-blog', static function () {
        View::share('sharedSection', 'blog');

        return view('isopage::blog');
    });

    Route::get('/iso-multi-pricing', static fn () => view('isopage::pricing'));

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/iso-multi-blog'], '--json' => true]))->toBe(0);
    $soloBlog = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/iso-multi-pricing'], '--json' => true]))->toBe(0);
    $soloPricing = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/iso-multi-blog', '/iso-multi-pricing'], '--json' => true]))->toBe(0);
    $multi = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($multi['passed'])->toBeTrue()
        ->and($multi['results'][0])->toBe($soloBlog['results'][0])
        ->and($multi['results'][1])->toBe($soloPricing['results'][0])
        ->and(View::shared('sharedSection'))->toBeNull();
});

it('runs Kernel::terminate(), resets scoped instances, flushes @once/cookies, honors parity_reset, and preserves boot-resolved singletons', function (): void {
    app()->scoped(ParityIsoScopedCollector::class, static fn (): ParityIsoScopedCollector => new ParityIsoScopedCollector);
    // Resolve the scoped instance before the command starts so ONLY forgetScopedInstances() resets it.
    app(ParityIsoScopedCollector::class);

    app()->singleton(ParityIsoBootRegistry::class, static fn (): ParityIsoBootRegistry => new ParityIsoBootRegistry);

    // Simulate a singleton already resolved and configured during ServiceProvider::boot().
    $bootRegistry = app(ParityIsoBootRegistry::class);
    $bootRegistry->register('boot-preserved');

    $terminatingEvents = 0;
    Event::listen(Terminating::class, static function () use (&$terminatingEvents): void {
        $terminatingEvents++;
    });

    $perRequestTerminatingCalls = 0;

    config()->set('page-performance.parity_reset', [
        static function (): void {
            ParityIsoStaticBag::reset();
        },
    ]);

    File::put($this->compDir.'/card.blade.php', <<<'BLADE'
@props(['title' => ''])
<div class="card">
    @once
        <span class="once-marker">ONCE</span>
    @endonce
    <h2>{{ $title }}</h2>
    {{ $slot }}
</div>
BLADE);

    File::put($this->pageDir.'/full.blade.php', <<<'BLADE'
@php
    app(\ParityIsoScopedCollector::class)->add('req-tag');
    \ParityIsoStaticBag::$entries[] = 'static-entry';
@endphp
<x-iso::card title="Lifecycle">
    <p data-scoped="{{ app(\ParityIsoScopedCollector::class)->render() }}"
       data-boot="{{ implode(',', app(\ParityIsoBootRegistry::class)->items) }}"
       data-static="{{ implode(',', \ParityIsoStaticBag::$entries) }}">OK</p>
</x-iso::card>
BLADE);

    Route::get('/iso-lifecycle', static function () use (&$perRequestTerminatingCalls) {
        Cookie::queue('iso_cookie', '1');
        app()->terminating(static function () use (&$perRequestTerminatingCalls): void {
            $perRequestTerminatingCalls++;
        });

        return view('isopage::full');
    });

    $exit = Artisan::call('perf:blade-parity', ['urls' => ['/iso-lifecycle'], '--json' => true]);
    $json = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0)
        ->and($json['passed'])->toBeTrue()
        ->and($json['results'][0]['equal'])->toBeTrue()
        ->and($terminatingEvents)->toBe(2)
        ->and($perRequestTerminatingCalls)->toBe(2)
        ->and(Cookie::getQueuedCookies())->toBe([])
        ->and(app(ParityIsoBootRegistry::class)->items)->toBe(['boot-preserved']);
});

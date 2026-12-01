<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\BladeWhitespaceCompactor;
use Olgun\PagePerformance\Blade\BladeWrapper;
use Olgun\PagePerformance\Blade\FoldSafetyChecker;
use Olgun\PagePerformance\Blade\UnsafeFoldException;
use Olgun\PagePerformance\PagePerformance;

beforeEach(function (): void {
    Artisan::call('view:clear');
    $this->compDir = storage_path('framework/testing-components-'.uniqid());
    File::ensureDirectoryExists($this->compDir);
    Blade::anonymousComponentPath($this->compDir, 'perf');
    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::strictFold(false);
    PagePerformance::flushState();
});

afterEach(function (): void {
    PagePerformance::optimize()->clear();
    PagePerformance::strictFold(false);
    PagePerformance::flushState();
    BladeRuntime::clearInstance();

    if (is_dir($this->compDir)) {
        File::deleteDirectory($this->compDir);
    }
});

it('compiles anonymous components with exact Blade parity for props, slots, nesting, and Alpine ::class', function (): void {
    File::put($this->compDir.'/card.blade.php', <<<'BLADE'
@props(['title' => 'Untitled', 'maxWidth' => 'md'])
<section {{ $attributes->merge(['class' => 'card card-'.$maxWidth]) }}>
    @isset($header)<header {{ $header->attributes }}>{{ $header }}</header>@endisset
    <h2>{{ $title }}</h2>
    <div class="body">{{ $slot }}</div>
</section>
BLADE);

    $template = <<<'BLADE'
<x-perf::card title="Outer" max-width="lg" ::class="{ active: open }" data-id="1">
    <x-slot:header class="head">Top</x-slot:header>
    <x-perf::card title="Inner">Nested body</x-perf::card>
</x-perf::card>
BLADE;

    // Render with standard Blade first.
    PagePerformance::disable();
    $bladeHtml = Blade::render($template);

    // Render with our built-in Blade optimizer.
    PagePerformance::enable();
    PagePerformance::optimize()->in($this->compDir);
    $compiled = Blade::compileString($template);
    $optimizedHtml = Blade::render($template);

    expect($compiled)->toContain('perf_blade_')
        ->and(preg_replace('/\s+/', ' ', trim($optimizedHtml)))
        ->toBe(preg_replace('/\s+/', ' ', trim($bladeHtml)))
        ->and($optimizedHtml)->toContain(':class="{ active: open }"')
        ->and($optimizedHtml)->toContain('card-lg')
        ->and($optimizedHtml)->toContain('Nested body');
});

it('fixes Blaze prop shadowing so a component prop named $app arrives intact', function (): void {
    File::put($this->compDir.'/app-card.blade.php', <<<'BLADE'
@perf
@props(['app'])
<article>{{ $app['name'] }}</article>
BLADE);

    File::put($this->compDir.'/env-badge.blade.php', <<<'BLADE'
@perf
<span>{{ $app->environment() }}</span>
BLADE);

    $tpl = '<x-perf::app-card :app="$record" /><x-perf::env-badge />';
    expect(Blade::compileString($tpl))->toContain('perf_blade_');

    $html = Blade::render($tpl, ['record' => ['name' => 'DemoApp']]);

    expect($html)->toContain('<article>DemoApp</article>')
        ->and($html)->toContain('<span>testing</span>');
});

it('fixes Blaze @aware-in-comment crash during compilation', function (): void {
    File::put($this->compDir.'/commented.blade.php', <<<'BLADE'
@perf
@php
    // Previously this component used @aware(['broken']) before refactor.
    $label = 'Safe';
@endphp
<p>{{ $label }}</p>
BLADE);

    expect(Blade::compileString('<x-perf::commented />'))->toContain('perf_blade_');
    $html = Blade::render('<x-perf::commented />');

    expect(trim($html))->toBe('<p>Safe</p>');
});

it('keeps direct view() and @include() working while optimizing <x-...> tags', function (): void {
    File::put($this->compDir.'/pill.blade.php', <<<'BLADE'
@perf
@props(['label' => 'Default'])
<span class="pill">{{ $label }}</span>
BLADE);

    $viaTag = Blade::render('<x-perf::pill label="Tag" />');
    $viaDirectFile = view()->file($this->compDir.'/pill.blade.php', ['label' => 'Direct'])->render();

    expect(trim($viaTag))->toBe('<span class="pill">Tag</span>')
        ->and(trim($viaDirectFile))->toBe('<span class="pill">Direct</span>');
});

it('supports @aware across compiled parents and children', function (): void {
    File::put($this->compDir.'/group.blade.php', <<<'BLADE'
@perf
@props(['tone' => 'neutral'])
<div class="group">{{ $slot }}</div>
BLADE);

    File::put($this->compDir.'/item.blade.php', <<<'BLADE'
@perf
@aware(['tone' => 'fallback'])
<span data-tone="{{ $tone }}">{{ $slot }}</span>
BLADE);

    $html = Blade::render('<x-perf::group tone="emerald"><x-perf::item>Ok</x-perf::item></x-perf::group>');

    expect($html)->toContain('data-tone="emerald"')
        ->and($html)->toContain('>Ok</span>');
});

it('memoizes repeated self-closing AND static-slot renders with a bounded cache', function (): void {
    $GLOBALS['perf_memo_counter'] = 0;

    File::put($this->compDir.'/badge.blade.php', <<<'BLADE'
@perf(memo: true)
@props(['color' => 'gray'])
@php $GLOBALS['perf_memo_counter']++; @endphp
<span class="badge-{{ $color }}">{{ $slot }}</span>
BLADE);

    $html = Blade::render(
        '@for ($i = 0; $i < 5; $i++)<x-perf::badge color="green">Active</x-perf::badge>@endfor'
    );

    expect(substr_count($html, '<span class="badge-green">Active</span>'))->toBe(5)
        ->and($GLOBALS['perf_memo_counter'])->toBe(1);

    unset($GLOBALS['perf_memo_counter']);
});

it('folds pure static components into raw HTML and preserves @unblaze dynamic islands', function (): void {
    File::put($this->compDir.'/field.blade.php', <<<'BLADE'
@perf(fold: true)
@props(['name', 'label'])
<div class="field">
    <label for="{{ $name }}">{{ $label }}</label>
    @unblaze(scope: ['name' => $name])
        <span data-live="{{ $scope['name'] }}">{{ $dynamicValue }}</span>
    @endunblaze
</div>
BLADE);

    $compiled = Blade::compileString('<x-perf::field name="email" label="Email" />');

    // Folded output must emit static HTML directly without invoking a compiled function.
    expect($compiled)->toContain('<label for="email">Email</label>')
        ->and($compiled)->not->toContain('perf_blade_');

    $first = Blade::render('<x-perf::field name="email" label="Email" />', ['dynamicValue' => 'Alice']);
    $second = Blade::render('<x-perf::field name="email" label="Email" />', ['dynamicValue' => 'Bob']);

    expect($first)->toContain('data-live="email">Alice</span>')
        ->and($second)->toContain('data-live="email">Bob</span>');
});

it('refuses to fold components with unsafe global state (falls back safely or throws in strict mode)', function (): void {
    File::put($this->compDir.'/unsafe.blade.php', <<<'BLADE'
@perf(fold: true)
<div>{{ now()->format('Y') }} @csrf</div>
BLADE);

    $reasons = FoldSafetyChecker::unsafeFoldReasons(File::get($this->compDir.'/unsafe.blade.php'));
    expect($reasons)->not->toBeEmpty();

    // Non-strict mode falls back to compiled function instead of baking stale HTML.
    $compiled = Blade::compileString('<x-perf::unsafe />');
    expect($compiled)->toContain('perf_blade_');

    // Strict mode throws UnsafeFoldException.
    PagePerformance::strictFold(true);
    expect(fn (): string => Blade::compileString('<x-perf::unsafe />'))
        ->toThrow(UnsafeFoldException::class);
});

it('records Blade strategy stats in perf:pages --json when profiling', function (): void {
    File::put($this->compDir.'/tag.blade.php', <<<'BLADE'
@perf(memo: true)
@props(['text'])
<span>{{ $text }}</span>
BLADE);

    Route::get('/blade-profiled', fn (): string => Blade::render(
        '@for ($i = 0; $i < 4; $i++)<x-perf::tag text="Fast" />@endfor'
    ))->name('t.blade.profiled');

    config()->set('page-performance.include', ['t.blade.']);

    $exitCode = Artisan::call('perf:pages', ['--only' => 't.blade.profiled', '--repeat' => 1, '--json' => true]);
    expect($exitCode)->toBe(0);

    /** @var array<string, mixed> $json */
    $json = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($json['blade']['t.blade.profiled']['renders'] ?? 0)->toBe(4)
        ->and($json['blade']['t.blade.profiled']['memo_hits'] ?? 0)->toBe(3);
});

it('extracts props safely when @props contains PHP comments with apostrophes and parentheses', function (): void {
    File::put($this->compDir.'/commented-app-card.blade.php', <<<'BLADE'
@props([
    'app',
    // The page's upvote state (AppVotes::stateFor); null hides the button.
    'label' => 'Default',
])
<div data-app="{{ $app['name'] }}" data-label="{{ $label }}"></div>
BLADE);

    $html = Blade::render('<x-perf::commented-app-card :app="$item" />', ['item' => ['name' => 'Alpha']]);

    expect($html)->toContain('data-app="Alpha"')
        ->and($html)->toContain('data-label="Default"');
});

it('compacts structural HTML whitespace at compile time while preserving pre, script, inline spacing, and Livewire markers', function (): void {
    $raw = <<<'HTML'
<div>
    <!-- remove this comment -->
    <!--[if BLOCK]><![endif]-->
    <section>
        <p><a href="/a">One</a> <a href="/b">Two</a></p>
        <pre>
    keep   spaces
        </pre>
        <script>
            const a = "  keep  ";
        </script>
    </section>
</div>
HTML;

    $compacted = BladeWhitespaceCompactor::compact($raw);

    expect($compacted)->not->toContain('remove this comment')
        ->and($compacted)->toContain('<!--[if BLOCK]><![endif]-->')
        ->and($compacted)->toContain('<a href="/a">One</a> <a href="/b">Two</a>')
        ->and($compacted)->toContain("    keep   spaces\n")
        ->and($compacted)->toContain('const a = "  keep  ";')
        ->and($compacted)->toContain('<div><!--[if BLOCK]><![endif]--><section><p>')
        ->and(strlen($compacted))->toBeLessThan(strlen($raw));
});

it('omits runtime ob_start and pushData on lean static leaf components and records resources in perf:pages --json', function (): void {
    PagePerformance::optimize()->in($this->compDir);

    File::put($this->compDir.'/lean-dot.blade.php', <<<'BLADE'
@props(['label' => 'OK'])
<span class="dot">{{ $label }}</span>
BLADE);

    $compiled = Blade::compileString('<x-perf::lean-dot label="Live" />');
    expect($compiled)->toContain('__perfRt')
        ->and($compiled)->not->toContain('pushData(')
        ->and($compiled)->not->toContain('popData(');

    $wrapper = new BladeWrapper(app('blade.compiler'));
    $wrapped = $wrapper->wrap(File::get($this->compDir.'/lean-dot.blade.php'), $this->compDir.'/lean-dot.blade.php');
    expect($wrapped)->not->toContain('ob_start()')
        ->and($wrapped)->not->toContain('BladeAttributeBag')
        ->and($wrapped)->not->toContain('ComponentSlot');

    expect(Blade::render('<x-perf::lean-dot label="Live" />'))->toBe('<span class="dot">Live</span>');

    Route::get('/blade-resources', fn (): string => Blade::render('<x-perf::lean-dot label="Fast" />'))->name('t.blade.resources');
    config()->set('page-performance.include', ['t.blade.']);

    expect(Artisan::call('perf:pages', ['--only' => 't.blade.resources', '--repeat' => 1, '--json' => true]))->toBe(0);
    /** @var array<string, mixed> $json */
    $json = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);
    expect($json['resources']['t.blade.resources'] ?? [])->toHaveKeys(['cpu_ms', 'peak_memory_mb'])
        ->and($json['resources']['t.blade.resources']['peak_memory_mb'] ?? 0)->toBeGreaterThan(0);
});

it('strips leading comment-only PHP tags to avoid ob_start and keeps fast memoKey type-safe across flushState', function (): void {
    $path = $this->compDir.'/comment-prefixed.blade.php';
    File::put($path, "<?php # [Marker]:{v1} ?>\n<span>Static</span>");

    $wrapper = new BladeWrapper(app('blade.compiler'));
    $wrapped = $wrapper->wrap(File::get($path), $path);
    expect($wrapped)->not->toContain('ob_start()');

    $rt = BladeRuntime::instance();
    expect($rt->memoKey('badge', ['v' => 1], ''))->not->toBe($rt->memoKey('badge', ['v' => '1'], ''))
        ->and($rt->memoKey('badge', ['v' => true], ''))->not->toBe($rt->memoKey('badge', ['v' => 1], ''))
        ->and($rt->memoKey('badge', ['v' => null], ''))->not->toBe($rt->memoKey('badge', ['v' => ''], ''));

    config()->set('app.debug', false);
    $compiled = $rt->compileFunction($path);
    $rt->flushState();
    $ref = new ReflectionProperty($rt, 'compiledPaths');
    expect($ref->getValue($rt))->toHaveKey($path)
        ->and($compiled)->toBeString();

    config()->set('app.debug', true);
    $rt->flushState();
    expect($ref->getValue($rt))->toBeEmpty();
});

it('re-resolves BladeRuntime automatically when the Laravel application container is refreshed across tests', function (): void {
    PagePerformance::optimize()->in($this->compDir);
    File::put($this->compDir.'/refresh-safe.blade.php', '<span>{{ $slot }}</span>');
    $host = $this->compDir.'/refresh-host.blade.php';
    File::put($host, '<x-perf::refresh-safe>{{ $msg }}</x-perf::refresh-safe>');

    $firstRuntime = BladeRuntime::instance();
    expect(view()->file($host, ['msg' => 'First'])->render())->toBe('<span>First</span>');

    // Simulate a subsequent Pest/PHPUnit test where the previous container is flushed and a new Application boots
    // without user code calling BladeRuntime::clearInstance().
    $this->refreshApplication();
    Blade::anonymousComponentPath($this->compDir, 'perf');
    PagePerformance::optimize()->in($this->compDir);

    $secondRuntime = BladeRuntime::instance();
    expect($secondRuntime)->not->toBe($firstRuntime)
        ->and(view()->file($host, ['msg' => 'Second'])->render())->toBe('<span>Second</span>');
});

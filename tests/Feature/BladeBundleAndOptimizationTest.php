<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\BladeWrapper;
use Olgun\PagePerformance\Html\SvgSpriteDeduplicator;
use Olgun\PagePerformance\Http\Middleware\DeduplicateSvgIcons;
use Olgun\PagePerformance\PagePerformance;

beforeEach(function (): void {
    Artisan::call('view:clear');
    $this->compDir = storage_path('framework/testing-v06-'.uniqid());
    $this->bundlePath = storage_path('framework/testing-bundle-'.uniqid().'.php');
    File::ensureDirectoryExists($this->compDir);
    Blade::anonymousComponentPath($this->compDir, 'v6');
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

    if (is_file($this->bundlePath)) {
        @unlink($this->bundlePath);
    }
});

it('precompiles anonymous components into one OPcache bundle, skips conflicting use aliases, and clears cleanly', function (): void {
    File::put($this->compDir.'/alpha.blade.php', <<<'BLADE'
@php use Illuminate\Support\Str; @endphp
<span class="a">{{ Str::upper($slot) }}</span>
BLADE);

    File::put($this->compDir.'/beta.blade.php', <<<'BLADE'
@php use Illuminate\Support\Str; @endphp
<span class="b">{{ Str::lower($slot) }}</span>
BLADE);

    // Conflicting alias `Str` pointing at another class should be safely skipped from the shared bundle.
    File::put($this->compDir.'/conflict.blade.php', <<<'BLADE'
@php use Illuminate\Support\Arr as Str; @endphp
<span>{{ is_array(Str::wrap('x')) ? 'ok' : 'no' }}</span>
BLADE);

    // Component referencing an unregistered tag should be skipped safely without aborting the bundle.
    File::put($this->compDir.'/broken-child.blade.php', '<x-does-not-exist-anywhere />');

    PagePerformance::optimize()->in($this->compDir);

    $this->artisan('perf:blade:warm', [
        '--path' => [$this->compDir],
        '--output' => $this->bundlePath,
    ])->assertSuccessful()->expectsOutputToContain('2 components');

    expect(is_file($this->bundlePath))->toBeTrue();
    $bundleSource = (string) File::get($this->bundlePath);
    expect(substr_count($bundleSource, 'use Illuminate\Support\Str;'))->toBe(1)
        ->and($bundleSource)->toContain(BladeWrapper::functionName($this->compDir.'/alpha.blade.php'))
        ->and($bundleSource)->toContain(BladeWrapper::functionName($this->compDir.'/beta.blade.php'))
        ->and($bundleSource)->not->toContain(BladeWrapper::functionName($this->compDir.'/conflict.blade.php'))
        ->and($bundleSource)->not->toContain(BladeWrapper::functionName($this->compDir.'/broken-child.blade.php'));

    /** @var BladeRuntime $runtime */
    $runtime = app(BladeRuntime::class);
    expect($runtime->loadBundle($this->bundlePath))->toBeTrue()
        ->and(function_exists(BladeWrapper::functionName($this->compDir.'/alpha.blade.php')))->toBeTrue();

    expect(trim(Blade::render('<x-v6::alpha>hello</x-v6::alpha><x-v6::beta>WORLD</x-v6::beta><x-v6::conflict />')))
        ->toBe('<span class="a">HELLO</span><span class="b">world</span><span>ok</span>');

    $this->artisan('perf:blade:warm', ['--clear' => true, '--output' => $this->bundlePath])
        ->assertSuccessful();
    expect(is_file($this->bundlePath))->toBeFalse();
});

it('auto-promotes static calls of pure memo components to compile-time fold only when enabled', function (): void {
    File::put($this->compDir.'/icon.blade.php', <<<'BLADE'
@props(['name' => 'star'])
<i class="icon icon-{{ $name }}"></i>
BLADE);

    PagePerformance::optimize()->in($this->compDir, memo: true);

    // Off by default: static call stays memoized at runtime (using compile-time static memo key).
    $compiledDefault = Blade::compileString('<x-v6::icon name="check" />');
    expect($compiledDefault)->toContain('memoStore->entries[')
        ->and($compiledDefault)->toContain('memoPut(')
        ->and($compiledDefault)->toContain('perf_blade_');

    // Enabled: 100%-static call promotes to compile-time fold (0 ms runtime),
    // while dynamic call stays memoized via single-call memoFetchFor!
    PagePerformance::promoteStaticMemoToFold(true);
    $compiledStatic = Blade::compileString('<x-v6::icon name="check" />');
    $compiledDynamic = Blade::compileString('<x-v6::icon :name="$iconName" />');

    expect($compiledStatic)->not->toContain('perf_blade_')
        ->and($compiledStatic)->not->toContain('memoPut(')
        ->and($compiledStatic)->toContain('<i class="icon icon-check"></i>')
        ->and($compiledDynamic)->toContain('memoFetchFor(');
});

it('elides recursion stack variables on non-recursive calls while preserving nested same-component safety', function (): void {
    File::put($this->compDir.'/box.blade.php', '<div class="box">{{ $slot }}</div>');
    PagePerformance::optimize()->in($this->compDir);

    $flatCompiled = Blade::compileString('<x-v6::box>Flat Body</x-v6::box>');
    $nestedCompiled = Blade::compileString('<x-v6::box>Outer <x-v6::box>Inner</x-v6::box></x-v6::box>');

    expect($flatCompiled)->not->toContain('__perfSlotsStack_')
        ->and($flatCompiled)->not->toContain('__perfDataStack_')
        ->and($nestedCompiled)->toContain('__perfSlotsStack_')
        ->and(trim(Blade::render('<x-v6::box>Outer <x-v6::box>Inner</x-v6::box></x-v6::box>')))
        ->toBe('<div class="box">Outer <div class="box">Inner</div></div>');
});

it('supports opt-in locale-isolated persistent worker memoization across non-debug request flushes', function (): void {
    File::put($this->compDir.'/chip.blade.php', <<<'BLADE'
@props(['code'])
<span class="chip">{{ $code }}</span>
BLADE);

    config()->set('app.debug', false);
    PagePerformance::optimize()
        ->in($this->compDir, memo: true)
        ->persistentMemo(true);

    app()->setLocale('en');
    $html1 = Blade::render('<x-v6::chip :code="$c" />', ['c' => 'alpha']);

    /** @var BladeRuntime $runtime */
    $runtime = app(BladeRuntime::class);
    expect(trim($html1))->toBe('<span class="chip">alpha</span>')
        ->and($runtime->persistentMemoCount())->toBe(1);

    // Simulating Octane request flush: persistent memo survives in non-debug mode.
    $runtime->flushState();
    expect($runtime->memoCount())->toBe(0)
        ->and($runtime->persistentMemoCount())->toBe(1);

    // Switching locale creates a distinct locale-prefixed persistent cache entry.
    app()->setLocale('tr');
    Blade::render('<x-v6::chip :code="$c" />', ['c' => 'alpha']);
    expect($runtime->persistentMemoCount())->toBe(2);

    $runtime->clearPersistentMemo();
    expect($runtime->persistentMemoCount())->toBe(0);
});

it('deduplicates repeated inline SVG icons via SvgSpriteDeduplicator and middleware while skipping unsafe SVGs', function (): void {
    $path = '<path d="M12 2L15.09 8.26L22 9.27L17 14.14L18.18 21.02L12 17.77L5.82 21.02L7 14.14L2 9.27L8.91 8.26L12 2Z" stroke="currentColor" stroke-width="2"/>';
    $svg = '<svg class="w-5 h-5" viewBox="0 0 24 24">'.$path.'</svg>';
    $noSprite = '<svg data-no-sprite class="w-5 h-5" viewBox="0 0 24 24">'.$path.'</svg>';
    $gradient = '<svg class="w-5 h-5" viewBox="0 0 24 24"><defs><linearGradient id="g1"></linearGradient></defs>'.$path.'</svg>';

    $html = '<html><body>'.$svg.$svg.$svg.$noSprite.$gradient.'</body></html>';
    $result = SvgSpriteDeduplicator::deduplicate($html);

    expect($result['hoisted'])->toBe(1)
        ->and($result['replaced'])->toBe(3)
        ->and($result['bytes_saved'])->toBeGreaterThan(0)
        ->and($result['html'])->toContain('<symbol id="pp-svg-')
        ->and($result['html'])->toContain('<use href="#pp-svg-')
        ->and($result['html'])->toContain('data-no-sprite')
        ->and($result['html'])->toContain('<linearGradient id="g1">');

    Route::get('/svg-demo', static fn () => response($html)->header('Content-Type', 'text/html'))
        ->middleware(DeduplicateSvgIcons::class);

    $response = $this->get('/svg-demo');
    $response->assertOk();
    expect($response->getContent())->toContain('<symbol id="pp-svg-');
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\View\Component;
use Olgun\PagePerformance\Blade\BladeProfiler;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\BladeWrapper;
use Olgun\PagePerformance\PagePerformance;

beforeEach(function (): void {
    Artisan::call('view:clear');
    Component::flushCache();
    $this->compDir = storage_path('framework/testing-v10-'.uniqid());
    $this->pageDir = $this->compDir.'/pages';
    File::ensureDirectoryExists($this->pageDir);
    Blade::anonymousComponentPath($this->compDir, 'v10');
    view()->addNamespace('v10page', $this->pageDir);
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
    Component::flushCache();

    if (is_dir($this->compDir)) {
        File::deleteDirectory($this->compDir);
    }
});

it('extracts View::share() variables in BladeWrapper extract() fallback with exact stock Blade parity while preserving prop shadowing (#43)', function (): void {
    $shellPath = $this->compDir.'/shell.blade.php';
    File::put($shellPath, <<<'BLADE'
@props(['title' => 'Default'])
<section data-title="{{ $title }}" data-section="{{ $sharedSection ?? 'none' }}" data-tenant="{{ $sharedTenant ?? 'none' }}">{{ $slot }}</section>
BLADE);

    $shadowPath = $this->compDir.'/shadow.blade.php';
    File::put($shadowPath, <<<'BLADE'
@props(['sharedSection' => 'prop-default', 'app' => 'prop-app'])
<div data-sec="{{ $sharedSection }}" data-app="{{ $app }}" data-tenant="{{ $sharedTenant ?? 'none' }}">{{ $slot }}</div>
BLADE);

    $directPath = $this->compDir.'/direct-leaf.blade.php';
    File::put($directPath, <<<'BLADE'
@props(['label' => 'OK'])
<span>{{ $label }}:{{ $slot }}</span>
BLADE);

    $wrapper = new BladeWrapper(app('blade.compiler'));
    $shellPhp = $wrapper->wrap((string) File::get($shellPath), $shellPath);
    $directPhp = $wrapper->wrap((string) File::get($directPath), $directPath);

    // Fallback extracts shared views; direct-props leaf skips getShared() entirely.
    expect($shellPhp)->toContain('$__env->getShared()')
        ->and($directPhp)->not->toContain('getShared()');

    PagePerformance::optimize()->in($this->compDir);

    File::put($this->pageDir.'/shared.blade.php', <<<'BLADE'
<x-v10::shell title="Blog">Body</x-v10::shell>
<x-v10::shadow app="prop-app">ShadowDefault</x-v10::shadow>
<x-v10::shadow app="prop-app" shared-section="caller-wins">ShadowCaller</x-v10::shadow>
BLADE);

    Route::get('/v10-view-share', static function () {
        View::share('sharedSection', 'blog');
        View::share('sharedTenant', 'acme');

        return view('v10page::shared');
    });

    $exit = Artisan::call('perf:blade-parity', ['urls' => ['/v10-view-share'], '--json' => true]);
    $json = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0)
        ->and($json['passed'])->toBeTrue()
        ->and($json['results'][0]['equal'])->toBeTrue();

    $html = $this->get('/v10-view-share')->assertOk()->getContent();
    expect($html)->toContain('data-section="blog" data-tenant="acme"')
        ->and($html)->toContain('data-sec="blog" data-app="prop-app" data-tenant="acme"')
        ->and($html)->toContain('data-sec="caller-wins" data-app="prop-app" data-tenant="acme"');
});

it('eliminates BladeAttributeBag for multi-key static-literal merge([...]) with exact Laravel key order, style/class merging, and dynamic fallback', function (): void {
    $btnPath = $this->compDir.'/btn.blade.php';
    File::put($btnPath, <<<'BLADE'
@props(['label' => 'Go'])
<button {{ $attributes->merge(['type' => 'button', 'class' => 'btn base', 'style' => 'margin: 0', 'data-role' => 'action', 'disabled' => false]) }}>{{ $label }}:{{ $slot }}</button>
BLADE);

    $emptyMergePath = $this->compDir.'/empty-merge.blade.php';
    File::put($emptyMergePath, <<<'BLADE'
@props(['label' => 'E'])
<span {{ $attributes->merge([]) }}>{{ $label }}</span>
BLADE);

    $dynMergePath = $this->compDir.'/dyn-merge.blade.php';
    File::put($dynMergePath, <<<'BLADE'
@props(['cls' => 'primary'])
<div {{ $attributes->merge(['type' => 'button', 'class' => $cls]) }}>{{ $slot }}</div>
BLADE);

    $wrapper = new BladeWrapper(app('blade.compiler'));
    $btnPhp = $wrapper->wrap((string) File::get($btnPath), $btnPath);
    $emptyPhp = $wrapper->wrap((string) File::get($emptyMergePath), $emptyMergePath);
    $dynPhp = $wrapper->wrap((string) File::get($dynMergePath), $dynMergePath);

    expect($btnPhp)->toContain('BladeAttributeRenderer::renderMerged($__attributes, [')
        ->and($btnPhp)->not->toContain('new \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag(')
        ->and($emptyPhp)->toContain('BladeAttributeRenderer::renderMerged($__attributes, [], true)')
        ->and($dynPhp)->toContain('new \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag($__attributes)');

    PagePerformance::optimize()->in($this->compDir);

    $cases = [
        '<x-v10::btn label="Save">Now</x-v10::btn>',
        '<x-v10::btn label="Submit" type="submit" class="primary" style="color: red" id="go-1" disabled>Send</x-v10::btn>',
        '<x-v10::btn label="A & B" data-role="nav" wire:click="save" x-data>Go</x-v10::btn>',
        '<x-v10::empty-merge label="E" id="e1" class="c1" />',
        '<x-v10::dyn-merge cls="accent" class="extra">Dyn</x-v10::dyn-merge>',
    ];

    foreach ($cases as $tpl) {
        PagePerformance::disable();
        Artisan::call('view:clear');
        Component::flushCache();
        $stock = trim(Blade::render($tpl, deleteCachedView: true));

        PagePerformance::enable();
        Artisan::call('view:clear');
        Component::flushCache();
        $opt = trim(Blade::render($tpl, deleteCachedView: true));

        expect($opt)->toBe($stock);
    }
});

it('uses zero-BladeSlot raw string-slot fast-path for echo-only components while keeping BladeSlot parity for non-echo-only and observed calls', function (): void {
    $echoOnlyPath = $this->compDir.'/echo-only.blade.php';
    File::put($echoOnlyPath, <<<'BLADE'
@props(['tone' => 'info'])
<div class="box-{{ $tone }}">{{ $slot }}</div>
BLADE);

    $rawEchoPath = $this->compDir.'/raw-echo.blade.php';
    File::put($rawEchoPath, <<<'BLADE'
@props(['tone' => 'info'])
<div class="raw-{{ $tone }}">{!! $slot !!}</div>
BLADE);

    $slotMethodPath = $this->compDir.'/slot-method.blade.php';
    File::put($slotMethodPath, <<<'BLADE'
@props(['tone' => 'info'])
<div class="meth-{{ $tone }}">@if ($slot->isNotEmpty())<p {{ $slot->attributes->merge(['class' => 'inner']) }}>{{ $slot }}</p>@endif</div>
BLADE);

    $wrapper = new BladeWrapper(app('blade.compiler'));
    $echoPhp = $wrapper->wrap((string) File::get($echoOnlyPath), $echoOnlyPath);
    $rawPhp = $wrapper->wrap((string) File::get($rawEchoPath), $rawEchoPath);
    $methodPhp = $wrapper->wrap((string) File::get($slotMethodPath), $slotMethodPath);

    expect($echoPhp)->toContain('if (is_string($__slots)) { $slot = $__slots; $__slots = []; }')
        ->and($echoPhp)->toContain('echo $slot;')
        ->and($echoPhp)->not->toContain('new \\Olgun\\PagePerformance\\Blade\\BladeSlot(')
        ->and($rawPhp)->toContain('if (is_string($__slots)) { $slot = $__slots; $__slots = []; }')
        ->and($methodPhp)->toContain('if (is_string($__slots)) { $__slots = [\'slot\' => new \\Olgun\\PagePerformance\\Blade\\BladeSlot($__slots)]; }')
        ->and($methodPhp)->toContain('echo $slot->toHtml();');

    PagePerformance::optimize()->in($this->compDir);

    // Caller passes raw string directly (no BladeSlot allocation at call site!) for both inline and buffered slots.
    $compiledInline = Blade::compileString('<x-v10::echo-only tone="ok">{{ $msg }}</x-v10::echo-only>');
    $compiledBuffered = Blade::compileString('<x-v10::echo-only tone="ok"><b>{{ $msg }}</b></x-v10::echo-only>');
    expect($compiledInline)->not->toContain('new \\Olgun\\PagePerformance\\Blade\\BladeSlot(')
        ->and($compiledBuffered)->not->toContain('new \\Olgun\\PagePerformance\\Blade\\BladeSlot(');

    $cases = [
        '<x-v10::echo-only tone="ok">Static</x-v10::echo-only>',
        '<x-v10::echo-only tone="ok">{{ $msg }}</x-v10::echo-only>',
        '<x-v10::echo-only tone="ok"><strong>{{ $msg }}</strong></x-v10::echo-only>',
        '<x-v10::raw-echo tone="warn"><em>{{ $msg }}</em></x-v10::raw-echo>',
        '<x-v10::slot-method tone="a">Has Body</x-v10::slot-method>',
        '<x-v10::slot-method tone="b"></x-v10::slot-method>',
    ];

    foreach ($cases as $tpl) {
        PagePerformance::disable();
        Artisan::call('view:clear');
        Component::flushCache();
        $stock = trim(Blade::render($tpl, ['msg' => 'A < B & C'], deleteCachedView: true));

        PagePerformance::enable();
        Artisan::call('view:clear');
        Component::flushCache();
        $opt = trim(Blade::render($tpl, ['msg' => 'A < B & C'], deleteCachedView: true));

        expect($opt)->toBe($stock);
    }

    // Verify observed profiling mode (`callObserved`) accepts raw string slots without TypeError.
    $profiler = new BladeProfiler;
    app(BladeRuntime::class)->attachProfiler($profiler);

    try {
        $observed = trim(Blade::render('<x-v10::echo-only tone="obs">Hello</x-v10::echo-only>', deleteCachedView: true));
        expect($observed)->toBe('<div class="box-obs">Hello</div>')
            ->and($profiler->totalRenders())->toBeGreaterThan(0);
    } finally {
        app(BladeRuntime::class)->attachProfiler(null);
    }
});

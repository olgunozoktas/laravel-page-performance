<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\View\Component;
use Illuminate\View\ComponentAttributeBag;
use Olgun\PagePerformance\Blade\BladeAttributeBag;
use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeProfiler;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\BladeWhitespaceCompactor;
use Olgun\PagePerformance\Blade\BladeWrapper;
use Olgun\PagePerformance\Blade\ComponentResolver;
use Olgun\PagePerformance\Http\Middleware\AddPerformanceHints;
use Olgun\PagePerformance\Http\Middleware\DeduplicateSvgIcons;
use Olgun\PagePerformance\PagePerformance;
use Olgun\PagePerformance\Trace\TraceRecorder;

beforeEach(function (): void {
    $this->compDir = storage_path('framework/testing-v08-'.uniqid());
    File::ensureDirectoryExists($this->compDir);
    Blade::anonymousComponentPath($this->compDir, 'v8');
});

afterEach(function (): void {
    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::flushState();
    app(BladeCompiler::class)->resetCaches();
    app(BladeRuntime::class)->clearCompiledPaths();
    app(BladeRuntime::class)->attachProfiler(null);
    app(BladeRuntime::class)->attachTraceRecorder(null);
    File::deleteDirectory($this->compDir);
});

it('emits direct compiled variables without extract() for @props components and preserves exact Blade parity', function (): void {
    $btnPath = $this->compDir.'/action-btn.blade.php';
    File::put($btnPath, <<<'BLADE'
@props(['toneColor' => 'blue', 'disabled' => false, 'items' => []])
@php
    $cls = match ($toneColor) {
        'red' => 'bg-red',
        default => 'bg-blue',
    };
@endphp
<button {{ $attributes->merge(['class' => $cls]) }} @if($disabled) disabled @endif>{{ $slot }}@foreach($items as $k => $item)<em>{{ $k }}:{{ $item }}</em>@endforeach</button>
BLADE);

    PagePerformance::optimize()->in($this->compDir);

    /** @var BladeRuntime $runtime */
    $runtime = app(BladeRuntime::class);
    $fnFile = $runtime->compileFunction($btnPath);
    $fnPhp = (string) File::get($fnFile);

    expect($fnPhp)->not->toContain('extract(')
        ->and($fnPhp)->toContain('$toneColor =');

    $cases = [
        '<x-v8::action-btn tone-color="red" class="mt-2" :data-x="$raw">Go</x-v8::action-btn>',
        '<x-v8::action-btn :tone-color="null" :disabled="false" :items="[\'a\', \'b\']">NullFallback</x-v8::action-btn>',
        '<x-v8::action-btn :disabled="true"><x-slot:toneColor>red</x-slot:toneColor> SlotWins</x-v8::action-btn>',
    ];

    foreach ($cases as $tpl) {
        $obStart = ob_get_level();
        PagePerformance::disable();
        Artisan::call('view:clear');
        Component::flushCache();
        $stock = trim(Blade::render($tpl, ['raw' => 'a"b<c'], deleteCachedView: true));
        expect(ob_get_level())->toBe($obStart);

        PagePerformance::enable();
        Artisan::call('view:clear');
        Component::flushCache();
        $opt = trim(Blade::render($tpl, ['raw' => 'a"b<c'], deleteCachedView: true));
        expect(ob_get_level())->toBe($obStart)
            ->and($opt)->toBe($stock);
    }

    // Also prove compileFunction() re-emits the cache file when view:clear removes perf-blade/*.php.
    expect(is_file($fnFile))->toBeFalse();
    $recompiled = $runtime->compileFunction($btnPath);
    expect($recompiled)->toBe($fnFile)
        ->and(is_file($recompiled))->toBeTrue();
});

it('strictly falls back to extract() when undeclared named slots, self-referential assignments, array => reads, or conditional locals appear', function (): void {
    $files = [
        'named-slot' => "@props(['title' => 'T'])\n<div>{{ \$title }}@isset(\$header)<h1>{{ \$header }}</h1>@endisset</div>",
        'self-rhs' => "@props(['title' => 'T'])\n@php \$header = \$header ?? 'Fallback'; @endphp\n<div>{{ \$title }}:{{ \$header }}</div>",
        'arrow-read' => "@props(['title' => 'T'])\n@php \$map = ['h' => \$header ?? 'None']; @endphp\n<div>{{ \$title }}:{{ \$map['h'] }}</div>",
        'cond-assign' => "@props(['flag' => false])\n@if(\$flag)@php \$header = 'Branch'; @endphp@endif\n<div>{{ \$header ?? 'Empty' }}</div>",
        'braceless-if' => "@props(['flag' => false])\n@php if (\$flag) \$header = 'Branch'; @endphp\n<div>{{ \$header ?? 'Empty' }}</div>",
        'post-foreach' => "@props(['items' => []])\n@foreach(\$items as \$header)<span>{{ \$header }}</span>@endforeach\n<div>{{ \$header ?? 'Empty' }}</div>",
        'props-aware-overlap' => "@props(['tone'])\n@aware(['tone' => 'slate'])\n<div>{{ \$tone }}</div>",
    ];

    $wrapper = new BladeWrapper(app('blade.compiler'));

    foreach ($files as $name => $source) {
        $path = $this->compDir.'/'.$name.'.blade.php';
        File::put($path, $source);

        $wrapped = $wrapper->wrap($source, $path);
        expect($wrapped)->toContain('extract(');
    }

    PagePerformance::optimize()->in($this->compDir);

    // Verify named slot survives self-rhs, arrow-read, cond-assign, braceless-if, and empty post-foreach.
    expect(trim(Blade::render('<x-v8::self-rhs title="A"><x-slot:header>Custom</x-slot:header></x-v8::self-rhs>')))
        ->toBe('<div>A:Custom</div>')
        ->and(trim(Blade::render('<x-v8::arrow-read title="A"><x-slot:header>FromSlot</x-slot:header></x-v8::arrow-read>')))
        ->toBe('<div>A:FromSlot</div>')
        ->and(trim(Blade::render('<x-v8::cond-assign :flag="false"><x-slot:header>Kept</x-slot:header></x-v8::cond-assign>')))
        ->toBe('<div>Kept</div>')
        ->and(trim(Blade::render('<x-v8::braceless-if :flag="false"><x-slot:header>Kept</x-slot:header></x-v8::braceless-if>')))
        ->toBe('<div>Kept</div>')
        ->and(trim(Blade::render('<x-v8::post-foreach :items="[]"><x-slot:header>Kept</x-slot:header></x-v8::post-foreach>')))
        ->toBe('<div>Kept</div>');
});

it('hoists runtime preamble once per template, elides ob_start for single-echo slots, and preserves @aware stacks and observer telemetry', function (): void {
    File::put($this->compDir.'/card.blade.php', "@props(['title' => 'T'])\n<article><h3>{{ \$title }}</h3><div>{{ \$slot }}</div></article>");
    File::put($this->compDir.'/aware-child.blade.php', "@aware(['title' => 'None'])\n<span>{{ \$title }}</span>");
    File::put($this->compDir.'/memo-badge.blade.php', "@perf(memo: true)\n@props(['tone' => 'green'])\n<b class=\"{{ \$tone }}\">{{ \$slot }}</b>");

    PagePerformance::optimize()->in($this->compDir);

    // 1. Hoisting + single-echo slot ob_start elision across 3 repeated tags.
    $tpl = '<x-v8::card title="A">{{ $body }}</x-v8::card><x-v8::card title="B">  {{ $body }}  </x-v8::card><x-v8::card title="C">Static</x-v8::card>';
    $compiled = Blade::compileString($tpl);

    expect(substr_count($compiled, 'BladeRuntime::instance()'))->toBe(1)
        ->and(substr_count($compiled, 'function_exists('))->toBe(1)
        ->and($compiled)->not->toContain('ob_start()')
        ->and($compiled)->not->toContain('pushData(')
        ->and($compiled)->toContain('::escape($body))');

    $rendered = Blade::render($tpl, ['body' => '<script>x</script>']);
    expect($rendered)->toContain('&lt;script&gt;x&lt;/script&gt;')
        ->and($rendered)->toContain('<div>Static</div>');

    // 2. Leaf wrapping an @aware descendant MUST retain pushData().
    $awareTpl = '<x-v8::card title="Inherited"><x-v8::aware-child /></x-v8::card>';
    $awareCompiled = Blade::compileString($awareTpl);
    expect($awareCompiled)->toContain('pushData(')
        ->and(Blade::render($awareTpl))->toContain('<span>Inherited</span>');

    // 3. Static-slot escaped @@if must NOT be frozen as a raw static literal.
    $escapedDirective = Blade::render('<x-v8::card title="E">@@if($ok)</x-v8::card>');
    expect($escapedDirective)->toContain('<div>@if($ok)</div>')
        ->and($escapedDirective)->not->toContain('@@if');

    // 4. Attached BladeProfiler + TraceRecorder observe BOTH compiled and static-memo calls cleanly.
    $profiler = new BladeProfiler;
    $recorder = new TraceRecorder;
    $recorder->startRequest('/test', 'GET');

    /** @var BladeRuntime $runtime */
    $runtime = app(BladeRuntime::class);
    $runtime->attachProfiler($profiler);
    $runtime->attachTraceRecorder($recorder);

    expect($runtime->observing)->toBeTrue();

    Blade::render('<x-v8::card title="P">{{ $body }}</x-v8::card><x-v8::memo-badge tone="ok">Hi</x-v8::memo-badge><x-v8::memo-badge tone="ok">Hi</x-v8::memo-badge>', ['body' => 'Body']);

    $trace = $recorder->finalize(responseBytes: 1_000, gzipBytes: 500, optimizerEnabled: true);

    expect($profiler->totalRenders())->toBe(3)
        ->and($profiler->memoHitCount())->toBe(1)
        ->and($trace['total_components'])->toBe(3);
});

it('preserves BladeAttributeBag class-only merge key order and BladeWhitespaceCompactor uppercase HTML parity', function (): void {
    $initial = ['data-idx' => '7', 'class' => 'mt-2'];
    $defaults = ['class' => 'card & "quote"'];

    $fast = (new BladeAttributeBag($initial))->merge($defaults);
    $laravel = (new ComponentAttributeBag($initial))->merge($defaults);

    expect((string) $fast)->toBe((string) $laravel)
        ->and(array_keys($fast->getAttributes()))->toBe(array_keys($laravel->getAttributes()));

    $emptyDefault = (new BladeAttributeBag(['class' => 'only', 'id' => 'a']))->merge(['class' => '']);
    expect($emptyDefault->getAttributes())->toBe(['class' => 'only', 'id' => 'a']);

    $upperHtml = "<DIV>\n    <P><A href=\"/a\">One</A> <A href=\"/b\">Two</A></P>\n    <PRE>  keep  </PRE>\n</DIV>\n";
    $compacted = BladeWhitespaceCompactor::compact($upperHtml);

    expect($compacted)->toBe('<DIV><P><A href="/a">One</A> <A href="/b">Two</A></P><PRE>  keep  </PRE></DIV>');
});

it('re-reads modified component files on a fresh compile pass in ComponentResolver', function (): void {
    $path = $this->compDir.'/mutating.blade.php';
    File::put($path, "<p>One</p>\n");
    PagePerformance::optimize()->in($this->compDir);

    $resolver = new ComponentResolver(app('blade.compiler'), PagePerformance::optimize());
    $resolver->beginCompilePass();
    $first = $resolver->strategyFor($path);
    $resolver->endCompilePass();

    File::put($path, "@perf(memo: true)\n<p>Two</p>\n");
    touch($path, time() + 10);

    $resolver->beginCompilePass();
    $second = $resolver->strategyFor($path);
    $resolver->endCompilePass();

    expect($first)->not->toBeNull()
        ->and($first['memo'])->toBeFalse()
        ->and($second)->not->toBeNull()
        ->and($second['memo'])->toBeTrue();
});

it('invalidates AddPerformanceHints cached Link header when preload config changes and deduplicates uppercase SVG tags in middleware', function (): void {
    config()->set('page-performance.preload', [
        ['href' => '/fonts/a.woff2', 'as' => 'font', 'type' => 'font/woff2'],
    ]);

    $hints = new AddPerformanceHints;
    $req = Request::create('/landing', 'GET');

    $r1 = $hints->handle($req, static fn (): Response => new Response('<html><body>A</body></html>', 200));
    expect($r1->headers->get('Link'))->toBe('</fonts/a.woff2>; rel=preload; as=font; type="font/woff2"; crossorigin');

    config()->set('page-performance.preload', [
        ['href' => '/build/app.css', 'as' => 'style', 'fetchpriority' => 'high'],
    ]);

    $r2 = $hints->handle($req, static fn (): Response => new Response('<html><body>B</body></html>', 200));
    expect($r2->headers->get('Link'))->toBe('</build/app.css>; rel=preload; as=style; fetchpriority=high');

    $bigSvg = '<SVG viewBox="0 0 24 24" class="w-5 h-5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5M4 6h16M4 18h16" /></SVG>';
    $html = '<html><body>'.str_repeat($bigSvg, 4).'</body></html>';

    $svgMw = new DeduplicateSvgIcons;
    $svgResp = $svgMw->handle($req, static fn (): Response => new Response($html, 200, ['Content-Type' => 'text/html']));

    expect((string) $svgResp->getContent())->toContain('<symbol id="pp-svg-')
        ->and((string) $svgResp->getContent())->toContain('<use href="#pp-svg-');
});

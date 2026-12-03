<?php

declare(strict_types=1);

use Illuminate\Contracts\Support\DeferringDisplayableValue;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\EncodedHtmlString;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\HtmlString;
use Illuminate\View\Component;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\ComponentSlot;
use Olgun\PagePerformance\Blade\BladeAttributeBag;
use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeEscaper;
use Olgun\PagePerformance\Blade\BladeProfiler;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\BladeSlot;
use Olgun\PagePerformance\Blade\BladeWrapper;
use Olgun\PagePerformance\PagePerformance;
use Olgun\PagePerformance\Trace\TraceRecorder;

beforeEach(function (): void {
    $this->compDir = storage_path('framework/testing-v09-'.uniqid());
    File::ensureDirectoryExists($this->compDir);
    Blade::anonymousComponentPath($this->compDir, 'v9');
});

afterEach(function (): void {
    if (class_exists(EncodedHtmlString::class)) {
        EncodedHtmlString::flushState();
    }
    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::flushState();
    app(BladeCompiler::class)->resetCaches();
    app(BladeRuntime::class)->clearCompiledPaths();
    app(BladeRuntime::class)->attachProfiler(null);
    app(BladeRuntime::class)->attachTraceRecorder(null);
    File::deleteDirectory($this->compDir);
});

it('matches Laravel e() across scalars, UTF-8, Htmlable, DeferringDisplayableValue, and live EncodedHtmlString::encodeUsing()', function (): void {
    $deferred = new class implements DeferringDisplayableValue
    {
        public function resolveDisplayableValue(): Htmlable
        {
            return new HtmlString('<em>raw</em>');
        }
    };

    $values = [
        'plain text',
        '<script>"a"&\'b\'</script>',
        "bad\xC3\x28utf8",
        42,
        3.14,
        null,
        new HtmlString('<b>ok</b>'),
        $deferred,
    ];

    foreach ($values as $v) {
        expect(BladeEscaper::escape($v))->toBe(e($v));
    }

    if (class_exists(EncodedHtmlString::class)) {
        EncodedHtmlString::encodeUsing(static fn ($val, bool $doubleEncode): string => '[CUSTOM:'.$val.']');
        expect(BladeEscaper::escape('hello'))->toBe('[CUSTOM:hello]')
            ->and(BladeEscaper::escape(7))->toBe('[CUSTOM:7]');

        EncodedHtmlString::flushState();
        expect(BladeEscaper::escape('<a>'))->toBe('&lt;a&gt;');
    }
});

it('provides ComponentSlot parity in BladeSlot with lazy attributes bag allocation', function (): void {
    $empty = new BladeSlot('Hello');

    expect($empty)->toBeInstanceOf(ComponentSlot::class)
        ->and($empty)->toBeInstanceOf(Htmlable::class)
        ->and($empty->toHtml())->toBe('Hello')
        ->and((string) $empty)->toBe('Hello')
        ->and($empty->isEmpty())->toBeFalse()
        ->and($empty->isNotEmpty())->toBeTrue()
        ->and(isset($empty->attributes))->toBeTrue()
        ->and($empty->attributes)->toBeInstanceOf(ComponentAttributeBag::class)
        ->and((string) $empty->attributes->merge(['class' => 'x']))->toBe('class="x"');

    $withAttrs = new BladeSlot('Title', ['class' => 'h1', 'id' => 'top']);
    expect((string) $withAttrs->attributes)->toBe('class="h1" id="top"')
        ->and((new BladeSlot(''))->isEmpty())->toBeTrue();
});

it('eliminates BladeAttributeBag allocations for simple merge/raw attribute echoes and keeps full Bag for complex uses', function (): void {
    $cardPath = $this->compDir.'/card.blade.php';
    File::put($cardPath, <<<'BLADE'
@props(['title' => 'Untitled'])
<article {{ $attributes->merge(['class' => 'card rounded-lg']) }}>
    <h3>{{ $title }}</h3>
    <div>{{ $slot }}</div>
</article>
BLADE);

    $rawPath = $this->compDir.'/raw-box.blade.php';
    File::put($rawPath, <<<'BLADE'
@props(['label' => 'X'])
<div {{ $attributes }}>{{ $label }}:{{ $slot }}</div>
BLADE);

    $complexPath = $this->compDir.'/complex.blade.php';
    File::put($complexPath, <<<'BLADE'
@props(['cls' => 'a'])
<div {{ $attributes->merge(['class' => 'card']) }} @if($attributes->has('id')) data-has-id="1" @endif>{{ $slot }}</div>
BLADE);

    $reassignedSlotPath = $this->compDir.'/slot-reassign.blade.php';
    File::put($reassignedSlotPath, <<<'BLADE'
@props(['title' => 'T'])
@php $slot = '<b>escaped</b>'; @endphp
<div>{{ $title }}:{{ $slot }}</div>
BLADE);

    $wrapper = new BladeWrapper(app('blade.compiler'));
    $cardPhp = $wrapper->wrap((string) File::get($cardPath), $cardPath);
    $rawPhp = $wrapper->wrap((string) File::get($rawPath), $rawPath);
    $complexPhp = $wrapper->wrap((string) File::get($complexPath), $complexPath);
    $reassignPhp = $wrapper->wrap((string) File::get($reassignedSlotPath), $reassignedSlotPath);

    expect($cardPhp)->toContain('BladeAttributeRenderer::renderWithClass($__attributes, \'card rounded-lg\')')
        ->and($cardPhp)->not->toContain('new \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag(')
        ->and($cardPhp)->toContain('echo $slot;')
        ->and($rawPhp)->toContain('BladeAttributeRenderer::renderRaw($__attributes)')
        ->and($rawPhp)->not->toContain('new \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag(')
        ->and($complexPhp)->toContain('new \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag($__attributes)')
        ->and($reassignPhp)->not->toContain('$slot->toHtml()')
        ->and($reassignPhp)->not->toContain('echo $slot;');

    // Byte-for-byte HTML parity vs stock Laravel Blade including key order, boolean/wire attrs, and reassigned $slot escaping.
    PagePerformance::optimize()->in($this->compDir);

    $cases = [
        '<x-v9::card title="Hi <x>" data-idx="{{ $idx }}" class="mt-2" wire:loading disabled>{{ $body }}</x-v9::card>',
        '<x-v9::raw-box label="L" id="r1" x-data :hidden="false" data-q=\'a"b\'>Inner</x-v9::raw-box>',
        '<x-v9::slot-reassign title="S">Ignored</x-v9::slot-reassign>',
    ];

    foreach ($cases as $tpl) {
        PagePerformance::disable();
        Artisan::call('view:clear');
        Component::flushCache();
        $stock = trim(Blade::render($tpl, ['idx' => 7, 'body' => '<em>ok</em>'], deleteCachedView: true));

        PagePerformance::enable();
        Artisan::call('view:clear');
        Component::flushCache();
        $opt = trim(Blade::render($tpl, ['idx' => 7, 'body' => '<em>ok</em>'], deleteCachedView: true));

        expect($opt)->toBe($stock);
    }

    // Direct renderWithClass parity on empty default class & special chars.
    $attrs = ['data-id' => '9', 'class' => 'extra', 'wire:model' => true, 'disabled' => false];
    expect(BladeAttributeBag::renderWithClass($attrs, 'base & "q"'))
        ->toBe((string) (new ComponentAttributeBag($attrs))->merge(['class' => 'base & "q"']))
        ->and(BladeAttributeBag::renderWithClass([], ''))
        ->toBe((string) (new ComponentAttributeBag([]))->merge(['class' => '']));
});

it('uses inline type-safe scalar memo fast-path for single-dynamic-attr memo components and preserves observer telemetry', function (): void {
    File::put($this->compDir.'/chip.blade.php', <<<'BLADE'
@perf(memo: true)
@props(['val' => 'NULL_DEFAULT', 'size' => 'sm'])
<span class="chip-{{ $size }}">{{ is_int($val) ? 'INT:'.$val : (is_bool($val) ? ($val ? 'TRUE' : 'FALSE') : (is_array($val) ? implode(',', $val) : 'STR:'.$val)) }}</span>
BLADE);

    PagePerformance::optimize()->in($this->compDir);

    $compiled = Blade::compileString('<x-v9::chip :val="$next()" size="lg" />');
    expect($compiled)->toContain('$__perfMv = $next();')
        ->and($compiled)->toContain('($__perfRt->memoStore->entries[$__perfMemoKey] ?? null)')
        ->and($compiled)->not->toContain('isset($__perfRt->memoStore->entries[$__perfMemoKey])')
        ->and(substr_count($compiled, '$next()'))->toBe(1);

    // Type-safety: 1, '1', true, false, null, '', >128-byte string, and array must NEVER collide.
    $inputs = [1, '1', true, false, null, '', str_repeat('x', 140), ['a', 'b'], 1, '1', true, ['a', 'b']];
    $cursor = 0;
    $next = static function () use ($inputs, &$cursor): mixed {
        return $inputs[$cursor++];
    };

    $profiler = new BladeProfiler;
    $recorder = new TraceRecorder;
    $recorder->startRequest('/memo-test', 'GET');

    /** @var BladeRuntime $runtime */
    $runtime = app(BladeRuntime::class);
    $runtime->attachProfiler($profiler);
    $runtime->attachTraceRecorder($recorder);

    $out = Blade::render('@for ($i = 0; $i < 12; $i++)<x-v9::chip :val="$next()" size="lg" />@endfor', ['next' => $next]);
    $trace = $recorder->finalize(responseBytes: 1_000, gzipBytes: 400, optimizerEnabled: true);

    expect($cursor)->toBe(12)
        ->and($out)->toContain('<span class="chip-lg">INT:1</span>')
        ->and($out)->toContain('<span class="chip-lg">STR:1</span>')
        ->and($out)->toContain('<span class="chip-lg">TRUE</span>')
        ->and($out)->toContain('<span class="chip-lg">FALSE</span>')
        ->and($out)->toContain('<span class="chip-lg">STR:NULL_DEFAULT</span>')
        ->and($out)->toContain('<span class="chip-lg">STR:</span>')
        ->and($out)->toContain('<span class="chip-lg">a,b</span>')
        ->and($profiler->totalRenders())->toBe(12)
        ->and($profiler->memoHitCount())->toBe(4)
        ->and($trace['total_components'])->toBe(12);
});

it('emits BladeEscaper::callablePhp() in FoldPlaceholderEngine for dynamic folded props and bound attributes with exact Blade parity', function (): void {
    File::put($this->compDir.'/fcard.blade.php', <<<'BLADE'
@props(['id', 'title' => 'Untitled', 'count' => 0])
<article {{ $attributes->merge(['class' => 'fcard']) }} data-id="{{ $id }}"><h3>{{ $title }}</h3><span>{{ $count }}</span></article>
BLADE);

    PagePerformance::optimize()->clear()->autoSafeFold(true)->in($this->compDir, compile: true, fold: true);
    app(BladeCompiler::class)->resetCaches();

    $tpl = '<x-v9::fcard :id="$id" :title="$title" :count="$count" :data-tag="$tag" :disabled="$disabled" :wire:loading="$loading" />';
    $compiled = Blade::compileString($tpl);
    $expectedEscaper = BladeEscaper::callablePhp();

    expect($compiled)->toContain('echo '.$expectedEscaper.'($id);')
        ->and($compiled)->toContain('echo '.$expectedEscaper.'((($title) ?? (\'Untitled\')));')
        ->and($compiled)->toContain('echo '.$expectedEscaper.'((($count) ?? (0)));')
        ->and($compiled)->toContain('echo '.$expectedEscaper.'($__perfAttr === true ?')
        ->and($compiled)->not->toContain('echo e(');

    $deferred = new class implements DeferringDisplayableValue
    {
        public function resolveDisplayableValue(): Htmlable
        {
            return new HtmlString('<em>deferred</em>');
        }
    };

    $datasets = [
        ['id' => 1, 'title' => '<script>"a"&\'b\'</script>', 'count' => 42, 'tag' => 'x"y<z', 'disabled' => true, 'loading' => true],
        ['id' => 2, 'title' => new HtmlString('<b>safe</b>'), 'count' => 3.14, 'tag' => null, 'disabled' => false, 'loading' => false],
        ['id' => 3, 'title' => $deferred, 'count' => null, 'tag' => 'ok', 'disabled' => null, 'loading' => true],
    ];

    foreach ($datasets as $vars) {
        PagePerformance::disable();
        Artisan::call('view:clear');
        Component::flushCache();
        $stock = trim(Blade::render($tpl, $vars, deleteCachedView: true));

        PagePerformance::enable();
        Artisan::call('view:clear');
        Component::flushCache();
        $opt = trim(Blade::render($tpl, $vars, deleteCachedView: true));

        expect($opt)->toBe($stock);
    }

    if (class_exists(EncodedHtmlString::class)) {
        EncodedHtmlString::encodeUsing(static fn ($val, bool $doubleEncode): string => '[ENC:'.$val.']');
        $customOut = trim(Blade::render($tpl, ['id' => 9, 'title' => 'hi', 'count' => 7, 'tag' => 't', 'disabled' => false, 'loading' => false], deleteCachedView: true));
        EncodedHtmlString::flushState();

        expect($customOut)->toContain('data-id="[ENC:9]"')
            ->and($customOut)->toContain('<h3>[ENC:hi]</h3>')
            ->and($customOut)->toContain('<span>[ENC:7]</span>')
            ->and($customOut)->toContain('data-tag="[ENC:t]"');
    }

    // Custom Blade echo format ($standardEcho = false) must fall back to Laravel's configured echo format.
    $bladeCompiler = app('blade.compiler');
    $bladeCompiler->setEchoFormat('strtoupper(e(%s))');

    try {
        app(BladeCompiler::class)->resetCaches();
        $customCompiled = Blade::compileString($tpl);
        expect($customCompiled)->toContain('strtoupper(e($id))')
            ->and($customCompiled)->not->toContain($expectedEscaper);
    } finally {
        $bladeCompiler->setEchoFormat('e(%s)');
    }
});

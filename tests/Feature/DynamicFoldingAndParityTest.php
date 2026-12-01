<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Olgun\PagePerformance\Blade\BladeAttributeBag;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\DirectiveStackGuard;
use Olgun\PagePerformance\Blade\FoldManifest;
use Olgun\PagePerformance\Blade\FoldSafePropAnalyzer;
use Olgun\PagePerformance\PagePerformance;

beforeEach(function (): void {
    Artisan::call('view:clear');
    $this->compDir = storage_path('framework/testing-v05-'.uniqid());
    File::ensureDirectoryExists($this->compDir);
    Blade::anonymousComponentPath($this->compDir, 'v5');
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

it('folds dynamic pass-through attributes and dynamic slots with zero runtime function call and exact boolean semantics', function (): void {
    File::put($this->compDir.'/btn.blade.php', <<<'BLADE'
@perf(fold: true)
<button {{ $attributes->merge(['class' => 'btn']) }}>{{ $slot }}</button>
BLADE);

    $tpl = '<x-v5::btn :id="$id" :disabled="$isDisabled" :wire:loading="$loading" :x-data="$alpine" data-note="Hi {{ $who }}">{{ $label }}</x-v5::btn>';
    $compiled = Blade::compileString($tpl);

    // Folded completely: no compiled function invocation and no outer ob_start on static-starting HTML.
    expect($compiled)->not->toContain('perf_blade_')
        ->and($compiled)->toContain('<button');

    $htmlTrue = Blade::render($tpl, [
        'id' => 'save-btn',
        'isDisabled' => true,
        'loading' => true,
        'alpine' => true,
        'who' => 'Ada',
        'label' => 'Save',
    ]);

    expect($htmlTrue)->toContain('id="save-btn"')
        ->and($htmlTrue)->toContain('disabled="disabled"')
        ->and($htmlTrue)->toContain('wire:loading=""')
        ->and($htmlTrue)->toContain('x-data=""')
        ->and($htmlTrue)->toContain('data-note="Hi Ada"')
        ->and($htmlTrue)->toContain('>Save</button>');

    $htmlFalse = Blade::render($tpl, [
        'id' => null,
        'isDisabled' => false,
        'loading' => false,
        'alpine' => false,
        'who' => 'Grace',
        'label' => 'Cancel',
    ]);

    expect($htmlFalse)->not->toContain('id=')
        ->and($htmlFalse)->not->toContain('disabled=')
        ->and($htmlFalse)->not->toContain('wire:loading')
        ->and($htmlFalse)->not->toContain('x-data')
        ->and($htmlFalse)->toContain('data-note="Hi Grace"')
        ->and($htmlFalse)->toContain('>Cancel</button>');
});

it('skips runtime ob_start for static slots inside dynamically-folded components', function (): void {
    File::put($this->compDir.'/badge.blade.php', <<<'BLADE'
@perf(fold: true)
<span {{ $attributes->merge(['class' => 'badge']) }}>{{ $slot }}</span>
BLADE);

    $compiled = Blade::compileString('<x-v5::badge :id="$id">Static Label</x-v5::badge>');

    expect($compiled)->not->toContain('perf_blade_')
        ->and($compiled)->not->toContain('ob_start')
        ->and($compiled)->toContain('Static Label');

    $html = Blade::render('<x-v5::badge :id="$id">Static Label</x-v5::badge>', ['id' => 'b-1']);
    expect($html)->toContain('id="b-1"')
        ->and($html)->toContain('Static Label');
});

it('respects safe and unsafe fold options and autoSafeFold prop inference', function (): void {
    File::put($this->compDir.'/safe-explicit.blade.php', <<<'BLADE'
@perf(fold: true, safe: ['title'])
@props(['title', 'variant' => 'primary'])
<div class="box box-{{ $variant }}"><h3>{{ $title }}</h3>{{ $slot }}</div>
BLADE);

    File::put($this->compDir.'/auto-safe.blade.php', <<<'BLADE'
@perf(fold: true)
@props(['title'])
<div class="auto"><h3>{{ $title }}</h3></div>
BLADE);

    File::put($this->compDir.'/branching-prop.blade.php', <<<'BLADE'
@perf(fold: true)
@props(['variant' => 'primary'])
<div class="@if($variant === 'danger') red @else blue @endif">Alert</div>
BLADE);

    File::put($this->compDir.'/unsafe-attrs.blade.php', <<<'BLADE'
@perf(fold: true, unsafe: ['attributes'])
<div {{ $attributes }}>Body</div>
BLADE);

    File::put($this->compDir.'/unsafe-slot.blade.php', <<<'BLADE'
@perf(fold: true, unsafe: ['slot'])
<div>{{ $slot }}</div>
BLADE);

    // Explicit safe: ['title'] folds with dynamic :title, but NOT with dynamic :variant.
    expect(Blade::compileString('<x-v5::safe-explicit :title="$t" variant="dark">Hi</x-v5::safe-explicit>'))
        ->not->toContain('perf_blade_')
        ->and(Blade::compileString('<x-v5::safe-explicit :title="$t" :variant="$v">Hi</x-v5::safe-explicit>'))
        ->toContain('perf_blade_');

    // Without autoSafeFold, dynamic :title on @props(['title']) falls back to compiled function.
    expect(Blade::compileString('<x-v5::auto-safe :title="$t" />'))->toContain('perf_blade_');

    // With autoSafeFold(true), pass-through @props(['title']) folds automatically,
    // while branching @props(['variant']) still stays compiled!
    PagePerformance::autoSafeFold(true);

    expect(FoldSafePropAnalyzer::safeProps((string) File::get($this->compDir.'/auto-safe.blade.php'), ['title' => ['hasDefault' => false, 'defaultPhp' => 'null']]))
        ->toBe(['title'])
        ->and(FoldSafePropAnalyzer::safeProps((string) File::get($this->compDir.'/branching-prop.blade.php'), ['variant' => ['hasDefault' => true, 'defaultPhp' => "'primary'"]]))
        ->toBe([])
        ->and(Blade::compileString('<x-v5::auto-safe :title="$t" />'))->not->toContain('perf_blade_')
        ->and(Blade::compileString('<x-v5::branching-prop :variant="$v" />'))->toContain('perf_blade_')
        ->and(Blade::render('<x-v5::auto-safe :title="$t" />', ['t' => 'Hello Auto']))->toContain('<h3>Hello Auto</h3>');

    // unsafe: ['attributes'] blocks dynamic pass-through attrs; unsafe: ['slot'] blocks non-empty slot.
    expect(Blade::compileString('<x-v5::unsafe-attrs :id="$id" />'))->toContain('perf_blade_')
        ->and(Blade::compileString('<x-v5::unsafe-slot>Non-empty</x-v5::unsafe-slot>'))->toContain('perf_blade_');
});

it('passes dynamic props into @unblaze scope and preserves @verbatim blocks during folding', function (): void {
    File::put($this->compDir.'/dynamic-unblaze.blade.php', <<<'BLADE'
@perf(fold: true, safe: ['heading'])
@props(['heading'])
<section>
    <h2>{{ $heading }}</h2>
    @verbatim<span class="client">{{ vueVar }}</span>@endverbatim
    @unblaze(scope: ['h' => $heading])
        <p>{{ strtoupper($scope['h']) }}</p>
    @endunblaze
</section>
BLADE);

    $tpl = '<x-v5::dynamic-unblaze :heading="$title" />';
    expect(Blade::compileString($tpl))->not->toContain('perf_blade_');

    $html = Blade::render($tpl, ['title' => 'dashboard']);

    expect($html)->toContain('<h2>dashboard</h2>')
        ->and($html)->toContain('<span class="client">{{ vueVar }}</span>')
        ->and($html)->toContain('<p>DASHBOARD</p>');
});

it('escapes XSS payloads in dynamic folded attributes and props', function (): void {
    File::put($this->compDir.'/esc-box.blade.php', <<<'BLADE'
@perf(fold: true, safe: ['label'])
@props(['label'])
<div {{ $attributes }} data-label="{{ $label }}">{{ $label }}</div>
BLADE);

    $tpl = '<x-v5::esc-box :label="$evil" :title="$evil" />';
    expect(Blade::compileString($tpl))->not->toContain('perf_blade_');

    $html = Blade::render($tpl, ['evil' => '"><script>alert(1)</script>']);

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
});

it('refuses to fold components with conditional slots wrapped in directives', function (): void {
    File::put($this->compDir.'/modal.blade.php', <<<'BLADE'
@perf(fold: true)
<div class="modal">
    @isset($header)<header>{{ $header }}</header>@endisset
    <main>{{ $slot }}</main>
</div>
BLADE);

    $tpl = <<<'BLADE'
<x-v5::modal>
    @if($showHeader)
        <x-slot:header>Dynamic Header</x-slot:header>
    @endif
    Body
</x-v5::modal>
BLADE;

    expect(DirectiveStackGuard::hasConditionalSlots('@if($showHeader)<x-slot:header>Top</x-slot:header>@endif'))->toBeTrue()
        ->and(DirectiveStackGuard::hasConditionalSlots('<x-slot:header>@if($ok)Top@endif</x-slot:header>'))->toBeFalse()
        ->and(Blade::compileString($tpl))->not->toContain('<div class="modal">')
        ->and(Blade::render($tpl, ['showHeader' => true]))->toContain('<header>Dynamic Header</header>')
        ->and(Blade::render($tpl, ['showHeader' => false]))->not->toContain('<header>');
});

it('tracks folded child dependencies and invalidates stale compiled parent views automatically', function (): void {
    $childPath = $this->compDir.'/footer-note.blade.php';
    File::put($childPath, "@perf(fold: true)\n<footer>Version One</footer>");

    $parentPath = $this->compDir.'/parent-page.blade.php';
    File::put($parentPath, '<div><x-v5::footer-note /></div>');

    $compiler = app('blade.compiler');
    $compiler->compile($parentPath);
    $compiledPath = $compiler->getCompiledPath($parentPath);
    $compiledContent = (string) File::get($compiledPath);

    expect($compiledContent)->toContain('[PerfFoldVersion]:'.FoldManifest::COMPILED_VERSION)
        ->and($compiledContent)->toContain('[PerfFolded]:v5::footer-note|')
        ->and($compiledContent)->toContain('<footer>Version One</footer>');

    $manifest = new FoldManifest;
    expect($manifest->isCompiledViewExpired($compiledPath))->toBeFalse();

    // Touch child component with a newer mtime and updated markup.
    File::put($childPath, "@perf(fold: true)\n<footer>Version Two</footer>");
    touch($childPath, time() + 10);

    $freshManifest = new FoldManifest;
    expect($freshManifest->isCompiledViewExpired($compiledPath))->toBeTrue();

    // Recompile after detecting expiration -> parent picks up Version Two.
    $compiler->compile($parentPath);
    expect((string) File::get($compiledPath))->toContain('<footer>Version Two</footer>');
});

it('supports @class, @style, :attributes merging, kebab-case @aware, and explicit/kebab slots', function (): void {
    File::put($this->compDir.'/wrapper.blade.php', <<<'BLADE'
@perf
@props(['tone' => 'slate'])
<div {{ $attributes->merge(['class' => 'wrap']) }}>{{ $slot }}</div>
BLADE);

    File::put($this->compDir.'/outer-field.blade.php', <<<'BLADE'
@perf
@props(['fieldSize' => 'md'])
<div class="field">{{ $slot }}</div>
BLADE);

    File::put($this->compDir.'/inner-input.blade.php', <<<'BLADE'
@perf
@aware(['fieldSize' => 'sm'])
<input data-size="{{ $fieldSize }}" {{ $attributes }}>
BLADE);

    File::put($this->compDir.'/panel.blade.php', <<<'BLADE'
@perf
<section>
    @isset($headerActions)<div class="actions">{{ $headerActions }}</div>@endisset
    <div class="content">{{ $slot }}</div>
</section>
BLADE);

    $classTpl = '<x-v5::wrapper class="base" @class([\'is-on\' => $on]) @style([\'color: red\' => $on])>Hi</x-v5::wrapper>';
    expect(Blade::compileString($classTpl))->toContain('perf_blade_');

    $classHtml = Blade::render($classTpl, ['on' => true]);
    expect($classHtml)->toContain('wrap base is-on')
        ->and($classHtml)->toContain('color: red;');

    // :attributes forwarding merges class instead of overwriting (matches Laravel ComponentAttributeBag order).
    $forwardHtml = Blade::render('<x-v5::wrapper :attributes="$bag" class="extra">Go</x-v5::wrapper>', [
        'bag' => new BladeAttributeBag(['class' => 'from-parent', 'data-x' => '1']),
    ]);
    expect($forwardHtml)->toContain('wrap extra from-parent')
        ->and($forwardHtml)->toContain('data-x="1"');

    // Kebab-case @aware inheritance: field-size="xl" -> $fieldSize === 'xl'.
    $awareHtml = Blade::render('<x-v5::outer-field field-size="xl"><x-v5::inner-input /></x-v5::outer-field>');
    expect($awareHtml)->toContain('data-size="xl"');

    // Explicit <x-slot:slot> and short-syntax kebab-case <x-slot:header-actions>.
    $slotHtml = Blade::render(<<<'BLADE'
<x-v5::panel>
    <x-slot:header-actions><button>Edit</button></x-slot:header-actions>
    <x-slot:slot>Explicit Body</x-slot:slot>
</x-v5::panel>
BLADE);
    expect($slotHtml)->toContain('<div class="actions"><button>Edit</button></div>')
        ->and($slotHtml)->toContain('<div class="content">Explicit Body</div>');
});

it('preserves full ComponentAttributeBag parity in collection-free BladeAttributeBag', function (): void {
    $bag = new BladeAttributeBag([
        'class' => 'text-sm',
        'style' => 'color: blue',
        'wire:model' => 'name',
        'data-id' => '42',
        'disabled' => true,
        'hidden' => false,
    ]);

    $merged = $bag->merge([
        'class' => 'font-bold',
        'style' => 'margin: 0',
        'data-role' => $bag->prepends('btn'),
    ])->class(['active' => true, 'inactive' => false])->style(['display: block' => true]);

    expect((string) $merged)->toContain('class="active font-bold text-sm"')
        ->and((string) $merged)->toContain('style="display: block; margin: 0; color: blue;"')
        ->and((string) $merged)->toContain('data-role="btn"')
        ->and((string) $merged)->toContain('disabled="disabled"')
        ->and((string) $merged)->not->toContain('hidden')
        ->and($bag->whereStartsWith('wire:')->all())->toBe(['wire:model' => 'name'])
        ->and($bag->whereDoesntStartWith(['wire:', 'data-'])->has('class'))->toBeTrue()
        ->and($bag->whereDoesntStartWith(['wire:', 'data-'])->has('wire:model'))->toBeFalse();
});

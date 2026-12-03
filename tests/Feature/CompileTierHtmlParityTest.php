<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\Blade\BladeAttributeBag;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Console\CheckBladeParity;
use Olgun\PagePerformance\PagePerformance;

beforeEach(function (): void {
    Artisan::call('view:clear');
    $this->compDir = storage_path('framework/testing-parity-'.uniqid());
    $this->partialDir = $this->compDir.'/partials';
    File::ensureDirectoryExists($this->partialDir);
    Blade::anonymousComponentPath($this->compDir, 'p');
    view()->addNamespace('parity', $this->partialDir);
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

/**
 * Render `$template` with standard Blade (optimizer OFF) and with compile-tier
 * optimization ON, returning `[bladeHtml, compiledHtml, compiledPhp]`.
 *
 * @param  array<string, mixed>  $data
 * @return array{0: string, 1: string, 2: string}
 */
function renderBothModes(string $compDir, string $template, array $data = []): array
{
    $hostView = $compDir.'/host-'.md5($template).'.blade.php';
    File::put($hostView, $template);

    PagePerformance::disable();
    PagePerformance::flushState();
    Artisan::call('view:clear');
    app('view')->flushFinderCache();
    $bladeHtml = view()->file($hostView, $data)->render();

    PagePerformance::enable();
    PagePerformance::optimize()->clear();
    PagePerformance::optimize()->in($compDir);
    PagePerformance::flushState();
    Artisan::call('view:clear');
    app('view')->flushFinderCache();
    $compiledPhp = Blade::compileString($template);
    $compiledHtml = view()->file($hostView, $data)->render();

    return [$bladeHtml, $compiledHtml, $compiledPhp];
}

it('case 1: preserves loop variables and single-line @php inside nested <x-slot:trigger> with @include', function (): void {
    File::put($this->compDir.'/panel.blade.php', <<<'BLADE'
@props(['title' => 'Panel'])
<section class="panel">
    @isset($header)<header>{{ $header }}</header>@endisset
    <div class="body">{{ $slot }}</div>
</section>
BLADE);

    File::put($this->compDir.'/side-sheet.blade.php', <<<'BLADE'
<div class="sheet">
    @isset($badge)<span class="badge">{{ $badge }}</span>@endisset
    @isset($trigger)<div class="trigger">{{ $trigger }}</div>@endisset
    <div class="content">{{ $slot }}</div>
</div>
BLADE);

    File::put($this->partialDir.'/member.blade.php', '<span class="avatar" data-init="{{ $initials }}">{{ $member[\'name\'] }}</span>');

    $template = <<<'BLADE'
<x-p::panel title="Team">
    <x-slot:header>Members</x-slot:header>
    @foreach ($members as $member)
        @php($initials = mb_substr($member['name'], 0, 1))
        <x-p::side-sheet>
            <x-slot:badge>Pro</x-slot:badge>
            <x-slot:trigger>
                @include('parity::member', ['member' => $member, 'initials' => $initials])
            </x-slot:trigger>
            Details for {{ $member['name'] }}
        </x-p::side-sheet>
    @endforeach
</x-p::panel>
BLADE;

    [$bladeHtml, $compiledHtml, $compiledPhp] = renderBothModes($this->compDir, $template, [
        'members' => [
            ['name' => 'Ada'],
            ['name' => 'Grace'],
        ],
    ]);

    expect($compiledPhp)->toContain('perf_blade_')
        ->and($compiledHtml)->toBe($bladeHtml)
        ->and($compiledHtml)->toContain('data-init="A">Ada</span>')
        ->and($compiledHtml)->toContain('data-init="G">Grace</span>');
});

it('case 2: preserves conditional slots, nested slots, @props null fallback, and non-@props attributes', function (): void {
    File::put($this->compDir.'/board-card.blade.php', <<<'BLADE'
@props(['showDrag' => true, 'showStyle' => true])
<article class="card">
    @if ($showDrag)<button class="drag">Drag</button>@endif
    @if ($showStyle)<button class="style">Style</button>@endif
    @if (isset($actions))<div class="actions">{{ $actions }}</div>@endif
    @if ($slot->isNotEmpty())<div class="body">{{ $slot }}</div>@endif
</article>
BLADE);

    File::put($this->compDir.'/plain-box.blade.php', <<<'BLADE'
<div {{ $attributes->merge(['class' => 'plain']) }}>
    @if (isset($showHandle) && $showHandle)<span class="handle">H</span>@endif
    @if (isset($title))<h3>{{ $title }}</h3>@endif
    {{ $slot }}
</div>
BLADE);

    File::put($this->compDir.'/outer-wrap.blade.php', <<<'BLADE'
<section class="wrap">
    @isset($top)<div class="top">{{ $top }}</div>@endisset
    <div class="main">{{ $slot }}</div>
</section>
BLADE);

    // 2a. Conditional named slot toggled false vs true + @props null fallback vs false.
    $tplConditional = <<<'BLADE'
<x-p::board-card :show-drag="$drag" :show-style="$style">
    @if ($hasActions)
        <x-slot:actions><button>Menu</button></x-slot:actions>
    @endif
    @if ($hasBody) Card body @endif
</x-p::board-card>
BLADE;

    foreach ([
        ['drag' => null, 'style' => false, 'hasActions' => false, 'hasBody' => true],
        ['drag' => false, 'style' => null, 'hasActions' => true, 'hasBody' => false],
    ] as $vars) {
        [$bladeHtml, $compiledHtml] = renderBothModes($this->compDir, $tplConditional, $vars);
        expect($compiledHtml)->toBe($bladeHtml);
    }

    // 2b. Component WITHOUT @props exposes camelCase attributes as local variables.
    $tplPlain = '<x-p::plain-box :show-handle="true" title="Sprint" data-id="7">Body</x-p::plain-box>';
    [$bladePlain, $compiledPlain, $compiledPlainPhp] = renderBothModes($this->compDir, $tplPlain);

    expect($compiledPlainPhp)->toContain('perf_blade_')
        ->and($compiledPlain)->toBe($bladePlain)
        ->and($compiledPlain)->toContain('<span class="handle">H</span>')
        ->and($compiledPlain)->toContain('<h3>Sprint</h3>');

    // 2c. Nested <x-slot> inside a slot does not truncate the outer slot.
    $tplNestedSlot = <<<'BLADE'
<x-p::outer-wrap>
    <x-slot:top>
        <x-p::board-card>
            <x-slot:actions><button>InnerAction</button></x-slot:actions>
            InnerBody
        </x-p::board-card>
    </x-slot:top>
    OuterBody
</x-p::outer-wrap>
BLADE;
    [$bladeNested, $compiledNested, $compiledNestedPhp] = renderBothModes($this->compDir, $tplNestedSlot);

    expect($compiledNestedPhp)->toContain('perf_blade_')
        ->and($compiledNested)->toBe($bladeNested)
        ->and($compiledNested)->toContain('InnerAction')
        ->and($compiledNested)->toContain('OuterBody');
});

it('case 3: preserves bound attribute escaping for Tailwind arbitrary selectors while keeping static attrs and @props raw', function (): void {
    File::put($this->compDir.'/arb-box.blade.php', <<<'BLADE'
@props(['label' => ''])
<div {{ $attributes->merge(['class' => 'base']) }}>
    @isset($header)<header {{ $header->attributes }}>{{ $header }}</header>@endisset
    <span>{{ $label }}</span>
    {{ $slot }}
</div>
BLADE);

    $selector = '[&_.x]:min-h-11 [&_button:has(>.x)]:w-full';
    $template = <<<'BLADE'
<x-p::arb-box @class(['[&_.x]:min-h-11', '[&_button:has(>.x)]:w-full']) :label="$label" :data-expr="$expr">
    <x-slot:header :class="$sel">Head</x-slot:header>
    Bound
</x-p::arb-box>
<x-p::arb-box class="[&_.x]:min-h-11 [&_button:has(>.x)]:w-full" label="A & B">Static</x-p::arb-box>
<x-p::arb-box :attributes="$bag" :class="$sel">Forwarded</x-p::arb-box>
BLADE;

    [$bladeHtml, $compiledHtml, $compiledPhp] = renderBothModes($this->compDir, $template, [
        'label' => 'A & B',
        'expr' => 'x > 1 & y < 2',
        'sel' => $selector,
        'bag' => new BladeAttributeBag(['class' => '[&amp;_.p]:p-2', 'data-parent' => 'ok']),
    ]);

    expect($compiledPhp)->toContain('perf_blade_')
        ->and($compiledHtml)->toBe($bladeHtml)
        ->and($compiledHtml)->toContain('class="base [&amp;_.x]:min-h-11 [&amp;_button:has(&gt;.x)]:w-full"')
        ->and($compiledHtml)->toContain('class="base [&_.x]:min-h-11 [&_button:has(>.x)]:w-full"')
        ->and($compiledHtml)->toContain('<span>A &amp; B</span>')
        ->and($compiledHtml)->not->toContain('&amp;amp;');
});

it('case 4: keeps merged class spacing, attribute order, and leading/trailing whitespace byte-identical to standard Blade', function (): void {
    File::put($this->compDir.'/spaced.blade.php', <<<'BLADE'
@props(['show' => true, 'extra' => ''])

@if ($show)
    <div {{ $attributes->class(['base', $extra, 'end'])->merge(['type' => 'button']) }}>
        <!--[if BLOCK]><![endif]--><span>{{ $slot }}</span><!--[if ENDBLOCK]><![endif]-->
    </div>
@endif
BLADE);

    $template = '<x-p::spaced id="btn-1" class="caller">Click</x-p::spaced>';
    [$bladeHtml, $compiledHtml, $compiledPhp] = renderBothModes($this->compDir, $template);

    expect($compiledPhp)->toContain('perf_blade_')
        ->and($compiledHtml)->toBe($bladeHtml)
        ->and($compiledHtml)->toContain('base  end caller');
});

it('runs perf:blade-parity CLI with strict byte-for-byte pass, JSON output, volatile normalization, and diff detection', function (): void {
    File::put($this->compDir.'/page-card.blade.php', <<<'BLADE'
@props(['heading' => 'Default'])
<section {{ $attributes->merge(['class' => 'card']) }}>
    <h1>{{ $heading }}</h1>
    <input type="hidden" name="_token" value="{{ \Illuminate\Support\Str::random(16) }}">
    <div wire:id="lw-{{ \Illuminate\Support\Str::random(8) }}" wire:snapshot="{&quot;id&quot;:&quot;{{ \Illuminate\Support\Str::random(8) }}&quot;}">{{ $slot }}</div>
</section>
BLADE);

    PagePerformance::optimize()->in($this->compDir);

    Route::get('/parity-ok', fn (): string => Blade::render(
        '<x-p::page-card heading="Parity" @class(["[&_.x]:min-h-11"])>Hello</x-p::page-card>'
    ));

    Route::get('/parity-diff', function (): string {
        $marker = PagePerformance::isEnabled() ? 'OPT-ONLY' : 'BLADE-ONLY';

        return '<div>'.$marker.'</div>';
    });

    Route::get('/parity-ws', function (): string {
        return PagePerformance::isEnabled()
            ? '<div><span>Tight</span></div>'
            : "<div>\n    <span>Tight</span>\n</div>";
    });

    $exitPass = Artisan::call('perf:blade-parity', ['urls' => ['/parity-ok'], '--json' => true]);
    $passJson = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($exitPass)->toBe(0)
        ->and($passJson['passed'])->toBeTrue()
        ->and($passJson['results'][0]['equal'])->toBeTrue();

    // Strict mode catches whitespace diffs; --ignore-whitespace passes them.
    expect(Artisan::call('perf:blade-parity', ['urls' => ['/parity-ws'], '--json' => true]))->toBe(1)
        ->and(Artisan::call('perf:blade-parity', ['urls' => ['/parity-ws'], '--ignore-whitespace' => true, '--json' => true]))->toBe(0);

    $exitDiff = Artisan::call('perf:blade-parity', ['urls' => ['/parity-ok', '/parity-diff'], '--json' => true]);
    $diffJson = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($exitDiff)->toBe(1)
        ->and($diffJson['passed'])->toBeFalse()
        ->and($diffJson['results'][0]['equal'])->toBeTrue()
        ->and($diffJson['results'][1]['equal'])->toBeFalse()
        ->and($diffJson['results'][1]['first_diff_offset'])->toBe(5)
        ->and($diffJson['results'][1]['blade_excerpt'])->toContain('BLADE-ONLY')
        ->and($diffJson['results'][1]['optimized_excerpt'])->toContain('OPT-ONLY');
});

it('removes plain HTML comments with --ignore-comments and keeps Livewire morph markers', function (): void {
    $html = "<div><!-- section --><!--[if BLOCK]><![endif]--><p>A</p><!--[endif]--><!--\n multi\n--></div>";

    expect(CheckBladeParity::normalizeHtml($html, ignoreComments: true))
        ->toBe('<div><!--[if BLOCK]><![endif]--><p>A</p><!--[endif]--></div>')
        ->and(CheckBladeParity::normalizeHtml($html))->toBe($html);

    Route::get('/parity-comments', fn (): string => PagePerformance::isEnabled()
        ? '<div><!--[if BLOCK]><![endif]--><p>A</p><!--[if ENDBLOCK]><![endif]--></div>'
        : '<div><!-- card --><!--[if BLOCK]><![endif]--><p>A</p><!--[if ENDBLOCK]><![endif]--></div>');

    Route::get('/parity-marker-lost', fn (): string => PagePerformance::isEnabled()
        ? '<div><p>A</p></div>'
        : '<div><!--[if BLOCK]><![endif]--><p>A</p></div>');

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/parity-comments'], '--json' => true]))->toBe(1);

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/parity-comments'], '--ignore-comments' => true, '--json' => true]))->toBe(0);
    $json = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($json['ignore_comments'])->toBeTrue()
        ->and(Artisan::call('perf:blade-parity', ['urls' => ['/parity-marker-lost'], '--ignore-comments' => true, '--json' => true]))->toBe(1);
});

it('applies parity_ignore_patterns to random IDs, skips invalid entries, and still reports a real diff', function (): void {
    config()->set('page-performance.parity_ignore_patterns', [
        '/\bid="widget-[A-Za-z0-9]+"/' => 'id="widget-__RANDOM__"',
        '/(unclosed' => 'x',
        '/ok/' => ['not-a-string'],
    ]);

    Route::get('/parity-random-id', fn (): string => '<div id="widget-'.\Illuminate\Support\Str::random(6).'">Same</div>');

    Route::get('/parity-random-id-diff', fn (): string => '<div id="widget-'.\Illuminate\Support\Str::random(6).'">'
        .(PagePerformance::isEnabled() ? 'Optimized' : 'Blade').'</div>');

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/parity-random-id'], '--json' => true]))->toBe(0);
    $json = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($json['ignore_patterns'])->toBe(1)
        ->and($json['invalid_ignore_patterns'])->toBe(['/(unclosed', '/ok/']);

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/parity-random-id-diff'], '--json' => true]))->toBe(1);
    $diff = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);

    expect($diff['results'][0]['blade_excerpt'])->toContain('widget-__RANDOM__">Blade')
        ->and($diff['results'][0]['optimized_excerpt'])->toContain('widget-__RANDOM__">Optimized');

    config()->set('page-performance.parity_ignore_patterns', []);

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/parity-random-id'], '--json' => true]))->toBe(1);

    expect(Artisan::call('perf:blade-parity', ['urls' => ['/parity-random-id']]))->toBe(1)
        ->and(Artisan::output())->toContain('DIFF');
});

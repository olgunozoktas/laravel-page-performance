<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\View\ComponentAttributeBag;
use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\PagePerformance;

beforeEach(function (): void {
    $this->compDir = storage_path('framework/testing-callsite-'.uniqid());
    File::ensureDirectoryExists($this->compDir);
    Blade::anonymousComponentPath($this->compDir, 'cs');
    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::flushState();
});

afterEach(function (): void {
    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::flushState();
    app(BladeCompiler::class)->resetCaches();
    app(BladeRuntime::class)->clearCompiledPaths();
    File::deleteDirectory($this->compDir);
});

/**
 * Render `$template` with standard Blade and with the optimizer, and return
 * `[bladeHtml, optimizedHtml, optimizedCallSitePhp]`.
 *
 * @param  array<string, mixed>  $data
 * @return array{0: string, 1: string, 2: string}
 */
function renderCallSiteBothModes(string $compDir, string $template, array $data): array
{
    $host = $compDir.'/host-'.md5($template).'.blade.php';
    File::put($host, $template);

    PagePerformance::disable();
    PagePerformance::flushState();
    Artisan::call('view:clear');
    app('view')->flushFinderCache();
    $blade = view()->file($host, $data)->render();

    PagePerformance::enable();
    PagePerformance::optimize()->clear();
    PagePerformance::optimize()->in($compDir, compile: true, memo: false, fold: false);
    PagePerformance::flushState();
    app(BladeCompiler::class)->resetCaches();
    Artisan::call('view:clear');
    app('view')->flushFinderCache();
    $php = Blade::compileString($template);
    $optimized = view()->file($host, $data)->render();

    return [$blade, $optimized, $php];
}

const CALLSITE_BADGE = <<<'BLADE'
@props(['label' => '', 'dataTone' => 'gray', 'size' => null])
<span {{ $attributes->merge(['class' => 'badge badge-'.$dataTone]) }}>{{ $label }}{{ $size ?? '-' }}</span>
BLADE;

it('sanitizes bound non-prop keys at the call site, passes no bound keys, and keeps exact parity', function (): void {
    File::put($this->compDir.'/badge.blade.php', CALLSITE_BADGE);

    $data = ['name' => 'Ada "<b>&amp;</b>"', 'tone' => 'x"y', 'title' => '<i>T&C</i>', 'cls' => 'w-4 "h"'];
    [$blade, $optimized, $php] = renderCallSiteBothModes(
        $this->compDir,
        '<div><x-cs::badge :label="$name" :data-tone="$tone" id="b1" :title="$title" :class="$cls" :size="null" /></div>',
        $data,
    );

    expect($optimized)->toBe($blade)
        ->and($blade)->toContain('&lt;i&gt;T&amp;C&lt;/i&gt;')
        ->and($php)->toContain("'title' => \\Illuminate\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\$title)")
        ->and($php)->toContain("'class' => \\Illuminate\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\$cls)")
        ->and($php)->toContain("'label' => \$name, 'data-tone' => \$tone")
        ->and($php)->not->toContain("'label' => true")
        ->and($php)->toContain(', [], null); } else {');
});

it('keeps the general bound-key path for a forward, a repeated key, and a component without @props', function (): void {
    File::put($this->compDir.'/badge.blade.php', CALLSITE_BADGE);
    File::put($this->compDir.'/plain.blade.php', '<em {{ $attributes }}>{{ $title }}</em>');

    $data = ['name' => 'A&B', 'title' => '<i>x</i>', 'cls' => 'c"d', 'bag' => new ComponentAttributeBag(['data-x' => 'y&z'])];

    foreach ([
        '<x-cs::badge :label="$name" :attributes="$bag" :title="$title" />',
        '<x-cs::badge :label="$name" id="first" :id="$cls" :title="$title" />',
        '<x-cs::plain :title="$title" id="p" />',
    ] as $template) {
        [$blade, $optimized, $php] = renderCallSiteBothModes($this->compDir, '<div>'.$template.'</div>', $data);

        expect($optimized)->toBe($blade)
            ->and($php)->not->toContain('sanitizeComponentAttribute(')
            ->and($php)->toMatch('/, null, \[[^\]]+ => true[^\]]*\]\); \} else \{/');
    }
});

it('keeps the general path for a call that spreads {{ $attributes }}', function (): void {
    File::put($this->compDir.'/badge.blade.php', CALLSITE_BADGE);

    $bag = new ComponentAttributeBag(['id' => 'q1', 'data-x' => 'y']);

    [, , $php] = renderCallSiteBothModes(
        $this->compDir,
        '<div><x-cs::badge {{ $attributes }} :label="$name" :title="$title" /></div>',
        ['name' => 'N&', 'title' => '<i>t</i>', 'attributes' => $bag],
    );

    expect($php)->not->toContain('sanitizeComponentAttribute(')
        ->and($php)->toContain("['label' => true, 'title' => true]");
});

it('keeps the general path when the component source never reads $attributes', function (): void {
    File::put($this->compDir.'/label.blade.php', "@props(['text' => ''])\n<b>{{ \$text }}</b>");

    [$blade, $optimized, $php] = renderCallSiteBothModes(
        $this->compDir,
        '<x-cs::label :text="$name" :title="$name" />',
        ['name' => '<x>&'],
    );

    expect($optimized)->toBe($blade)
        ->and($php)->not->toContain('sanitizeComponentAttribute(')
        ->and($php)->toContain("['text' => true, 'title' => true]");
});

it('keeps the general path for a call with an aware stack', function (): void {
    File::put($this->compDir.'/badge.blade.php', CALLSITE_BADGE);
    File::put($this->compDir.'/card.blade.php', "@props(['heading' => ''])\n<section {{ \$attributes }}><h2>{{ \$heading }}</h2>{{ \$slot }}</section>");
    File::put($this->compDir.'/child.blade.php', "@aware(['heading' => ''])\n<p>{{ \$heading }}</p>");

    [$blade, $optimized, $php] = renderCallSiteBothModes(
        $this->compDir,
        '<x-cs::card :heading="$name" :title="$name"><x-cs::child /></x-cs::card>',
        ['name' => 'H&"'],
    );

    expect($optimized)->toBe($blade)
        ->and($php)->toContain("['heading' => true, 'title' => true]");
});

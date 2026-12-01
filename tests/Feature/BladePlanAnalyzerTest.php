<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Olgun\PagePerformance\Blade\BladePlanAnalyzer;

beforeEach(function (): void {
    $this->scanDir = storage_path('framework/testing-plan-'.uniqid());
    File::ensureDirectoryExists($this->scanDir.'/ui');
    File::ensureDirectoryExists($this->scanDir.'/icons');
    File::ensureDirectoryExists($this->scanDir.'/auth');
    File::ensureDirectoryExists($this->scanDir.'/legacy');
});

afterEach(function (): void {
    if (is_dir($this->scanDir)) {
        File::deleteDirectory($this->scanDir);
    }
});

it('classifies anonymous components into fold, memo, compile, and exclude with auto-safe props', function (): void {
    // 1. Pure pass-through component with echo-only prop -> FOLD (with auto-safe prop!).
    File::put($this->scanDir.'/ui/heading.blade.php', <<<'BLADE'
@props(['title'])
<h2 {{ $attributes->merge(['class' => 'heading']) }}>{{ $title }}</h2>
BLADE);

    // 2. Pure component branching on a dynamic prop -> MEMO.
    File::put($this->scanDir.'/icons/status.blade.php', <<<'BLADE'
@props(['state' => 'ok'])
<svg class="{{ $state === 'ok' ? 'green' : 'red' }}"></svg>
BLADE);

    // 3. Component using global auth() state -> COMPILE only.
    File::put($this->scanDir.'/auth/greeting.blade.php', <<<'BLADE'
@auth<span>Welcome {{ auth()->user()->name }}</span>@endauth
BLADE);

    // 4. Component reading $component -> EXCLUDE (compile: false).
    File::put($this->scanDir.'/legacy/old-box.blade.php', <<<'BLADE'
<div>{{ $component->componentName }}</div>
BLADE);

    $plan = BladePlanAnalyzer::analyze([$this->scanDir], $this->scanDir);

    expect($plan['summary'])->toBe([
        'total' => 4,
        'fold' => 1,
        'memo' => 1,
        'compile' => 1,
        'exclude' => 1,
    ]);

    $byName = [];

    foreach ($plan['components'] as $comp) {
        $byName[$comp['name']] = $comp;
    }

    expect($byName['ui.heading']['strategy'])->toBe('fold')
        ->and($byName['ui.heading']['safe_props'])->toBe(['title'])
        ->and($byName['icons.status']['strategy'])->toBe('memo')
        ->and($byName['icons.status']['unsafe_props'])->toBe(['state'])
        ->and($byName['auth.greeting']['strategy'])->toBe('compile')
        ->and($byName['legacy.old-box']['strategy'])->toBe('exclude')
        ->and($plan['snippet'])->toContain('->autoSafeFold(true)')
        ->and($plan['snippet'])->toContain('fold: true')
        ->and($plan['snippet'])->toContain('memo: true')
        ->and($plan['snippet'])->toContain('compile: false');
});

it('runs perf:blade-plan artisan command in table and JSON modes', function (): void {
    File::put($this->scanDir.'/ui/pill.blade.php', '<span class="pill">{{ $slot }}</span>');

    $this->artisan('perf:blade-plan', [
        '--path' => [$this->scanDir],
        '--detail' => true,
    ])
        ->assertSuccessful()
        ->expectsOutputToContain('ui.pill')
        ->expectsOutputToContain('PagePerformance::optimize()');

    $this->artisan('perf:blade-plan', [
        '--path' => [$this->scanDir],
        '--json' => true,
    ])
        ->assertSuccessful()
        ->expectsOutputToContain('"fold": 1');
});

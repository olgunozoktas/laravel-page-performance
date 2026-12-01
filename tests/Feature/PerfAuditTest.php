<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Olgun\PagePerformance\Audit\CodeAuditor;
use Olgun\PagePerformance\Audit\RustAuditorBridge;

beforeEach(function (): void {
    $this->fixtureDir = storage_path('framework/testing-audit-'.uniqid());
    File::ensureDirectoryExists($this->fixtureDir.'/app/Livewire');
    File::ensureDirectoryExists($this->fixtureDir.'/app/View/Components');
    File::ensureDirectoryExists($this->fixtureDir.'/resources/views/components');
});

afterEach(function (): void {
    if (is_dir($this->fixtureDir)) {
        File::deleteDirectory($this->fixtureDir);
    }
});

it('detects Blade, Livewire, Alpine, and CWV defects in both PHP and Rust engines with identical rule coverage', function (): void {
    File::put($this->fixtureDir.'/resources/views/components/bad-card.blade.php', <<<'BLADE'
@blaze(fold: true)
@props(['app' => null])
@php
// old @aware(['theme']) comment
@endphp
<div>{{ auth()->id() }}</div>
BLADE);

    File::put($this->fixtureDir.'/resources/views/components/db-fold.blade.php', <<<'BLADE'
@blaze(fold: true)
<div>{{ DB::table('users')->count() }}</div>
BLADE);

    File::put($this->fixtureDir.'/app/PlainController.php', <<<'PHP'
<?php
class PlainController
{
    public function index(): string
    {
        return '<input type="text" wire:model.live="ignored">';
    }
}
PHP);

    File::put($this->fixtureDir.'/resources/views/page.blade.php', <<<'BLADE'
<html>
<head>
    <script src="/blocking.js"></script>
    <link rel="preload" as="font" href="/font.woff2">
</head>
<body>
    <img src="/hero.webp" fetchpriority="high" loading="lazy">
    <div x-data="{ name: '{{ $name }}' }"></div>
    <template x-for="item in items"><span></span></template>
    <input type="text" wire:model.live="search">
    <div wire:poll></div>
    @foreach ($items as $item)
        <x-badge />
    @endforeach
</body>
</html>
BLADE);

    File::put($this->fixtureDir.'/app/Livewire/Heavy.php', <<<'PHP'
<?php
use App\Models\Post;
use Livewire\Attributes\Computed;
use Livewire\Component;

class Heavy extends Component
{
    public Post $post;
    public array $rows = [];

    #[Computed(cache: true)]
    public function stats(): array
    {
        return [];
    }
}
PHP);

    File::put($this->fixtureDir.'/app/View/Components/LegacyAlert.php', <<<'PHP'
<?php
use Illuminate\View\Component;

class LegacyAlert extends Component {}
PHP);

    $phpResult = (new CodeAuditor)->scan($this->fixtureDir);
    $phpRules = array_values(array_unique(array_map(static fn ($f): string => $f->rule, $phpResult['findings'])));

    $expectedRules = [
        'blade-unsafe-fold',
        'blade-app-prop',
        'blade-aware-in-comment',
        'blade-component-in-loop',
        'blade-class-component',
        'lw-model-property',
        'lw-unbounded-array',
        'lw-cached-computed-no-key',
        'lw-live-text-input',
        'lw-poll-no-interval',
        'lw-foreach-no-key',
        'alpine-blade-interpolation',
        'alpine-x-for-no-key',
        'cwv-render-blocking-script',
        'cwv-lcp-lazy-conflict',
        'cwv-font-preload-no-crossorigin',
    ];

    foreach ($expectedRules as $rule) {
        expect($phpRules)->toContain($rule);
    }

    $phpFiles = array_map(static fn ($f): string => $f->file, $phpResult['findings']);
    $phpMessages = implode("\n", array_map(static fn ($f): string => $f->message, $phpResult['findings']));
    expect($phpFiles)->not->toContain('app/PlainController.php')
        ->and($phpMessages)->toContain('database query must not run at view compile time');

    // Verify the compiled Rust binary matches the exact same rules when built.
    $bridge = RustAuditorBridge::fromConfig();

    if ($bridge->available()) {
        $rustResult = $bridge->scan($this->fixtureDir, engine: 'rust');
        $rustRules = array_values(array_unique(array_map(static fn ($f): string => $f->rule, $rustResult['findings'])));
        $rustFiles = array_map(static fn ($f): string => $f->file, $rustResult['findings']);
        $rustMessages = implode("\n", array_map(static fn ($f): string => $f->message, $rustResult['findings']));

        expect($rustResult['engine'])->toBe('rust')
            ->and($rustResult['files'])->toBe($phpResult['files'])
            ->and($rustFiles)->not->toContain('app/PlainController.php')
            ->and($rustMessages)->toContain('database query must not run at view compile time');

        foreach ($expectedRules as $rule) {
            expect($rustRules)->toContain($rule);
        }
    }
});

it('stays completely silent on clean Blade, Livewire, Alpine, and CWV code in both engines', function (): void {
    File::put($this->fixtureDir.'/resources/views/components/clean-badge.blade.php', <<<'BLADE'
@perf(fold: true)
@props(['label' => 'New'])
<span class="badge">{{ $label }}</span>
BLADE);

    File::put($this->fixtureDir.'/resources/views/clean.blade.php', <<<'BLADE'
<html lang="en">
<head>
    <script defer src="/app.js"></script>
    <link rel="preload" as="font" href="/font.woff2" crossorigin>
</head>
<body>
    <img src="/hero.webp" alt="Hero" width="800" height="400" fetchpriority="high">
    <div x-data="@js(['name' => $name])"></div>
    <template x-for="item in items" :key="item.id"><span x-text="item.name"></span></template>
    <input type="text" wire:model.live.debounce.300ms="search">
    <div wire:poll.30s.visible></div>
    @foreach ($items as $item)
        <li wire:key="item-{{ $item->id }}">{{ $item->name }}</li>
    @endforeach
</body>
</html>
BLADE);

    File::put($this->fixtureDir.'/app/Livewire/Lean.php', <<<'PHP'
<?php
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Lean extends Component
{
    #[Locked]
    public int $postId = 0;

    #[Locked]
    public array $selected = [];

    #[Computed(cache: true, key: 'global-stats')]
    public function stats(): array
    {
        return [];
    }
}
PHP);

    expect(Artisan::call('perf:audit', ['path' => $this->fixtureDir, '--engine' => 'php', '--json' => true]))->toBe(0);

    /** @var array<string, mixed> $phpJson */
    $phpJson = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);
    expect($phpJson['count'])->toBe(0);

    if (RustAuditorBridge::fromConfig()->available()) {
        expect(Artisan::call('perf:audit', ['path' => $this->fixtureDir, '--engine' => 'rust', '--json' => true]))->toBe(0);

        /** @var array<string, mixed> $rustJson */
        $rustJson = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);
        expect($rustJson['engine'])->toBe('rust')
            ->and($rustJson['count'])->toBe(0);
    }
});

it('falls back transparently to pure PHP when the Rust binary is absent', function (): void {
    $bridge = new RustAuditorBridge('/nonexistent/path/to/perf-audit');
    $result = $bridge->scan($this->fixtureDir, engine: 'auto');

    expect($bridge->available())->toBeFalse()
        ->and($result['engine'])->toBe('php');
});

it('matches exact PHP and Rust parity on commented @props, app default values, and inline slotted components', function (): void {
    File::put($this->fixtureDir.'/resources/views/components/app-with-comment.blade.php', <<<'BLADE'
@props([
    'app',
    // The page's state (never breaks paren matching)
    'title' => 'Item',
])
<div>{{ $app['name'] }}</div>
BLADE);

    File::put($this->fixtureDir.'/resources/views/components/noun-default-app.blade.php', <<<'BLADE'
@props(['noun' => 'app', 'title' => 'Item'])
<span>{{ $noun }}</span>
BLADE);

    File::put($this->fixtureDir.'/resources/views/slotted-loop.blade.php', <<<'BLADE'
@foreach ($rows as $row)
    <div wire:key="row-{{ $row->id }}">
        <x-slot:badge><x-admin.badge>OK</x-admin.badge></x-slot:badge>
    </div>
@endforeach
BLADE);

    $phpResult = (new CodeAuditor)->scan($this->fixtureDir);
    $phpTuples = array_map(
        static fn ($f): string => $f->rule.'|'.$f->file.'|'.$f->line,
        $phpResult['findings'],
    );
    sort($phpTuples);

    expect($phpTuples)->toContain('blade-app-prop|resources/views/components/app-with-comment.blade.php|1')
        ->and($phpTuples)->toContain('blade-component-in-loop|resources/views/slotted-loop.blade.php|3')
        ->and($phpTuples)->not->toContain('blade-app-prop|resources/views/components/noun-default-app.blade.php|1');

    $bridge = RustAuditorBridge::fromConfig();

    if ($bridge->available()) {
        $rustResult = $bridge->scan($this->fixtureDir, engine: 'rust');
        $rustTuples = array_map(
            static fn ($f): string => $f->rule.'|'.$f->file.'|'.$f->line,
            $rustResult['findings'],
        );
        sort($rustTuples);

        expect($rustTuples)->toBe($phpTuples);
    }
});

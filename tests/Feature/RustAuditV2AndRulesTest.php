<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Olgun\PagePerformance\Audit\RustAuditorBridge;

beforeEach(function (): void {
    $this->auditDir = storage_path('framework/testing-audit-v06-'.uniqid());
    File::ensureDirectoryExists($this->auditDir.'/app/Livewire');
    File::ensureDirectoryExists($this->auditDir.'/resources/views/components/ui');
    File::ensureDirectoryExists($this->auditDir.'/resources/views/livewire');
});

afterEach(function (): void {
    if (is_dir($this->auditDir)) {
        File::deleteDirectory($this->auditDir);
    }
});

it('detects all 6 new v0.6.0 audit rules with 100% parity across pure PHP and compiled Rust engines', function (): void {
    // Bad Livewire PHP class: eloquent-select-star-livewire + livewire-render-queries.
    File::put($this->auditDir.'/app/Livewire/BadBoard.php', <<<'PHP'
<?php
namespace App\Livewire;
use Livewire\Component;
class BadBoard extends Component {
    public $items = [];
    public function mount(): void {
        $this->items = \App\Models\Item::all();
    }
    public function render() {
        $total = \Illuminate\Support\Facades\DB::table('items')->count();
        return view('livewire.bad-board', ['total' => $total]);
    }
}
PHP);

    // Bad Blade view: livewire-unkeyed-loop + alpine-unthrottled-scroll-resize + blade-inline-svg-in-loop + blade-fold-conditional-slot.
    File::put($this->auditDir.'/resources/views/livewire/bad-board.blade.php', <<<'BLADE'
<div @scroll="handleScroll()" @resize.window="handleResize()">
    @foreach($items as $item)
        <livewire:item-row :item="$item" />
        <svg viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg>
    @endforeach
    <x-card>
        @if($showHeader)
            <x-slot:header>Title</x-slot:header>
        @endif
        Body
    </x-card>
</div>
BLADE);

    // Clean files that must remain completely silent on all 6 new rules.
    File::put($this->auditDir.'/app/Livewire/CleanBoard.php', <<<'PHP'
<?php
namespace App\Livewire;
use Livewire\Component;
class CleanBoard extends Component {
    public function render() {
        return view('livewire.clean-board');
    }
}
PHP);

    File::put($this->auditDir.'/resources/views/livewire/clean-board.blade.php', <<<'BLADE'
<div @scroll.throttle.200ms="handleScroll()" @resize.debounce.150ms="handleResize()">
    @foreach($items as $item)
        <div wire:key="wrap-{{ $item->id }}">
            <livewire:item-row :item="$item" :key="'row-'.$item->id" />
            <svg viewBox="0 0 24 24"><use href="#icon-star" /></svg>
        </div>
    @endforeach
</div>
BLADE);

    $bridge = RustAuditorBridge::fromConfig();
    $php = $bridge->scan($this->auditDir, null, 'php');
    $phpRules = array_values(array_unique(array_map(static fn ($f): string => $f->rule, $php['findings'])));

    expect($phpRules)->toContain('livewire-unkeyed-loop')
        ->and($phpRules)->toContain('eloquent-select-star-livewire')
        ->and($phpRules)->toContain('livewire-render-queries')
        ->and($phpRules)->toContain('alpine-unthrottled-scroll-resize')
        ->and($phpRules)->toContain('blade-inline-svg-in-loop')
        ->and($phpRules)->toContain('blade-fold-conditional-slot');

    // Clean files produce zero findings for the 6 new rules.
    $cleanFindings = array_filter(
        $php['findings'],
        static fn ($f): bool => str_contains($f->file, 'CleanBoard') || str_contains($f->file, 'clean-board'),
    );
    expect($cleanFindings)->toBeEmpty();

    // Verify exact PHP vs Rust parity when the Rust binary is built.
    if ($bridge->available()) {
        $rust = $bridge->scan($this->auditDir, null, 'rust');
        $phpKeys = array_map(static fn ($f): string => $f->file.':'.$f->line.':'.$f->rule.':'.$f->severity, $php['findings']);
        $rustKeys = array_map(static fn ($f): string => $f->file.':'.$f->line.':'.$f->rule.':'.$f->severity, $rust['findings']);

        expect($rust['engine'])->toBe('rust')
            ->and($rustKeys)->toBe($phpKeys);

        // Explicit file list (--files-from) scans only the named file.
        $singleFile = [$this->auditDir.'/app/Livewire/BadBoard.php'];
        $phpSingle = $bridge->scan($this->auditDir, null, 'php', $singleFile);
        $rustSingle = $bridge->scan($this->auditDir, null, 'rust', $singleFile);
        expect($phpSingle['files'])->toBe(1)
            ->and($rustSingle['files'])->toBe(1)
            ->and(count($rustSingle['findings']))->toBe(count($phpSingle['findings']));
    }
});

it('matches exact PHP and Rust parity in perf:blade-plan including auto-safe props', function (): void {
    File::put($this->auditDir.'/resources/views/components/ui/title.blade.php', <<<'BLADE'
@props(['heading'])
<h2>{{ $heading }}</h2>
BLADE);

    File::put($this->auditDir.'/resources/views/components/ui/pill.blade.php', <<<'BLADE'
@props(['tone' => 'ok'])
<span class="{{ $tone === 'ok' ? 'green' : 'red' }}">{{ $slot }}</span>
BLADE);

    File::put($this->auditDir.'/resources/views/components/ui/user-badge.blade.php', <<<'BLADE'
@auth<span>{{ auth()->user()->name }}</span>@endauth
BLADE);

    $compDir = $this->auditDir.'/resources/views/components';
    $bridge = RustAuditorBridge::fromConfig();

    $phpPlan = $bridge->plan([$compDir], $this->auditDir, 'php');
    expect($phpPlan['summary'])->toBe(['total' => 3, 'fold' => 1, 'memo' => 1, 'compile' => 1, 'exclude' => 0]);

    if ($bridge->available()) {
        $rustPlan = $bridge->plan([$compDir], $this->auditDir, 'rust');
        expect($rustPlan['engine'])->toBe('rust')
            ->and($rustPlan['summary'])->toBe($phpPlan['summary'])
            ->and($rustPlan['directories'])->toBe($phpPlan['directories'])
            ->and($rustPlan['components'][0]['safe_props'])->toBe($phpPlan['components'][0]['safe_props']);

        $this->artisan('perf:blade-plan', ['--path' => [$compDir], '--engine' => 'rust', '--json' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('"engine": "rust"');
    }
});

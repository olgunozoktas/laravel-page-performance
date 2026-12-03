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

it('runs the 7 PhpCodeRules rules natively in Rust with 0 diffs in every field', function (): void {
    $bridge = RustAuditorBridge::fromConfig();

    if (! $bridge->available()) {
        $this->markTestSkipped('The perf-audit binary is not built (bin/build-rust.sh).');
    }

    File::ensureDirectoryExists($this->auditDir.'/app/Services');
    File::ensureDirectoryExists($this->auditDir.'/app/Jobs');
    File::ensureDirectoryExists($this->auditDir.'/app/Http/Controllers');

    File::put($this->auditDir.'/app/Services/SyncService.php', <<<'PHP'
<?php
namespace App\Services;
class SyncService {
    public function for($x) { return User::find($x); }
    public function run(array $ids, array $rows): void {
        do { $i++; } while ($i < 3);
        foreach ($ids as $id) {
            User::find($id);
            Cache::get("k:$id");
            Http::post('https://example.test', ['id' => $id]);
            $user->save();
            $s = "x {$user->refresh()} y";
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('items')->insert($chunk);
            DB::table('items')->where('a', 1)->delete();
        }
        foreach ($ids as $id) $id->update();
        $q->for(1)->first();
        $json = <<<JSON
            {"id": {$ids[0]}}
            JSON;
        $key = env('SYNC_KEY');
    }
}
PHP);

    File::put($this->auditDir.'/app/Http/Controllers/OrderController.php', <<<'PHP'
<?php
namespace App\Http\Controllers;
class OrderController extends Controller {
    public function index() {
        $all = Order::all();
        $count = Order::all()->count();
        $open = $query->get()->count();
        $cfg = Arr::all($x);
        $cols = Order::all($columns);
        foreach ($rows as $row) { $s = "{$row}}"; $row->save(); }
    }
}
PHP);

    File::put($this->auditDir.'/app/Jobs/SendReport.php', <<<'PHP'
<?php
namespace App\Jobs;
class SendReport implements ShouldQueue {
    use Dispatchable, SerializesModels;
}
PHP);

    $key = static fn ($f): string => implode('|', [$f->file, $f->line, $f->rule, $f->category, $f->severity, $f->message, $f->snippet]);
    $php = array_map($key, $bridge->scan($this->auditDir, null, 'php')['findings']);
    $rust = $bridge->scan($this->auditDir, null, 'rust');
    $rustKeys = array_map($key, $rust['findings']);
    $phpRules = array_values(array_filter($rustKeys, static fn (string $k): bool => str_contains($k, '|php-')));

    expect($rust['engine'])->toBe('rust')
        ->and($rustKeys)->toBe($php)
        ->and(array_map(static fn (string $k): string => implode(':', array_slice(explode('|', $k), 0, 3)), $phpRules))->toBe([
            'app/Http/Controllers/OrderController.php:5:php-unbounded-get',
            'app/Http/Controllers/OrderController.php:6:php-collection-count',
            'app/Http/Controllers/OrderController.php:7:php-collection-count',
            'app/Jobs/SendReport.php:4:php-job-missing-without-relations',
            'app/Services/SyncService.php:8:php-query-in-loop',
            'app/Services/SyncService.php:9:php-cache-in-loop',
            'app/Services/SyncService.php:10:php-http-in-loop',
            'app/Services/SyncService.php:11:php-query-in-loop',
            'app/Services/SyncService.php:12:php-query-in-loop',
            'app/Services/SyncService.php:16:php-query-in-loop',
            'app/Services/SyncService.php:23:php-env-outside-config',
        ]);

    // A single file as the scan root keeps its full path, as CodeAuditor writes it.
    $single = $this->auditDir.'/app/Services/SyncService.php';
    $phpSingle = array_map($key, $bridge->scan($single, null, 'php')['findings']);

    expect(array_map($key, $bridge->scan($single, null, 'rust')['findings']))->toBe($phpSingle)
        ->and($phpSingle[0])->toStartWith($single.'|');
});

it('skips the PHP rules pass only when the binary reports php_rules', function (): void {
    File::put($this->auditDir.'/app/Livewire/Settings.php', "<?php\n\$key = env('APP_KEY');\n");

    $fakeBinary = function (string $name, string $json): string {
        $path = $this->auditDir.'/'.$name;
        File::put($path, "#!/bin/sh\necho '".$json."'\n");
        chmod($path, 0755);

        return $path;
    };

    $oldBinary = $fakeBinary('perf-audit-0.2', '{"engine":"rust","files":1,"elapsed_ms":1,"findings":[]}');
    $newBinary = $fakeBinary('perf-audit-0.3', '{"engine":"rust","version":"0.3.0","php_rules":true,"files":1,"elapsed_ms":1,"findings":[]}');

    $old = (new RustAuditorBridge($oldBinary))->scan($this->auditDir);
    $new = (new RustAuditorBridge($newBinary))->scan($this->auditDir);

    expect($old['engine'])->toBe('rust')
        ->and(array_column($old['findings'], 'rule'))->toBe(['php-env-outside-config'])
        ->and($new['engine'])->toBe('rust')
        ->and($new['findings'])->toBe([])
        ->and($new)->not->toHaveKey('php_rules');
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\BaselineComparator;
use Olgun\PagePerformance\SnapshotReader;

beforeEach(function (): void {
    $this->baselinePath = storage_path('framework/testing-baseline-'.uniqid().'.json');
});

afterEach(function (): void {
    if (is_file($this->baselinePath)) {
        @unlink($this->baselinePath);
    }
});

it('breaks down Livewire snapshot property byte sizes without ever exposing property values', function (): void {
    $json = json_encode([
        'data' => [
            'secretToken' => 'TOP-SECRET-VALUE-12345',
            'catalogItems' => array_fill(0, 80, ['id' => 1, 'label' => 'Item row']),
            'query' => '',
        ],
        'memo' => ['id' => 'lw-1', 'name' => 'catalog-search', 'path' => '/'],
    ], JSON_THROW_ON_ERROR);

    $html = '<div wire:snapshot="'.htmlspecialchars($json, ENT_QUOTES).'"></div>';
    $reader = SnapshotReader::read($html);
    $breakdown = $reader->propertyBreakdown();

    expect($breakdown)->toHaveCount(1)
        ->and($breakdown[0]['component'])->toBe('catalog-search')
        ->and($breakdown[0]['properties'][0]['name'])->toBe('catalogItems')
        ->and($breakdown[0]['properties'][0]['bytes'])->toBeGreaterThan(1_000)
        ->and(json_encode($breakdown, JSON_THROW_ON_ERROR))->not->toContain('TOP-SECRET-VALUE-12345')
        ->and(json_encode($reader->toArray(), JSON_THROW_ON_ERROR))->not->toContain('TOP-SECRET-VALUE-12345');
});

it('detects deterministic CI regressions and passes within byte tolerance in BaselineComparator', function (): void {
    $baseline = [
        'version' => 1,
        'generated_at' => '2026-12-01T00:00:00+00:00',
        'pages' => [
            'home /' => [
                'queries' => 5,
                'duplicates' => 0,
                'n_plus_one' => 0,
                'wire_bytes' => 20_000,
                'snapshot_bytes' => 2_000,
                'html_defects' => 0,
                'blade_unoptimized' => 0,
            ],
        ],
    ];

    // Within 5% wire_bytes tolerance (+400 bytes on 20,000 = 2%) -> PASS.
    $withinTolerance = $baseline;
    $withinTolerance['pages']['home /']['wire_bytes'] = 20_400;
    $passResult = BaselineComparator::compare($baseline, $withinTolerance, byteTolerancePercent: 5.0);
    expect($passResult['passed'])->toBeTrue()
        ->and($passResult['regressions'])->toBeEmpty();

    // +1 query and +3,000 wire_bytes (> 5%) -> FAIL with 2 explicit regressions.
    $regressed = $baseline;
    $regressed['pages']['home /']['queries'] = 6;
    $regressed['pages']['home /']['wire_bytes'] = 23_000;
    $failResult = BaselineComparator::compare($baseline, $regressed, byteTolerancePercent: 5.0);

    expect($failResult['passed'])->toBeFalse()
        ->and($failResult['regressions'])->toHaveCount(2)
        ->and(array_column($failResult['regressions'], 'metric'))->toBe(['queries', 'wire_bytes']);
});

it('saves and compares baselines and prints snapshot breakdown via perf:pages', function (): void {
    $extraQuery = false;

    Route::get('/ci-demo', function () use (&$extraQuery) {
        DB::select('select 1 as one');

        if ($extraQuery) {
            DB::select('select 2 as two');
        }

        $snap = htmlspecialchars(json_encode([
            'data' => ['hugeList' => str_repeat('a', 1_500), 'secret' => 'NEVER-SHOW-ME'],
            'memo' => ['id' => 'cmp-1', 'name' => 'demo-widget', 'path' => '/ci-demo'],
        ], JSON_THROW_ON_ERROR), ENT_QUOTES);

        return response('<!doctype html><html lang="en"><head><title>Demo</title><meta name="description" content="Demo"></head><body><h1>Demo</h1><div wire:snapshot="'.$snap.'"></div></body></html>')
            ->header('Content-Type', 'text/html');
    })->name('ci.demo');

    // 1. Save baseline + print snapshot breakdown.
    $exit1 = Artisan::call('perf:pages', [
        '--only' => 'ci.demo',
        '--repeat' => 1,
        '--snapshot-breakdown' => true,
        '--save-baseline' => $this->baselinePath,
    ]);
    $out1 = Artisan::output();

    expect($exit1)->toBe(0)
        ->and($out1)->toContain('Livewire Snapshot Breakdown')
        ->and($out1)->toContain('demo-widget')
        ->and($out1)->toContain('hugeList (1.5K)')
        ->and($out1)->not->toContain('NEVER-SHOW-ME')
        ->and(is_file($this->baselinePath))->toBeTrue();

    // 2. Compare same page -> PASS.
    $exit2 = Artisan::call('perf:pages', [
        '--only' => 'ci.demo',
        '--repeat' => 1,
        '--compare' => $this->baselinePath,
    ]);
    $out2 = Artisan::output();

    expect($exit2)->toBe(0)
        ->and($out2)->toContain('Baseline gate PASSED');

    // 3. Introduce +1 SQL query regression -> FAIL exit 1!
    $extraQuery = true;

    $exit3 = Artisan::call('perf:pages', [
        '--only' => 'ci.demo',
        '--repeat' => 1,
        '--compare' => $this->baselinePath,
    ]);
    $out3 = Artisan::output();

    expect($exit3)->toBe(1)
        ->and($out3)->toContain('Baseline gate FAILED')
        ->and($out3)->toContain('queries');
});

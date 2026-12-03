<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\View\Component;
use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Audit\PhpCodeRules;
use Olgun\PagePerformance\Blade\BladeWrapper;
use Olgun\PagePerformance\PagePerformance;
use Olgun\PagePerformance\Queries\ExplainIndexAdvisor;
use Olgun\PagePerformance\Queries\QueryExplainAnalyzer;

beforeEach(function (): void {
    $this->compDir = storage_path('framework/testing-ltrim-'.uniqid());
    File::ensureDirectoryExists($this->compDir);
    Blade::anonymousComponentPath($this->compDir, 'ltf');
});

afterEach(function (): void {
    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::flushState();
    File::deleteDirectory($this->compDir);
});

it('matches stock Laravel PhpEngine ltrim() parity for PHP-starting compiled components while keeping zero-buffer static starts', function (): void {
    $phpStartPath = $this->compDir.'/icon-wrap.blade.php';
    File::put($phpStartPath, <<<'BLADE'
@props(['label' => 'ok'])

@php
    $svg = '<svg><path/></svg>';
@endphp
@if ($label !== '')
    {!! $svg !!}
@endif
BLADE);

    $staticStartPath = $this->compDir.'/static-badge.blade.php';
    File::put($staticStartPath, <<<'BLADE'
@props(['label' => 'ok'])

<span class="badge">{{ $label }}</span>
BLADE);

    $wrapper = new BladeWrapper(app('blade.compiler'));
    $phpStartCompiled = $wrapper->wrap((string) File::get($phpStartPath), $phpStartPath);
    $staticStartCompiled = $wrapper->wrap((string) File::get($staticStartPath), $staticStartPath);

    // Static-starting component MUST stay zero-buffer (no ob_start) and strip leading blank line.
    expect($staticStartCompiled)->not->toContain('ob_start()')
        ->and($phpStartCompiled)->toContain('ltrim((string) ob_get_clean())');

    PagePerformance::optimize()->in($this->compDir);

    $tpl = '<summary>Apps<x-ltf::icon-wrap label="chevron" /><x-ltf::static-badge label="New" /></summary>';

    PagePerformance::disable();
    Artisan::call('view:clear');
    Component::flushCache();
    $stock = Blade::render($tpl, [], deleteCachedView: true);

    PagePerformance::enable();
    Artisan::call('view:clear');
    Component::flushCache();
    $opt = Blade::render($tpl, [], deleteCachedView: true);

    expect($opt)->toBe($stock)
        ->and($opt)->toContain("Apps<svg><path/></svg>\n<span class=\"badge\">New</span>");
});

it('avoids false positives in PhpCodeRules for method named for(), do-while terminators, chunked bulk inserts, and non-Model all($arg)', function (): void {
    $cleanPhp = <<<'PHP'
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Post;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class CleanService
{
    public function for(Post $post): array
    {
        return Cache::remember('post:'.$post->id, 60, fn () => []);
    }

    public function doWhileThenCache(): mixed
    {
        $i = 0;
        do {
            $i++;
        } while ($i < 3);

        if ($i > 0) {
            return Cache::get('after-do-while');
        }

        return null;
    }

    public function batchedInsert(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('metrics')->insert($chunk);
            Post::insert($chunk);
        }
    }

    public static function helperAll(Post $post): array
    {
        return self::all($post);
    }

    public static function all(Post $post): array
    {
        return [$post->id];
    }
}
PHP;

    $cleanFindings = PhpCodeRules::scan('app/Services/CleanService.php', $cleanPhp);
    expect($cleanFindings)->toBe([]);

    // Real violations MUST still be caught accurately!
    $dirtyPhp = <<<'PHP'
<?php
namespace App\Services;
use App\Models\Post;
use Illuminate\Support\Facades\Cache;

class DirtyService
{
    public function bad(array $ids): array
    {
        $all = Post::all();
        $out = [];
        foreach ($ids as $id) {
            $out[] = Cache::get('k:'.$id);
            Post::find($id);
        }
        return [$all, $out];
    }
}
PHP;

    $dirtyRules = array_column(PhpCodeRules::scan('app/Services/DirtyService.php', $dirtyPhp), 'rule');
    expect($dirtyRules)->toContain('php-unbounded-get')
        ->and($dirtyRules)->toContain('php-cache-in-loop')
        ->and($dirtyRules)->toContain('php-query-in-loop');
});

it('scopes ExplainIndexAdvisor strictly to the scanned table, uses PgSQL node Filter, surfaces nested Seq Scan, and skips redundant PK id index', function (): void {
    $joinSql = 'select * from "posts" where "status" = ? and "published_at" is not null and exists (select 1 from "placements" as "hp" where "hp"."post_id" = "posts"."id" and "hp"."active" = true)';

    // Outer `posts` columns MUST NOT be suggested for inner `placements` table!
    $innerWithoutFilter = ExplainIndexAdvisor::suggest($joinSql, 'placements', 'hp', null);
    expect($innerWithoutFilter)->toBe('Consider index on placements(post_id, active)')
        ->and($innerWithoutFilter)->not->toContain('published_at')
        ->and($innerWithoutFilter)->not->toContain('status');

    // PgSQL Seq Scan node Filter takes precedence and maps exact columns of that table.
    $pgsqlNode = [
        'Node Type' => 'Limit',
        'Plans' => [[
            'Node Type' => 'ProjectSet',
            'Plans' => [[
                'Node Type' => 'Result',
                'Plans' => [[
                    'Node Type' => 'ProjectSet',
                    'Plans' => [[
                        'Node Type' => 'Result',
                        'Plans' => [[
                            'Node Type' => 'Seq Scan',
                            'Relation Name' => 'placements',
                            'Alias' => 'hp',
                            'Filter' => "((position_key = 'hero'::text) AND (status = 'active'::text))",
                        ]],
                    ]],
                ]],
            ]],
        ]],
    ];

    $parsed = QueryExplainAnalyzer::parsePgsqlPlan($pgsqlNode);
    expect($parsed['flags'])->toContain('FULL-TABLE-SCAN')
        ->and($parsed['tables_scanned'])->toBe(['placements'])
        ->and($parsed['summary'])->toContain('Seq Scan(placements)')
        ->and($parsed['scan_meta']['placements']['filter'])->toContain('position_key');

    $suggFromFilter = QueryExplainAnalyzer::suggestIndex(
        $joinSql,
        'placements',
        $parsed['scan_meta']['placements']['alias'],
        $parsed['scan_meta']['placements']['filter'],
    );
    expect($suggFromFilter)->toBe('Consider index on placements(position_key, status)');

    // Never suggest a single-column index on primary key `id` alone.
    expect(ExplainIndexAdvisor::suggest('select * from "sessions" where "id" = ? limit 1', 'sessions'))
        ->toBeNull();
});

it('skips decorative small icons (<= 48px with empty alt) in first-image-lazy while still flagging real lazy hero images', function (): void {
    $smallDecorativeHtml = '<!doctype html><html lang="en"><head><title>T</title><meta name="description" content="d"><link rel="canonical" href="https://example.test/"></head><body><h1>List</h1><img src="/a.webp" alt="" width="36" height="36" loading="lazy"><img src="/hero.webp" alt="Hero" width="800" height="450"></body></html>';
    $labelsClean = array_column(HtmlAuditor::audit($smallDecorativeHtml)->findings, 'label');
    expect($labelsClean)->not->toContain('first-image-lazy');

    $lazyHeroHtml = '<!doctype html><html lang="en"><head><title>T</title><meta name="description" content="d"><link rel="canonical" href="https://example.test/"></head><body><h1>List</h1><img src="/a.webp" alt="" width="36" height="36" loading="lazy"><img src="/hero.webp" alt="Hero" width="800" height="450" loading="lazy"></body></html>';
    $labelsDirty = array_column(HtmlAuditor::audit($lazyHeroHtml)->findings, 'label');
    expect($labelsDirty)->toContain('first-image-lazy');
});

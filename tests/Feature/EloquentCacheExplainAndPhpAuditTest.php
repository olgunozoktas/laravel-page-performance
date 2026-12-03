<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Olgun\PagePerformance\Audit\CodeAuditor;
use Olgun\PagePerformance\Cache\CacheProfiler;
use Olgun\PagePerformance\Eloquent\EloquentProfiler;
use Olgun\PagePerformance\MeasurableRoute;
use Olgun\PagePerformance\PageMeasurer;
use Olgun\PagePerformance\PageReport;
use Olgun\PagePerformance\Queries\ExplainIndexAdvisor;
use Olgun\PagePerformance\Queries\ExplainTableCatalog;
use Olgun\PagePerformance\Queries\QueryExplainAnalyzer;

final class PerfSlice1Author extends Model
{
    protected $table = 'perf_slice1_authors';

    protected $guarded = [];

    public $timestamps = false;
}

final class PerfSlice1Article extends Model
{
    protected $table = 'perf_slice1_articles';

    protected $guarded = [];

    public $timestamps = false;

    /**
     * @return BelongsTo<PerfSlice1Author, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(PerfSlice1Author::class, 'author_id');
    }
}

beforeEach(function (): void {
    Schema::dropIfExists('perf_slice1_articles');
    Schema::dropIfExists('perf_slice1_authors');

    Schema::create('perf_slice1_authors', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    Schema::create('perf_slice1_articles', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('author_id');
        $table->string('title');
        $table->string('status');
    });

    $a1 = PerfSlice1Author::query()->create(['name' => 'Ada']);
    $a2 = PerfSlice1Author::query()->create(['name' => 'Grace']);

    for ($i = 1; $i <= 6; $i++) {
        PerfSlice1Article::query()->create([
            'author_id' => $i % 2 === 0 ? $a1->id : $a2->id,
            'title' => 'Article '.$i,
            'status' => 'published',
        ]);
    }
});

afterEach(function (): void {
    Schema::dropIfExists('perf_slice1_articles');
    Schema::dropIfExists('perf_slice1_authors');
    config()->set('page-performance.hydration_threshold', 500);
    config()->set('page-performance.cache_duplicate_threshold', 3);
    config()->set('page-performance.explain_min_rows', 100);
    ExplainTableCatalog::flush();
});

it('captures exact Eloquent lazy-loading relations, model hydration, duplicate cache reads, and restores lazy-loading state', function (): void {
    $wasPreventing = Model::preventsLazyLoading();
    Model::preventLazyLoading(false);

    config()->set('page-performance.hydration_threshold', 5);
    config()->set('page-performance.cache_duplicate_threshold', 2);

    Route::get('/slice1-nplus1', function (): string {
        Cache::put('site.theme', 'dark', 60);

        for ($k = 0; $k < 5; $k++) {
            Cache::get('site.theme');
        }

        $titles = [];

        foreach (PerfSlice1Article::query()->where('status', 'published')->get() as $article) {
            $titles[] = $article->title.' by '.$article->author->name;
        }

        return '<!doctype html><html lang="en"><head><title>Test</title><meta name="description" content="Desc"></head><body><h1>Articles</h1><p>'.implode(', ', $titles).'</p></body></html>';
    })->name('slice1.nplus1');

    $measurer = new PageMeasurer(warmup: 0, iterations: 1, explain: true);
    $result = $measurer->measure(MeasurableRoute::measurable('slice1.nplus1', 'slice1-nplus1'));
    $run = $result->representative();

    expect(Model::preventsLazyLoading())->toBeFalse()
        ->and($run)->not->toBeNull()
        ->and($run?->status)->toBe(200)
        ->and($run?->eloquentProfile['total_hydrated'] ?? 0)->toBeGreaterThanOrEqual(12)
        ->and($run?->eloquentProfile['lazy_loads'][0]['relation'] ?? '')->toBe('author')
        ->and($run?->eloquentProfile['lazy_loads'][0]['count'] ?? 0)->toBe(6)
        ->and($run?->cacheProfile['hits'] ?? 0)->toBeGreaterThanOrEqual(5)
        ->and($run?->cacheProfile['duplicate_reads'] ?? 0)->toBeGreaterThanOrEqual(4)
        ->and($run?->explainPlans)->not->toBeEmpty();

    $flags = [];
    foreach ($run?->explainPlans ?? [] as $plan) {
        foreach ($plan['flags'] as $f) {
            $flags[$f] = true;
        }
    }
    expect($flags)->toHaveKey('FULL-TABLE-SCAN');

    $labels = $result->diagnosis()->labels();
    expect($labels)->toContain('lazy-loading')
        ->and($labels)->toContain('model-hydration-heavy')
        ->and($labels)->toContain('cache-duplicate-reads');

    $report = new PageReport([$result], [], false);
    $arr = $report->toArray();
    expect($arr['eloquent'])->toHaveKey('slice1.nplus1')
        ->and($arr['cache'])->toHaveKey('slice1.nplus1');

    Model::preventLazyLoading($wasPreventing);
});

it('enforces read-only safety in QueryExplainAnalyzer and parses SQLite, MySQL, and PostgreSQL explain plans', function (): void {
    expect(QueryExplainAnalyzer::isSafeToExplain('select * from users where email = ?'))->toBeTrue()
        ->and(QueryExplainAnalyzer::isSafeToExplain('DELETE FROM users'))->toBeFalse()
        ->and(QueryExplainAnalyzer::isSafeToExplain('INSERT INTO users VALUES (1)'))->toBeFalse()
        ->and(QueryExplainAnalyzer::isSafeToExplain('SELECT 1; DROP TABLE users'))->toBeFalse()
        ->and(QueryExplainAnalyzer::isSafeToExplain('SELECT * FROM users FOR UPDATE'))->toBeFalse();

    $sqlite = QueryExplainAnalyzer::parseSqlitePlan([
        'SCAN perf_slice1_articles',
        'USE TEMP B-TREE FOR ORDER BY',
        'USE TEMP B-TREE FOR GROUP BY',
    ]);
    expect($sqlite['flags'])->toBe(['FULL-TABLE-SCAN', 'USING-FILESORT', 'USING-TEMPORARY'])
        ->and($sqlite['tables_scanned'])->toBe(['perf_slice1_articles']);

    $mysql = QueryExplainAnalyzer::parseMysqlPlan([
        ['table' => 'orders', 'type' => 'ALL', 'key' => null, 'Extra' => 'Using where; Using temporary; Using filesort'],
    ]);
    expect($mysql['flags'])->toBe(['FULL-TABLE-SCAN', 'USING-FILESORT', 'USING-TEMPORARY'])
        ->and($mysql['tables_scanned'])->toBe(['orders']);

    $pgsql = QueryExplainAnalyzer::parsePgsqlPlan([
        'Node Type' => 'Sort',
        'Plans' => [
            ['Node Type' => 'Seq Scan', 'Relation Name' => 'invoices'],
        ],
    ]);
    expect($pgsql['flags'])->toBe(['USING-FILESORT', 'FULL-TABLE-SCAN'])
        ->and($pgsql['tables_scanned'])->toBe(['invoices']);

    expect(QueryExplainAnalyzer::suggestIndex(
        'select id from orders where customer_id = ? and status = ? order by created_at desc',
        'orders',
    ))->toBe('Consider index on orders(customer_id, status, created_at)');
});

it('labels a scan of a tiny table SMALL-TABLE-SCAN and keeps a big or unknown table a FULL-TABLE-SCAN', function (): void {
    $pgsql = QueryExplainAnalyzer::parsePgsqlPlan([
        'Node Type' => 'Nested Loop',
        'Plans' => [
            ['Node Type' => 'Seq Scan', 'Relation Name' => 'sessions', 'Plan Rows' => 1],
            ['Node Type' => 'Seq Scan', 'Relation Name' => 'orders', 'Plan Rows' => 1, 'Filter' => '(status = $1)'],
        ],
    ]);

    // A filtered scan's Plan Rows counts the rows after the filter, so it never stands for the table size.
    expect($pgsql['table_rows'])->toBe(['sessions' => 1]);

    $classified = QueryExplainAnalyzer::classifySmallTables($pgsql['flags'], $pgsql['tables_scanned'], $pgsql['table_rows'], 100);
    expect($classified)->toBe([
        'flags' => ['FULL-TABLE-SCAN', 'SMALL-TABLE-SCAN'],
        'tables_scanned' => ['orders'],
        'small_tables' => ['sessions'],
    ]);

    $mysql = QueryExplainAnalyzer::parseMysqlPlan([
        ['table' => 'countries', 'type' => 'ALL', 'key' => null, 'rows' => 20, 'Extra' => 'Using filesort'],
    ]);
    expect($mysql['table_rows'])->toBe(['countries' => 20])
        ->and(QueryExplainAnalyzer::classifySmallTables($mysql['flags'], $mysql['tables_scanned'], $mysql['table_rows'], 100))
        ->toBe(['flags' => ['SMALL-TABLE-SCAN', 'USING-FILESORT'], 'tables_scanned' => [], 'small_tables' => ['countries']])
        ->and(QueryExplainAnalyzer::classifySmallTables($mysql['flags'], $mysql['tables_scanned'], $mysql['table_rows'], 20)['flags'])
        ->toBe(['FULL-TABLE-SCAN', 'USING-FILESORT'])
        ->and(QueryExplainAnalyzer::classifySmallTables($mysql['flags'], $mysql['tables_scanned'], ['countries' => 20], 0)['flags'])
        ->toBe(['FULL-TABLE-SCAN', 'USING-FILESORT'])
        ->and(QueryExplainAnalyzer::classifySmallTables(['FULL-TABLE-SCAN'], ['orders'], [], 100)['flags'])
        ->toBe(['FULL-TABLE-SCAN']);
});

it('asks PostgreSQL for a table size once, and only for a table the plan gives no size for', function (): void {
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('selectOne')
        ->once()
        ->with('select reltuples::bigint as estimate from pg_class where oid = to_regclass(?)', ['orders'])
        ->andReturn((object) ['estimate' => 12]);

    $rows = QueryExplainAnalyzer::knownTableRows(['sessions', 'orders'], ['sessions' => 1], $connection, 'pgsql');
    $again = QueryExplainAnalyzer::knownTableRows(['orders'], [], $connection, 'pgsql');

    expect($rows)->toBe(['sessions' => 1, 'orders' => 12])
        ->and($again)->toBe(['orders' => 12])
        ->and(QueryExplainAnalyzer::knownTableRows(['orders'], [], Mockery::mock(ConnectionInterface::class), 'sqlite'))->toBe([]);
});

it('gives no table size for a never-analyzed PostgreSQL table or a failed catalog lookup', function (): void {
    $neverAnalyzed = Mockery::mock(ConnectionInterface::class);
    $neverAnalyzed->shouldReceive('selectOne')->once()->andReturn((object) ['estimate' => -1]);
    $failing = Mockery::mock(ConnectionInterface::class);
    $failing->shouldReceive('selectOne')->once()->andThrow(new RuntimeException('permission denied for pg_class'));

    expect(ExplainTableCatalog::estimatedRows($neverAnalyzed, 'pgsql', 'drafts'))->toBeNull()
        ->and(ExplainTableCatalog::estimatedRows($failing, 'pgsql', 'audit_logs'))->toBeNull();
});

it('suggests no index that an existing index already starts with', function (): void {
    expect(ExplainIndexAdvisor::coveredByExistingIndex(['customer_id', 'status'], [['id'], ['Customer_ID', 'status', 'created_at']]))->toBeTrue()
        ->and(ExplainIndexAdvisor::coveredByExistingIndex(['customer_id', 'status'], [['status', 'customer_id']]))->toBeFalse()
        ->and(ExplainIndexAdvisor::coveredByExistingIndex(['customer_id', 'status'], [['customer_id']]))->toBeFalse()
        ->and(ExplainIndexAdvisor::coveredByExistingIndex([], [['customer_id']]))->toBeFalse();

    $sql = 'select * from perf_slice1_articles where title like ?';
    $before = QueryExplainAnalyzer::explainQuery($sql, ['%x%']);

    expect($before['flags'] ?? [])->toContain('FULL-TABLE-SCAN')
        ->and($before['index_suggestion'] ?? null)->toBe('Consider index on perf_slice1_articles(title)');

    Schema::table('perf_slice1_articles', function (Blueprint $table): void {
        $table->index(['title', 'status']);
    });

    // The catalog keeps each table's indexes for the sweep: a new index shows after a flush.
    expect(ExplainTableCatalog::indexColumns(DB::connection(), 'perf_slice1_articles'))->not->toContain(['title', 'status']);
    ExplainTableCatalog::flush();
    expect(ExplainTableCatalog::indexColumns(DB::connection(), 'perf_slice1_articles'))->toContain(['title', 'status']);

    $after = QueryExplainAnalyzer::explainQuery($sql, ['%x%']);

    expect($after)->not->toBeNull()
        ->and($after['flags'] ?? [])->toContain('FULL-TABLE-SCAN')
        ->and($after['small_tables'] ?? null)->toBe([])
        ->and($after)->toHaveKey('index_suggestion')
        ->and($after['index_suggestion'] ?? null)->toBeNull();
});

it('detects plain PHP database, cache, HTTP, config, and queue performance anti-patterns without false positives', function (): void {
    $root = sys_get_temp_dir().'/perf-php-rules-'.uniqid();
    mkdir($root.'/app/Http/Controllers', 0755, true);
    mkdir($root.'/app/Jobs', 0755, true);
    mkdir($root.'/config', 0755, true);

    file_put_contents($root.'/app/Http/Controllers/OrderController.php', <<<'PHP'
<?php
namespace App\Http\Controllers;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class OrderController
{
    public function index(array $ids): array
    {
        $users = User::all();
        $cnt = Order::where('paid', true)->get()->count();
        $secret = env('CUSTOM_SECRET');
        foreach ($ids as $id) {
            $x = Arr::get($ids, 0);
            $order = Order::find($id);
            $order->save();
            Cache::get('order.'.$id);
            Http::get('https://example.test/'.$id);
        }
        return [$users, $cnt, $secret];
    }
}
PHP);

    file_put_contents($root.'/app/Jobs/SendInvoice.php', <<<'PHP'
<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;

final class SendInvoice implements ShouldQueue
{
    use SerializesModels;
}
PHP);

    file_put_contents($root.'/app/Jobs/CleanJob.php', <<<'PHP'
<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\SerializesModels;

final class CleanJob implements ShouldQueue
{
    use SerializesModels;
    public function __construct(#[WithoutRelations] public object $order) {}
}
PHP);

    file_put_contents($root.'/config/demo.php', "<?php\nreturn ['k' => env('DEMO_KEY')];\n");

    $scan = (new CodeAuditor)->scanFiles($root, [
        $root.'/app/Http/Controllers/OrderController.php',
        $root.'/app/Jobs/SendInvoice.php',
        $root.'/app/Jobs/CleanJob.php',
        $root.'/config/demo.php',
    ]);

    $rules = array_map(static fn ($f): string => $f->file.':'.$f->rule, $scan['findings']);

    expect($rules)->toContain('app/Http/Controllers/OrderController.php:php-unbounded-get')
        ->and($rules)->toContain('app/Http/Controllers/OrderController.php:php-collection-count')
        ->and($rules)->toContain('app/Http/Controllers/OrderController.php:php-env-outside-config')
        ->and($rules)->toContain('app/Http/Controllers/OrderController.php:php-query-in-loop')
        ->and($rules)->toContain('app/Http/Controllers/OrderController.php:php-cache-in-loop')
        ->and($rules)->toContain('app/Http/Controllers/OrderController.php:php-http-in-loop')
        ->and($rules)->toContain('app/Jobs/SendInvoice.php:php-job-missing-without-relations')
        ->and($rules)->not->toContain('app/Jobs/CleanJob.php:php-job-missing-without-relations')
        ->and($rules)->not->toContain('config/demo.php:php-env-outside-config');

    // Clean up temp fixtures.
    @unlink($root.'/app/Http/Controllers/OrderController.php');
    @unlink($root.'/app/Jobs/SendInvoice.php');
    @unlink($root.'/app/Jobs/CleanJob.php');
    @unlink($root.'/config/demo.php');
});

it('runs perf:doctor --json and reports structured Laravel runtime health checks', function (): void {
    $exit = Artisan::call('perf:doctor', ['--json' => true]);
    $out = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0)
        ->and($out['summary']['total'])->toBeGreaterThanOrEqual(9)
        ->and(array_column($out['checks'], 'name'))->toContain('config:cache', 'route:cache', 'opcache', 'Model::preventLazyLoading');
});

it('tracks CacheProfiler hit ratio and repeated miss keys accurately', function (): void {
    $profiler = new CacheProfiler;
    $profiler->recordHit('k1');
    $profiler->recordHit('k1');
    $profiler->recordMiss('k2');
    $profiler->recordMiss('k2');
    $profiler->recordWrite('k2');

    $arr = $profiler->toArray();
    expect($arr['hits'])->toBe(2)
        ->and($arr['misses'])->toBe(2)
        ->and($arr['writes'])->toBe(1)
        ->and($arr['hit_ratio'])->toBe(50.0)
        ->and($arr['duplicate_reads'])->toBe(2)
        ->and($arr['repeated_miss_keys'])->toBe(['k2' => 2]);

    $eloquent = new EloquentProfiler;
    $eloquent->recordHydration('App\\Models\\User', 3);
    $eloquent->recordHydration('App\\Models\\Order', 10);
    expect(array_key_first($eloquent->byModel()))->toBe('App\\Models\\Order');
});

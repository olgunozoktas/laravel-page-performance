<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Olgun\PagePerformance\QueryBottleneckAnalyzer;
use Olgun\PagePerformance\QueryDigest;
use Olgun\PagePerformance\Trace\ProfilerHtmlRenderer;
use Olgun\PagePerformance\Trace\TraceRecorder;
use Olgun\PagePerformance\Trace\TraceStore;

it('flags actionable SQL anti-patterns and stays silent on safe SQL', function (): void {
    expect(QueryBottleneckAnalyzer::sqlFlags('select * from "posts"'))->toContain('SELECT *')
        ->and(QueryBottleneckAnalyzer::sqlFlags('SELECT DISTINCT * FROM users'))->toContain('SELECT *')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select "posts".* from "posts" inner join "users"'))->toContain('SELECT *')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select `posts`.*, `users`.`name` from `posts`'))->toContain('SELECT *')
        ->and(QueryBottleneckAnalyzer::sqlFlags("select id from users where email like '%alice%'"))->toContain('LEADING-%')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from users where email like ?', true))->toContain('LEADING-%')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from users where lower(email) = ?'))->toContain('FUNC-IN-WHERE')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from orders where date(created_at) = ?'))->toContain('FUNC-IN-WHERE')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from posts limit 20 offset 250'))->toContain('OFFSET')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from posts limit 20 offset ?'))->toContain('OFFSET')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from posts order by rand() limit 5'))->toContain('ORDER-RAND')
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from posts order by RANDOM() limit 5'))->toContain('ORDER-RAND');

    // Honest negatives: never false-positive on count(*), EXISTS subqueries, arithmetic, prefix LIKE, or small offsets.
    expect(QueryBottleneckAnalyzer::sqlFlags('select count(*) as aggregate from "posts"'))->toBe([])
        ->and(QueryBottleneckAnalyzer::sqlFlags('select exists(select * from "users" where "email" = ?) as "exists"'))->toBe([])
        ->and(QueryBottleneckAnalyzer::sqlFlags('select "id", "title" from "posts" where exists (select * from "comments" where "comments"."post_id" = "posts"."id")'))->toBe([])
        ->and(QueryBottleneckAnalyzer::sqlFlags('select "id", "price" * 2 as total from "items"'))->toBe([])
        ->and(QueryBottleneckAnalyzer::sqlFlags("select id from users where name like 'alice%'"))->toBe([])
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from posts limit 20 offset 0'))->toBe([])
        ->and(QueryBottleneckAnalyzer::sqlFlags('select id from posts limit 20 offset 40'))->toBe([]);
});

it('detects slow queries, cumulative top shapes, and never retains raw binding values', function (): void {
    $secretEmail = 'secret-customer-email@example.test';
    $secretWildcard = '%secret-billing-token%';

    $queries = [
        [
            'sql' => 'select * from "users" where "email" like ?',
            'bindings' => QueryDigest::bindingKey([$secretWildcard]),
            'ms' => 82.4,
            'location' => 'app/Http/Controllers/UserSearchController.php:42',
        ],
        [
            'sql' => 'select "id", "name" from "users" where "email" = ?',
            'bindings' => QueryDigest::bindingKey([$secretEmail]),
            'ms' => 12.0,
            'location' => 'app/Http/Controllers/UserSearchController.php:55',
        ],
        [
            'sql' => 'select "id", "name" from "users" where "email" = ?',
            'bindings' => QueryDigest::bindingKey([$secretEmail]),
            'ms' => 14.0,
            'location' => 'app/Http/Controllers/UserSearchController.php:55',
        ],
    ];

    for ($i = 1; $i <= 5; $i++) {
        $queries[] = [
            'sql' => 'select "id", "title" from "orders" where "user_id" = ?',
            'bindings' => QueryDigest::bindingKey([$i]),
            'ms' => 10.0,
            'location' => 'app/Http/Controllers/UserSearchController.php:70',
        ];
    }

    $digest = QueryDigest::of($queries);

    $slow = $digest->slowQueries(50.0);
    expect($slow)->toHaveCount(1)
        ->and($slow[0]['ms'])->toBe(82.4)
        ->and($slow[0]['flags'])->toContain('SLOW', 'SELECT *', 'LEADING-%')
        ->and($slow[0]['location'])->toBe('app/Http/Controllers/UserSearchController.php:42');

    // Exact threshold boundary check: 50.0 ms qualifies when threshold is 50.0, does not at 82.5.
    expect($digest->slowQueries(82.4))->toHaveCount(1)
        ->and($digest->slowQueries(82.5))->toBe([]);

    $shapes = $digest->topShapes(10, 50.0);
    expect($shapes)->toHaveCount(3)
        // Ranked by cumulative total_ms: 82.4 > 50.0 (5x10) > 26.0 (12+14)
        ->and($shapes[0]['total_ms'])->toBe(82.4)
        ->and($shapes[0]['flags'])->toContain('SLOW', 'SELECT *', 'LEADING-%')
        ->and($shapes[1]['total_ms'])->toBe(50.0)
        ->and($shapes[1]['runs'])->toBe(5)
        ->and($shapes[1]['distinct_bindings'])->toBe(5)
        ->and($shapes[1]['flags'])->toContain('N+1')
        ->and($shapes[1]['flags'])->not->toContain('SLOW')
        ->and($shapes[2]['total_ms'])->toBe(26.0)
        ->and($shapes[2]['avoidable'])->toBe(1)
        ->and($shapes[2]['flags'])->toContain('DUP');

    // Zero PII guarantee across every new accessor.
    $serialized = json_encode([
        'entries' => $digest->entries(),
        'slow' => $slow,
        'shapes' => $shapes,
    ], JSON_THROW_ON_ERROR);

    expect($serialized)->not->toContain($secretEmail)
        ->and($serialized)->not->toContain($secretWildcard)
        ->and($serialized)->not->toContain('secret-billing-token');
});

it('reports per-page query bottlenecks with perf:pages --queries in JSON and terminal output', function (): void {
    Schema::dropIfExists('qb_items');
    Schema::create('qb_items', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
    });

    for ($i = 1; $i <= 6; $i++) {
        DB::table('qb_items')->insert(['title' => 'Item '.$i]);
    }

    Route::get('/qb-heavy', function (): string {
        // Repeated SELECT *
        DB::table('qb_items')->where('id', 1)->first();
        DB::table('qb_items')->where('id', 1)->first();

        // Parameterized leading wildcard LIKE with sensitive value
        DB::table('qb_items')->select('id', 'title')->where('title', 'like', '%secret-needle%')->get();

        // N+1 loop (5 distinct bindings)
        for ($i = 1; $i <= 5; $i++) {
            DB::table('qb_items')->select('id')->where('id', $i)->first();
        }

        return '<html><body>ok</body></html>';
    })->name('qb.heavy');

    Route::get('/qb-empty', fn (): string => '<html><body>no db</body></html>')->name('qb.empty');

    config()->set('page-performance.include', ['qb.']);

    $exit = Artisan::call('perf:pages', [
        '--only' => 'qb.heavy',
        '--repeat' => 1,
        '--queries' => true,
        '--slow-query-ms' => '0',
        '--json' => true,
    ]);

    expect($exit)->toBe(0);

    $rawJson = Artisan::output();
    expect($rawJson)->not->toContain('secret-needle');

    /** @var array<string, mixed> $payload */
    $payload = json_decode($rawJson, true, flags: JSON_THROW_ON_ERROR);
    expect($payload)->toHaveKey('query_breakdown');

    /** @var array<string, list<array<string, mixed>>> $breakdown */
    $breakdown = $payload['query_breakdown'];
    expect($breakdown)->toHaveKey('qb.heavy');

    $shapes = $breakdown['qb.heavy'];
    expect(count($shapes))->toBeGreaterThanOrEqual(3);

    $allFlags = [];

    foreach ($shapes as $shape) {
        /** @var list<string> $flags */
        $flags = $shape['flags'];
        $allFlags = [...$allFlags, ...$flags];
    }

    expect($allFlags)->toContain('SLOW', 'DUP', 'N+1', 'SELECT *', 'LEADING-%');

    // Terminal rendering with --queries shows the table; zero-query page shows the clean empty notice.
    $this->artisan('perf:pages', [
        '--only' => 'qb.heavy',
        '--repeat' => 1,
        '--queries' => true,
        '--slow-query-ms' => '0',
    ])
        ->expectsOutputToContain('Database Query Breakdown')
        ->expectsOutputToContain('LEADING-%')
        ->assertSuccessful();

    $this->artisan('perf:pages', [
        '--only' => 'qb.empty',
        '--repeat' => 1,
        '--queries' => true,
    ])
        ->expectsOutputToContain('No database queries were executed')
        ->assertSuccessful();
});

it('reports per-request query bottlenecks with perf:requests --queries', function (): void {
    Schema::dropIfExists('qb_notes');
    Schema::create('qb_notes', function (Blueprint $table): void {
        $table->id();
        $table->string('body');
    });

    Route::post('/qb-notes', function (Request $request) {
        DB::table('qb_notes')->insert(['body' => (string) $request->json('body')]);
        DB::table('qb_notes')->where('body', 'like', '%private-api-secret%')->get();

        return response()->json(['saved' => true], 201);
    });

    config()->set('page-performance.requests', [
        'qb.notes.store' => [
            'method' => 'POST',
            'path' => '/qb-notes',
            'json' => ['body' => 'hello'],
        ],
    ]);
    config()->set('page-performance.unbudgeted', [
        'qb.notes.store' => 'Query breakdown feature test.',
    ]);

    $exit = Artisan::call('perf:requests', [
        '--only' => 'qb.notes.store',
        '--repeat' => 1,
        '--queries' => true,
        '--slow-query-ms' => '0',
        '--json' => true,
    ]);

    expect($exit)->toBe(0);

    $rawJson = Artisan::output();
    expect($rawJson)->not->toContain('private-api-secret');

    /** @var array<string, mixed> $payload */
    $payload = json_decode($rawJson, true, flags: JSON_THROW_ON_ERROR);
    expect($payload['query_breakdown']['qb.notes.store'] ?? null)->toBeArray()->not->toBeEmpty();

    $flags = array_merge(...array_column($payload['query_breakdown']['qb.notes.store'], 'flags'));
    expect($flags)->toContain('SLOW', 'SELECT *', 'LEADING-%');
});

it('records normalized sql_queries in TraceRecorder, prints them in perf:trace:show, and renders SQL panel in profiler UI', function (): void {
    $traceDir = storage_path('framework/testing-qb-trace-'.uniqid());
    File::ensureDirectoryExists($traceDir);

    try {
        config()->set('page-performance.slow_query_ms', 40.0);
        config()->set('page-performance.trace.path', $traceDir);
        app()->singleton(TraceStore::class, fn (): TraceStore => new TraceStore($traceDir));

        $recorder = new TraceRecorder;
        $recorder->startRequest('/orders', 'GET');
        $recorder->recordQuery('select * from "orders" where lower(email) = ? and code like ?', 68.5, ['secret@example.test', '%VIP%']);
        $recorder->recordQuery('select "id" from "items" where "id" = 10', 2.1);
        $recorder->recordQuery('select "id" from "items" where "id" = 11', 2.4);

        $trace = $recorder->finalize();

        expect($trace['sql_queries'])->toHaveCount(2)
            ->and($trace['sql_queries'][0]['total_ms'])->toBe(68.5)
            ->and($trace['sql_queries'][0]['flags'])->toContain('SLOW', 'SELECT *', 'LEADING-%', 'FUNC-IN-WHERE')
            ->and($trace['sql_queries'][1]['runs'])->toBe(2)
            ->and($trace['sql_queries'][1]['flags'])->toContain('DUP')
            ->and(implode(' ', $trace['recommendations']))->toContain('Slow SQL query detected')
            ->and(json_encode($trace, JSON_THROW_ON_ERROR))->not->toContain('secret@example.test')
            ->and(json_encode($trace, JSON_THROW_ON_ERROR))->not->toContain('%VIP%');

        /** @var TraceStore $store */
        $store = app(TraceStore::class);
        $id = $store->store($trace);

        $this->artisan('perf:trace:show', ['id' => $id])
            ->expectsOutputToContain('SQL Queries (normalized, zero bindings):')
            ->expectsOutputToContain('FUNC-IN-WHERE')
            ->expectsOutputToContain('Slow SQL query detected')
            ->assertSuccessful();

        expect(ProfilerHtmlRenderer::renderProfilerPage())
            ->toContain('Slowest SQL Queries (Normalized, Zero Bindings)')
            ->toContain('sql-rows');
    } finally {
        if (is_dir($traceDir)) {
            File::deleteDirectory($traceDir);
        }
    }
});

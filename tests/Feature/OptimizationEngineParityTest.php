<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\View\AppendableAttributeValue;
use Illuminate\View\ComponentAttributeBag;
use Olgun\PagePerformance\Audit\CodeAuditor;
use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Audit\RustAuditorBridge;
use Olgun\PagePerformance\Blade\BladeAttributeBag;
use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladePlanAnalyzer;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Html\SvgSpriteDeduplicator;
use Olgun\PagePerformance\MeasurableRoute;
use Olgun\PagePerformance\PageMeasurer;
use Olgun\PagePerformance\PagePerformance;
use Olgun\PagePerformance\QueryDigest;
use Olgun\PagePerformance\SnapshotReader;
use Olgun\PagePerformance\Trace\TraceRecorder;

it('deduplicates repeated inline SVGs in a single linear pass with case-insensitive detection and preserves unsafe SVGs', function (): void {
    $star = '<svg class="icon" viewBox="0 0 24 24" fill="none"><path stroke-linecap="round" stroke-linejoin="round" d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" /></svg>';
    $upperStar = '<SVG class="icon-upper" viewBox="0 0 24 24" fill="none"><path stroke-linecap="round" stroke-linejoin="round" d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" /></SVG>';
    $unsafe = '<svg class="grad" viewBox="0 0 24 24"><defs><linearGradient id="g1"><stop offset="0%"/></linearGradient></defs><rect width="24" height="24" fill="url(#g1)" /></svg>';

    $html = '<!doctype html><html lang="en"><body>'.str_repeat('<div>'.$star.'</div>', 12).'<div>'.$upperStar.'</div><div>'.$unsafe.'</div></body></html>';

    $res = SvgSpriteDeduplicator::deduplicate($html);

    expect($res['hoisted'])->toBe(1)
        ->and($res['replaced'])->toBe(13)
        ->and($res['bytes_saved'])->toBeGreaterThan(500)
        ->and(substr_count($res['html'], '<use href="#pp-svg-'))->toBe(13)
        ->and($res['html'])->toContain('<linearGradient id="g1">')
        ->and($res['html'])->toContain('<svg aria-hidden="true" data-no-sprite style="display:none"><defs><symbol');
});

it('keeps BladeAttributeBag fast-path merge in exact parity with Laravel ComponentAttributeBag', function (): void {
    $defaults = [
        'class' => 'inline-flex px-2 & "quoted"',
        'style' => 'color: red',
        'data-token' => new AppendableAttributeValue('a'),
        'type' => 'button',
    ];

    // Empty bag fast-path parity.
    $emptyFast = (new BladeAttributeBag)->merge($defaults);
    $emptyLaravel = (new ComponentAttributeBag)->merge($defaults);
    expect($emptyFast->getAttributes())->toBe($emptyLaravel->getAttributes())
        ->and((string) $emptyFast)->toBe((string) $emptyLaravel);

    // Populated bag merge parity.
    $initial = [
        'class' => 'mt-2',
        'style' => 'font-weight: bold',
        'data-token' => 'b',
        'type' => 'submit',
        'id' => 'save-btn',
    ];

    $fast = (new BladeAttributeBag($initial))->merge($defaults);
    $laravel = (new ComponentAttributeBag($initial))->merge($defaults);

    expect($fast->getAttributes()['class'])->toBe($laravel->getAttributes()['class'])
        ->and($fast->getAttributes()['style'])->toBe($laravel->getAttributes()['style'])
        ->and($fast->getAttributes()['type'])->toBe('submit')
        ->and($fast->getAttributes()['id'])->toBe('save-btn');
});

it('evaluates dynamic attributes once per memo miss and serves hits via single-call memoFetchFor', function (): void {
    $dir = sys_get_temp_dir().'/perf-opt-memo-'.uniqid();
    mkdir($dir, 0755, true);
    file_put_contents($dir.'/pill.blade.php', "@props(['label'])\n<span class=\"pill\">{{ \$label }}</span>");

    Blade::anonymousComponentPath($dir, 'optmemo');
    PagePerformance::optimize()->in($dir, memo: true);

    /** @var BladeCompiler $compiler */
    $compiler = app(BladeCompiler::class);
    $compiled = $compiler->compile('<x-optmemo::pill :label="$next()" />');

    expect($compiled)->toContain('$__perfMemoAttrs =')
        ->and($compiled)->toContain('memoFetchFor(')
        ->and(substr_count($compiled, '$next()'))->toBe(1);

    $calls = 0;
    $next = static function () use (&$calls): string {
        $calls++;

        return 'Alpha';
    };

    $out1 = Blade::render('<x-optmemo::pill :label="$next()" />', ['next' => $next]);
    $out2 = Blade::render('<x-optmemo::pill :label="$next()" />', ['next' => $next]);

    expect($calls)->toBe(2)
        ->and(trim($out1))->toBe('<span class="pill">Alpha</span>')
        ->and(trim($out2))->toBe('<span class="pill">Alpha</span>')
        ->and(app(BladeRuntime::class)->memoCount())->toBe(1);
});

it('folds repeated component call sites cleanly with cached wrapper and safety checks', function (): void {
    $dir = sys_get_temp_dir().'/perf-opt-fold-'.uniqid();
    mkdir($dir, 0755, true);
    file_put_contents($dir.'/chip.blade.php', "@props(['text' => 'Default'])\n<em {{ \$attributes->merge(['class' => 'chip']) }}>{{ \$text }}</em>");

    Blade::anonymousComponentPath($dir, 'optfold');
    PagePerformance::optimize()->autoSafeFold(true)->in($dir, fold: true);

    $tpl = implode('', array_map(
        static fn (int $i): string => '<x-optfold::chip :text="$t'.$i.'" class="c-'.$i.'" />',
        range(1, 15),
    ));

    $vars = [];
    foreach (range(1, 15) as $i) {
        $vars['t'.$i] = 'Val'.$i;
    }

    $rendered = Blade::render($tpl, $vars);

    expect($rendered)->toContain('<em class="chip c-1">Val1</em>')
        ->and($rendered)->toContain('<em class="chip c-15">Val15</em>');
});

it('audits HTML only on the median run, caches gzip bytes, and releases non-representative HTML bodies', function (): void {
    Route::get('/perf-opt-sweep-page', static function () {
        DB::select('select 1');

        return response(
            '<!doctype html><html lang="en"><head><title>Sweep</title><meta name="description" content="Ok"></head><body><h1>Sweep</h1>'.str_repeat('<p>Item</p>', 40).'</body></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8'],
        );
    })->name('perf.opt.sweep');

    $measurer = new PageMeasurer(warmup: 1, iterations: 3, auditHtml: true);
    $result = $measurer->measure(MeasurableRoute::measurable('perf.opt.sweep', 'perf-opt-sweep-page'));

    $rep = $result->representative();
    expect($rep)->not->toBeNull()
        ->and($result->coldMs)->toBeGreaterThan(0.0)
        ->and($rep->htmlAudit)->not->toBeNull()
        ->and($rep->precomputedCompressedBytes)->not->toBeNull()
        ->and($rep->compressedBytes())->toBe($rep->precomputedCompressedBytes)
        ->and($rep->html)->not->toBe('')
        ->and($rep->queries->count())->toBe(1);

    $nonRepWithEmptyHtml = 0;
    foreach ($result->runs as $run) {
        if ($run !== $rep) {
            expect($run->html)->toBe('')
                ->and($run->htmlAudit)->toBeNull()
                ->and($run->bytes)->toBe($rep->bytes);
            $nonRepWithEmptyHtml++;
        }
    }

    expect($nonRepWithEmptyHtml)->toBe(2);
});

it('normalizes QueryDigest once and computes exact incremental self_time in TraceRecorder', function (): void {
    $digest = QueryDigest::of([
        ['sql' => "select * from users where id in (?, ?, ?)\n", 'bindings' => QueryDigest::bindingKey([1, 2, 3]), 'ms' => 2.5, 'location' => 'a.php:1'],
        ['sql' => 'select  *  from  users  where  id  in (?, ?)', 'bindings' => QueryDigest::bindingKey([1, 2, 3]), 'ms' => 1.5, 'location' => 'a.php:1'],
        ['sql' => 'select * from posts where id = ?', 'bindings' => QueryDigest::bindingKey([9]), 'ms' => 4.0, 'location' => 'b.php:2'],
    ]);

    $arr = $digest->toArray();
    expect($arr['queries'])->toBe(3)
        ->and($arr['total_ms'])->toBe(8.0)
        ->and($arr['avoidable'])->toBe(1)
        ->and($arr['repeated'])->toHaveCount(1)
        ->and($arr['slowest']['sql'])->toBe('select * from posts where id = ?');

    $rec = new TraceRecorder;
    $rec->startRequest('/nested', 'GET');
    $rec->startSpan('parent', 'compiled', 'parent.blade.php');
    usleep(2_000);
    $rec->startSpan('child', 'compiled', 'child.blade.php');
    usleep(3_000);
    $rec->stopSpan();
    usleep(2_000);
    $rec->stopSpan();

    $trace = $rec->finalize(1_000, 300, true);
    $byName = [];
    foreach ($trace['entries'] as $entry) {
        $byName[$entry['name']] = $entry;
    }

    expect($byName['parent']['children'])->toBe(1)
        ->and($byName['parent']['duration'])->toBeGreaterThan($byName['child']['duration'])
        ->and($byName['parent']['self_time'])->toBeGreaterThan(0.0)
        ->and($byName['parent']['self_time'])->toBeLessThan($byName['parent']['duration'])
        ->and($byName['child']['self_time'])->toBe($byName['child']['duration']);
});

it('preserves exact HTML auditor, SnapshotReader, PHP/Rust CodeAuditor, and BladePlanAnalyzer parity after fast guards', function (): void {
    $html = '<!doctype html><html lang="en"><head><title>Page</title><meta name="description" content="Desc"></head><body><h1>Hello</h1><p>Plain text</p></body></html>';
    $audit = HtmlAuditor::audit($html);
    expect($audit->defects())->toBe([])
        ->and(SnapshotReader::read($html)->count())->toBe(0);

    $root = sys_get_temp_dir().'/perf-opt-parity-'.uniqid();
    mkdir($root.'/app/Livewire', 0755, true);
    mkdir($root.'/resources/views/components', 0755, true);

    file_put_contents($root.'/app/Livewire/Demo.php', "<?php\nnamespace App\\Livewire;\nuse Livewire\\Component;\nuse App\\Models\\Order;\nclass Demo extends Component {\n    public Order \$order;\n    public function render() {\n        \$rows = Order::where('open', true)->get();\n        return view('demo', compact('rows'));\n    }\n}\n");
    file_put_contents($root.'/resources/views/demo.blade.php', "@foreach(\$items as \$item)\n  <x-card :title=\"\$item->name\" />\n  <svg viewBox=\"0 0 24 24\"><path d=\"M0 0\"/></svg>\n@endforeach\n<div @scroll=\"onScroll()\" x-for=\"row in rows\"></div>\n");
    file_put_contents($root.'/resources/views/components/card.blade.php', "@props(['title' => 'Hi'])\n<div>{{ \$title }}</div>\n");

    $phpScan = (new CodeAuditor)->scan($root);
    $phpPlan = BladePlanAnalyzer::analyze([$root.'/resources/views/components'], $root);

    $phpRules = array_map(static fn ($f): string => $f->file.':'.$f->line.':'.$f->rule, $phpScan['findings']);
    expect($phpRules)->toContain('app/Livewire/Demo.php:6:lw-model-property')
        ->and($phpRules)->toContain('app/Livewire/Demo.php:8:livewire-render-queries')
        ->and($phpRules)->toContain('resources/views/demo.blade.php:2:blade-component-in-loop')
        ->and($phpRules)->toContain('resources/views/demo.blade.php:3:blade-inline-svg-in-loop')
        ->and($phpRules)->toContain('resources/views/demo.blade.php:5:alpine-unthrottled-scroll-resize')
        ->and($phpRules)->toContain('resources/views/demo.blade.php:5:alpine-x-for-no-key')
        ->and($phpPlan['summary']['fold'])->toBe(1);

    $bridge = RustAuditorBridge::fromConfig();

    if ($bridge->available()) {
        $rustScan = $bridge->scan($root, null, 'rust');
        $rustRules = array_map(static fn ($f): string => $f->file.':'.$f->line.':'.$f->rule, $rustScan['findings']);
        $rustPlan = $bridge->plan([$root.'/resources/views/components'], $root, 'rust');

        expect($rustRules)->toBe($phpRules)
            ->and($rustPlan['summary'])->toBe($phpPlan['summary']);
    }
});

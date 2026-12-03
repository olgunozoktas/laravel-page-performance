<?php

declare(strict_types=1);

use Illuminate\Contracts\Support\DeferringDisplayableValue;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\EncodedHtmlString;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\Component;
use Illuminate\View\ViewException;
use Olgun\PagePerformance\Blade\BladeEscaper;
use Olgun\PagePerformance\Blade\FragmentCacheStore;
use Olgun\PagePerformance\Blade\ParentEchoOptimizer;
use Olgun\PagePerformance\PagePerformance;

afterEach(function (): void {
    if (class_exists(EncodedHtmlString::class)) {
        EncodedHtmlString::flushState();
    }

    /** @var LaravelBladeCompiler $laravelBlade */
    $laravelBlade = app('blade.compiler');
    $laravelBlade->setEchoFormat(LaravelBladeCompiler::DEFAULT_ECHO_FORMAT);

    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::optimizeEchoes(true);
    PagePerformance::flushState();
    FragmentCacheStore::enable();
    Cache::flush();
    app()->setLocale('en');
});

it('routes flat parent Blade echoes through the fast escaper with exact Laravel parity and clean toggle restoration', function (): void {
    $expectedEscaper = BladeEscaper::callablePhp();
    $template = '<div data-alpine="@{{ keep }}">@verbatim{{ literal }}@endverbatim<h1>{{ $title }}</h1><span>{{ $num }}</span><p>{{ $nil }}</p><em>{{ $safe }}</em><strong>{{ $deferred }}</strong><b>{!! $raw !!}</b></div>';

    // Enabled by default: flat parent Blade view uses fast escaper directly (zero `echo e(`).
    $compiledOpt = Blade::compileString($template);
    expect($compiledOpt)->toContain('echo '.$expectedEscaper.'($title);')
        ->and($compiledOpt)->not->toContain('echo e(');

    // Toggle off via optimizeEchoes(false) restores stock Laravel `e(%s)`.
    PagePerformance::optimizeEchoes(false);
    $compiledOff = Blade::compileString('<h1>{{ $title }}</h1>');
    expect($compiledOff)->toBe('<h1><?php echo e($title); ?></h1>');

    // Re-enabling restores fast escaper; disable() restores stock `e(%s)`.
    PagePerformance::optimizeEchoes(true);
    expect(Blade::compileString('<h1>{{ $title }}</h1>'))->toBe('<h1><?php echo '.$expectedEscaper.'($title); ?></h1>');

    PagePerformance::disable();
    expect(Blade::compileString('<h1>{{ $title }}</h1>'))->toBe('<h1><?php echo e($title); ?></h1>');

    // Byte-for-byte HTML parity across XSS strings, numbers, null, Htmlable, DeferringDisplayableValue, raw, @verbatim, @{{}}.
    $deferred = new class implements DeferringDisplayableValue
    {
        public function resolveDisplayableValue(): Htmlable
        {
            return new HtmlString('<i>deferred</i>');
        }
    };

    $vars = [
        'title' => '<script>"a"&\'b\'</script>',
        'num' => 42,
        'nil' => null,
        'safe' => new HtmlString('<u>ok</u>'),
        'deferred' => $deferred,
        'raw' => '<mark>raw</mark>',
    ];

    PagePerformance::disable();
    Artisan::call('view:clear');
    Component::flushCache();
    $stockHtml = Blade::render($template, $vars, deleteCachedView: true);

    PagePerformance::enable();
    Artisan::call('view:clear');
    Component::flushCache();
    $optHtml = Blade::render($template, $vars, deleteCachedView: true);

    expect($optHtml)->toBe($stockHtml);

    if (class_exists(EncodedHtmlString::class)) {
        EncodedHtmlString::encodeUsing(static fn ($val, bool $doubleEncode): string => '[ENC:'.$val.']');
        $customHtml = Blade::render('<p>{{ $v }}</p>', ['v' => 'hello'], deleteCachedView: true);
        EncodedHtmlString::flushState();
        expect($customHtml)->toBe('<p>[ENC:hello]</p>');
    }
});

it('never overwrites or clobbers a custom user Blade::setEchoFormat()', function (): void {
    /** @var LaravelBladeCompiler $laravelBlade */
    $laravelBlade = app('blade.compiler');
    $laravelBlade->setEchoFormat('strtoupper(e(%s))');

    expect(ParentEchoOptimizer::isStandardEcho($laravelBlade))->toBeFalse()
        ->and(ParentEchoOptimizer::enable($laravelBlade))->toBeFalse()
        ->and(ParentEchoOptimizer::currentFormat($laravelBlade))->toBe('strtoupper(e(%s))');

    PagePerformance::enable();
    expect(Blade::compileString('<p>{{ $name }}</p>'))->toBe('<p><?php echo strtoupper(e($name)); ?></p>');

    PagePerformance::disable();
    expect(ParentEchoOptimizer::currentFormat($laravelBlade))->toBe('strtoupper(e(%s))');
});

it('caches safe @perfCache fragments in L1 and L2 with locale isolation, nesting, invalidation, and clean exception abort', function (): void {
    $calls = 0;
    $compute = static function (string $label) use (&$calls): string {
        $calls++;

        return $label.'#'.$calls;
    };

    $tpl = '@perfCache("hero:card", 120)<section>{{ $compute("Hero") }}</section>@endPerfCache';

    $first = Blade::render($tpl, ['compute' => $compute], deleteCachedView: true);
    $second = Blade::render($tpl, ['compute' => $compute], deleteCachedView: true);

    expect($first)->toBe('<section>Hero#1</section>')
        ->and($second)->toBe('<section>Hero#1</section>')
        ->and($calls)->toBe(1)
        ->and(FragmentCacheStore::stats()['misses'])->toBe(1)
        ->and(FragmentCacheStore::stats()['l1_hits'])->toBe(1)
        ->and(FragmentCacheStore::stats()['stored'])->toBe(1);

    // Flush per-request L1 (simulating next HTTP request): L2 Cache store serves hit with 0 body executions!
    FragmentCacheStore::flushState();
    $third = Blade::render($tpl, ['compute' => $compute], deleteCachedView: true);

    expect($third)->toBe('<section>Hero#1</section>')
        ->and($calls)->toBe(1)
        ->and(FragmentCacheStore::stats()['store_hits'])->toBe(1);

    // Locale isolation: switching to 'tr' misses and stores under its own key.
    app()->setLocale('tr');
    $trOut = Blade::render($tpl, ['compute' => $compute], deleteCachedView: true);
    expect($trOut)->toBe('<section>Hero#2</section>')
        ->and($calls)->toBe(2);

    // Explicit forget() invalidates only the targeted locale key.
    expect(FragmentCacheStore::forget('hero:card', 'tr'))->toBeTrue();
    $trRebuilt = Blade::render($tpl, ['compute' => $compute], deleteCachedView: true);
    expect($trRebuilt)->toBe('<section>Hero#3</section>')
        ->and($calls)->toBe(3);

    // Nested @perfCache blocks work cleanly.
    app()->setLocale('en');
    $nested = '@perfCache("outer", 60)<div>Outer:@perfCache("inner", 60)<span>{{ $compute("Inner") }}</span>@endPerfCache</div>@endPerfCache';
    $nestedA = Blade::render($nested, ['compute' => $compute], deleteCachedView: true);
    $nestedB = Blade::render($nested, ['compute' => $compute], deleteCachedView: true);
    expect($nestedA)->toBe('<div>Outer:<span>Inner#4</span></div>')
        ->and($nestedB)->toBe($nestedA)
        ->and($calls)->toBe(4);

    // Exception inside @perfCache aborts buffer cleanly without caching partial output.
    $levelBefore = ob_get_level();
    $boomTpl = '@perfCache("boom", 60)<p>partial</p>@php throw new RuntimeException("frag boom"); @endphp@endPerfCache';
    expect(static fn (): string => Blade::render($boomTpl, [], deleteCachedView: true))
        ->toThrow(ViewException::class, 'frag boom');
    expect(ob_get_level())->toBe($levelBefore)
        ->and(Cache::get(FragmentCacheStore::scopedKey('boom')))->toBeNull();
});

it('refuses to cache @perfCache fragments containing CSRF tokens, Livewire snapshots, or CSP nonces', function (): void {
    $unsafePayloads = [
        'csrf-input' => '<form><input type="hidden" name="_token" value="tok-{{ $n }}"></form>',
        'csrf-meta' => '<meta name="csrf-token" content="meta-{{ $n }}">',
        'livewire-snapshot' => '<div wire:snapshot="{&quot;id&quot;:&quot;{{ $n }}&quot;}">LW</div>',
        'livewire-id' => '<div wire:id="lw-{{ $n }}">LW</div>',
        'csp-nonce' => '<script nonce="abc-{{ $n }}">window.x=1;</script>',
    ];

    foreach ($unsafePayloads as $key => $inner) {
        $tpl = "@perfCache('{$key}', 300){$inner}@endPerfCache";

        $first = Blade::render($tpl, ['n' => 1], deleteCachedView: true);
        $second = Blade::render($tpl, ['n' => 2], deleteCachedView: true);

        // Rendered HTML is output intact on EVERY render, never served stale from cache!
        expect($first)->toContain('1')
            ->and($second)->toContain('2')
            ->and($second)->not->toBe($first)
            ->and(Cache::get(FragmentCacheStore::scopedKey($key)))->toBeNull();
    }

    expect(FragmentCacheStore::stats()['skipped_unsafe'])->toBe(10);

    // Kill switch & non-positive TTL bypass cache completely.
    FragmentCacheStore::disable();
    $n = 0;
    $inc = static function () use (&$n): int {
        return ++$n;
    };
    $offTpl = '@perfCache("disabled-key", 300)<span>{{ $inc() }}</span>@endPerfCache';
    expect(Blade::render($offTpl, ['inc' => $inc], deleteCachedView: true))->toBe('<span>1</span>')
        ->and(Blade::render($offTpl, ['inc' => $inc], deleteCachedView: true))->toBe('<span>2</span>');

    FragmentCacheStore::enable();
    $zeroTtlTpl = '@perfCache("zero-ttl", 0)<span>{{ $inc() }}</span>@endPerfCache';
    expect(Blade::render($zeroTtlTpl, ['inc' => $inc], deleteCachedView: true))->toBe('<span>3</span>')
        ->and(Blade::render($zeroTtlTpl, ['inc' => $inc], deleteCachedView: true))->toBe('<span>4</span>');
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\FoldSafetyChecker;
use Olgun\PagePerformance\Blade\UnsafeFoldException;
use Olgun\PagePerformance\PagePerformance;

final class CustomDirectiveNonceCounter
{
    public static int $seq = 0;

    public static function next(): string
    {
        return 'nonce-'.(++self::$seq);
    }
}

beforeEach(function (): void {
    Artisan::call('view:clear');
    CustomDirectiveNonceCounter::$seq = 0;
    $this->compDir = storage_path('framework/testing-cdir-'.uniqid());
    File::ensureDirectoryExists($this->compDir);
    Blade::anonymousComponentPath($this->compDir, 'cdir');
    PagePerformance::optimize()->clear();
    PagePerformance::enable();
    PagePerformance::strictFold(false);
    PagePerformance::flushState();
});

afterEach(function (): void {
    PagePerformance::optimize()->clear();
    PagePerformance::strictFold(false);
    PagePerformance::flushState();
    BladeRuntime::clearInstance();

    if (is_dir($this->compDir)) {
        File::deleteDirectory($this->compDir);
    }
});

it('refuses to fold components containing third-party custom Blade directives unless wrapped in @unblaze', function (): void {
    Blade::directive('reqNonce', static fn (): string => '<?php echo \\CustomDirectiveNonceCounter::next(); ?>');

    expect(FoldSafetyChecker::isSafeToFold('<script nonce="@reqNonce"></script>', ['reqNonce']))->toBeFalse()
        ->and(FoldSafetyChecker::unsafeFoldReasons('<script nonce="@reqNonce"></script>', ['reqNonce'])[0] ?? '')->toContain('@reqNonce')
        ->and(FoldSafetyChecker::isSafeToFold('<div>@unblaze<script nonce="@reqNonce"></script>@endunblaze</div>', ['reqNonce']))->toBeTrue();

    File::put($this->compDir.'/script-shell.blade.php', '<div class="shell" data-nonce="@reqNonce"></div>');
    File::put($this->compDir.'/unblazed-shell.blade.php', '<div class="static-wrap">@unblaze<span data-nonce="@reqNonce"></span>@endunblaze</div>');

    PagePerformance::optimize()->in($this->compDir, fold: true);

    // Must fall back to compiled function and emit a fresh nonce on every render (never freeze nonce-1).
    $view = '<x-cdir::script-shell />';
    $compiled = app('blade.compiler')->compileString($view);
    expect($compiled)->not->toContain('nonce-1');

    $first = Blade::render($view);
    $second = Blade::render($view);
    expect($first)->toContain('data-nonce="nonce-1"')
        ->and($second)->toContain('data-nonce="nonce-2"');

    // When wrapped in @unblaze, outer static HTML folds while @reqNonce stays dynamic.
    $unblazedCompiled = app('blade.compiler')->compileString('<x-cdir::unblazed-shell />');
    expect($unblazedCompiled)->toContain('<div class="static-wrap">')
        ->and($unblazedCompiled)->toContain('CustomDirectiveNonceCounter::next()');

    // In strictFold mode, an unguarded custom directive throws UnsafeFoldException.
    PagePerformance::strictFold(true);
    expect(static fn (): string => app('blade.compiler')->compileString('<x-cdir::script-shell />'))
        ->toThrow(UnsafeFoldException::class, '@reqNonce');
});

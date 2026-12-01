<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\Blade\SpeculationRules;
use Olgun\PagePerformance\Http\Middleware\AddPerformanceHints;
use Symfony\Component\HttpFoundation\Cookie;

it('renders valid Speculation Rules excluding logout, admin, Livewire endpoints, and wire:navigate links', function (): void {
    $html = SpeculationRules::render(mode: 'prefetch', eagerness: 'moderate', excludePaths: ['/billing', '/billing/*']);

    expect($html)->toStartWith('<script type="speculationrules">')
        ->and($html)->toEndWith('</script>')
        ->and($html)->toContain('"/logout"')
        ->and($html)->toContain('"/logout/*"')
        ->and($html)->toContain('"/admin"')
        ->and($html)->toContain('"/livewire-*"')
        ->and($html)->toContain('"/billing"')
        ->and($html)->toContain('[wire\\\\:navigate]')
        ->and($html)->toContain('"eagerness":"moderate"');

    $viaDirective = Blade::render('@perfSpeculationRules');
    expect($viaDirective)->toContain('<script type="speculationrules">');
});

it('emits Link preload headers and enforces safe public Cache-Control invariants', function (): void {
    config()->set('page-performance.preload', [
        ['href' => '/fonts/inter.woff2', 'as' => 'font', 'type' => 'font/woff2'],
        ['href' => '/hero.webp', 'as' => 'image', 'fetchpriority' => 'high'],
    ]);

    Route::get('/public-static', fn () => response('<html><body>Public static</body></html>'))
        ->middleware(AddPerformanceHints::class.':60');

    Route::get('/public-csrf', fn () => response('<html><head><meta name="csrf-token" content="secret"></head><body>Token</body></html>'))
        ->middleware(AddPerformanceHints::class.':60');

    Route::get('/public-livewire', fn () => response('<html><body><div wire:snapshot="{}"></div></body></html>'))
        ->middleware(AddPerformanceHints::class.':60');

    Route::get('/public-cookie', fn () => response('<html><body>Cookie</body></html>')->withCookie(new Cookie('sid', 'abc')))
        ->middleware(AddPerformanceHints::class.':60');

    $static = $this->get('/public-static');
    $static->assertOk();
    expect((string) $static->headers->get('Link'))
        ->toContain('</fonts/inter.woff2>; rel=preload; as=font; type="font/woff2"; crossorigin')
        ->toContain('</hero.webp>; rel=preload; as=image; fetchpriority=high')
        ->and((string) $static->headers->get('Cache-Control'))->toContain('public')
        ->and((string) $static->headers->get('Cache-Control'))->toContain('s-maxage=60');

    // Never public-cache pages with CSRF token, wire:snapshot, or Set-Cookie!
    foreach (['/public-csrf', '/public-livewire', '/public-cookie'] as $unsafePath) {
        $resp = $this->get($unsafePath);
        expect((string) $resp->headers->get('Cache-Control'))->not->toContain('s-maxage');
    }
});

it('measures tenant routes with --host and supports --no-html-audit', function (): void {
    Route::get('/tenant-home', function (Request $request) {
        if ($request->getHost() !== 'acme.example.test') {
            return redirect('/login');
        }

        return response('<html><body>Tenant page without SEO tags</body></html>');
    })->name('t.tenant.home');

    config()->set('page-performance.include', ['t.tenant.']);

    // Without --host: redirects to /login (non-2xx / NOT THE PAGE).
    $this->artisan('perf:pages', ['--only' => 't.tenant.home', '--repeat' => 1])
        ->expectsOutputToContain('NOT THE PAGE')
        ->assertSuccessful();

    // With --host: reaches 200 and reports HTML SEO defects.
    $this->artisan('perf:pages', ['--only' => 't.tenant.home', '--host' => 'acme.example.test', '--repeat' => 1])
        ->expectsOutputToContain('acme.example.test')
        ->expectsOutputToContain('missing-title')
        ->assertSuccessful();

    // With --no-html-audit: HTML defects are skipped and page is ok.
    $this->artisan('perf:pages', ['--only' => 't.tenant.home', '--host' => 'acme.example.test', '--no-html-audit' => true, '--repeat' => 1])
        ->doesntExpectOutputToContain('missing-title')
        ->expectsOutputToContain('No defects')
        ->assertSuccessful();
});

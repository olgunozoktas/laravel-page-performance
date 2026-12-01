<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Auth\RequestGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\MeasurableRoute;
use Olgun\PagePerformance\PageMeasurer;

it('keeps measuring signed-in web pages after a token-guard API route changes the default auth guard', function (): void {
    // Register a stateless token guard (RequestGuard — has NO getName() method, just like Sanctum).
    Auth::extend('stateless_token', static fn ($app): RequestGuard => new RequestGuard(
        static fn (Request $request): ?GenericUser => null,
        $app['request'],
    ));

    config()->set('auth.guards.api_token', [
        'driver' => 'stateless_token',
        'provider' => 'users',
    ]);
    config()->set('page-performance.guard', 'web');

    Route::get('/api/token-ping', function (): string {
        // Simulates `auth:sanctum` / token-guard middleware switching the active default guard
        // and caching a resolved token user on the api_token guard instance.
        Auth::shouldUse('api_token');
        Auth::guard('api_token')->setUser(new GenericUser(['id' => 777]));

        return '{"ok":true}';
    })->name('t.guard.api');

    Route::get('/web/dashboard', function (Request $request): string {
        $guardName = Auth::guard('web')->getName();
        $sessionUserId = $request->hasSession() ? $request->session()->get($guardName) : null;

        return sprintf(
            'signed-in:%s:%s:%s:%s',
            (string) ($sessionUserId ?? 'guest'),
            (string) (Auth::guard('web')->id() ?? 'none'),
            Auth::getDefaultDriver(),
            (string) (Auth::guard('api_token')->id() ?? 'clean'),
        );
    })->middleware('web')->name('t.guard.web');

    $user = new GenericUser(['id' => 42, 'email' => 'tester@example.test', 'password' => 'secret']);
    $measurer = new PageMeasurer(warmup: 1, iterations: 2, actingAs: $user, auditHtml: false);

    // Measure the token-guard API route FIRST (poisons Auth::getDefaultDriver() to RequestGuard).
    $apiResult = $measurer->measure(MeasurableRoute::measurable('t.guard.api', 'api/token-ping'));
    // Measure the signed-in web route SECOND — must NOT throw RequestGuard::getName() or keep api_token default/user!
    $webResult = $measurer->measure(MeasurableRoute::measurable('t.guard.web', 'web/dashboard'));

    expect($apiResult->failure)->toBe('')
        ->and($apiResult->representative()?->status)->toBe(200)
        ->and($webResult->failure)->toBe('')
        ->and($webResult->representative()?->status)->toBe(200)
        ->and($webResult->representative()?->html)->toBe('signed-in:42:42:web:clean');
});

it('uses the configured page-performance.guard session guard when set to a custom session guard', function (): void {
    config()->set('auth.guards.admin', [
        'driver' => 'session',
        'provider' => 'users',
    ]);
    config()->set('page-performance.guard', 'admin');

    Route::get('/admin/home', function (Request $request): string {
        $adminKey = Auth::guard('admin')->getName();

        return 'admin-key:'.(string) $request->session()->get($adminKey, 'missing');
    })->middleware('web')->name('t.guard.admin');

    $admin = new GenericUser(['id' => 99, 'email' => 'admin@example.test', 'password' => 'secret']);
    $measurer = new PageMeasurer(warmup: 1, iterations: 1, actingAs: $admin, auditHtml: false);

    $result = $measurer->measure(MeasurableRoute::measurable('t.guard.admin', 'admin/home'));

    expect($result->failure)->toBe('')
        ->and($result->representative()?->status)->toBe(200)
        ->and($result->representative()?->html)->toBe('admin-key:99');
});

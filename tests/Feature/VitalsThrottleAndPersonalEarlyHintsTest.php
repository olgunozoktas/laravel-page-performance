<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Route;
use Olgun\PagePerformance\Http\Middleware\AddPerformanceHints;
use Olgun\PagePerformance\Vitals\WebVitalsController;

afterEach(function (): void {
    AddPerformanceHints::flushState();
    config()->set('page-performance.auto_early_hints', false);
    config()->set('page-performance.vitals.enabled', false);
});

function vitalsTestRoute(): Illuminate\Routing\Route
{
    Route::getRoutes()->refreshNameLookups();
    $route = Route::getRoutes()->getByName(WebVitalsController::ROUTE_NAME);

    expect($route)->not->toBeNull();

    /** @var Illuminate\Routing\Route $route */
    return $route;
}

it('rate-limits the public vitals beacon per client IP and answers 429 over the limit', function (): void {
    config()->set('page-performance.vitals.enabled', true);
    config()->set('page-performance.vitals.endpoint', '/_perf/vitals-throttle-test');
    config()->set('page-performance.vitals.path', sys_get_temp_dir().'/perf-vitals-throttle-'.uniqid().'.jsonl');
    config()->set('page-performance.vitals.throttle', 3);

    WebVitalsController::registerRoute();

    expect(vitalsTestRoute()->gatherMiddleware())->toContain(ThrottleRequests::class.':3,1');

    $body = json_encode(['r' => '/pricing', 'lcp' => 1200], JSON_THROW_ON_ERROR);
    $statuses = [];

    for ($i = 0; $i < 4; $i++) {
        $statuses[] = $this->call('POST', '/_perf/vitals-throttle-test', content: $body)->getStatusCode();
    }

    expect($statuses)->toBe([204, 204, 204, 429]);

    // Another client IP has its own budget.
    $other = $this->call('POST', '/_perf/vitals-throttle-test', server: ['REMOTE_ADDR' => '10.0.0.9'], content: $body);
    expect($other->getStatusCode())->toBe(204);
});

it('registers the vitals beacon without a limit when vitals.throttle is 0', function (): void {
    config()->set('page-performance.vitals.endpoint', '/_perf/vitals-unthrottled-test');
    config()->set('page-performance.vitals.throttle', 0);

    WebVitalsController::registerRoute();

    $throttles = array_filter(
        vitalsTestRoute()->gatherMiddleware(),
        static fn (mixed $m): bool => is_string($m) && str_starts_with($m, ThrottleRequests::class),
    );

    expect($throttles)->toBe([]);
});

it('never shares a logged-in visitor\'s early hints with the next visitor of the route', function (): void {
    config()->set('page-performance.auto_early_hints', true);

    $page = static fn (string $hero): string => '<!doctype html><html><head></head><body>'
        .'<img src="'.$hero.'" fetchpriority="high" alt="Hero">'
        .'</body></html>';

    $personal = Request::create('/dashboard', 'GET');
    $session = new Store('test', new ArraySessionHandler(1));
    $session->put('login_web_59ba36addc2b2f9401580f014c7f58ea4e30989d', 7);
    $personal->setLaravelSession($session);

    $middleware = new AddPerformanceHints;
    $first = $middleware->handle($personal, static fn (): Response => new Response($page('/avatars/user-7.jpg'), 200));

    // The logged-in visitor still gets the hint of their own page.
    expect((string) $first->headers->get('Link'))->toContain('</avatars/user-7.jpg>');

    $anonymous = $middleware->handle(
        Request::create('/dashboard', 'GET'),
        static fn (): Response => new Response($page('/img/public-hero.webp'), 200),
    );

    $link = (string) $anonymous->headers->get('Link');
    expect($link)->not->toContain('user-7')
        ->and($link)->toContain('</img/public-hero.webp>');
});

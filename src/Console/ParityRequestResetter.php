<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieJar;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Factory as ViewFactory;
use Olgun\PagePerformance\SessionGuardHelper;
use Symfony\Component\HttpFoundation\Response;

/**
 * Isolates in-process HTTP renders inside `perf:blade-parity` so state from one
 * pass (standard Blade vs optimized Blade, or URL N vs URL N+1) never leaks into
 * the next render.
 *
 * Captures pre-render container instances, shared view data, terminating callback
 * count, and console request once before the first render, then runs the full HTTP
 * termination lifecycle and flushes per-request framework, Livewire, and newly
 * resolved application singletons after every render.
 */
final class ParityRequestResetter
{
    /**
     * Core Laravel container keys that hold long-lived framework infrastructure
     * (reset through their own flush hooks rather than container eviction).
     *
     * @var array<string, true>
     */
    private const array PROTECTED_KEYS = [
        'app' => true, 'auth' => true, 'auth.driver' => true, 'auth.password' => true,
        'auth.password.broker' => true, 'blade.compiler' => true, 'cache' => true,
        'cache.store' => true, 'config' => true, 'config_loaded_from_cache' => true,
        'cookie' => true, 'db' => true, 'db.connection' => true, 'db.factory' => true,
        'db.schema' => true, 'db.transactions' => true, 'encrypter' => true, 'env' => true,
        'events' => true, 'events.cached' => true, 'files' => true, 'filesystem' => true,
        'filesystem.cloud' => true, 'filesystem.disk' => true, 'hash' => true,
        'hash.driver' => true, 'livewire' => true, 'log' => true, 'mail.manager' => true,
        'mailer' => true, 'migration.repository' => true, 'migrator' => true, 'path' => true,
        'path.base' => true, 'path.bootstrap' => true, 'path.config' => true,
        'path.database' => true, 'path.lang' => true, 'path.public' => true,
        'path.resources' => true, 'path.storage' => true, 'queue' => true,
        'queue.connection' => true, 'queue.failer' => true, 'redirect' => true,
        'redis' => true, 'request' => true, 'router' => true, 'routes.cached' => true,
        'session' => true, 'session.store' => true, 'translation.loader' => true,
        'translator' => true, 'url' => true, 'validation.presence' => true,
        'validator' => true, 'view' => true, 'view.engine.resolver' => true,
        'view.finder' => true,
    ];

    /**
     * Framework and runtime namespace prefixes preserved across renders.
     *
     * @var list<string>
     */
    private const array PROTECTED_PREFIXES = [
        'Illuminate\\', 'Symfony\\', 'Psr\\', 'Monolog\\', 'Carbon\\', 'League\\',
        'GuzzleHttp\\', 'Livewire\\', 'Olgun\\PagePerformance\\', 'Olgun\\BladeOptimizer\\',
        'Laravel\\Octane\\', 'Laravel\\Sanctum\\', 'Laravel\\Telescope\\', 'Laravel\\Horizon\\',
        'Laravel\\Pulse\\', 'Laravel\\Nightwatch\\', 'Laravel\\Scout\\', 'Laravel\\Fortify\\',
        'Laravel\\Socialite\\', 'Laravel\\Cashier\\', 'Laravel\\Pennant\\',
        'Spatie\\LaravelIgnition\\', 'Barryvdh\\Debugbar\\',
        'App\\Http\\Kernel', 'App\\Console\\Kernel', 'App\\Exceptions\\Handler',
    ];

    /**
     * @param  array<string, true>  $baselineInstances
     * @param  array<string, mixed>  $baselineSharedViews
     */
    private function __construct(
        private readonly array $baselineInstances,
        private readonly array $baselineSharedViews,
        private readonly int $baselineTerminatingCount,
        private readonly ?Request $baselineRequest,
    ) {}

    public static function captureBaseline(ApplicationContract $app): self
    {
        $instances = array_fill_keys(array_keys(self::readContainerInstances($app)), true);
        $shared = [];

        if ($app->bound('view')) {
            /** @var ViewFactory $view */
            $view = $app->make('view');
            /** @var array<string, mixed> $viewShared */
            $viewShared = $view->getShared();
            $shared = $viewShared;
        }

        $baselineRequest = null;

        if ($app->resolved('request')) {
            /** @var Request $req */
            $req = $app->make('request');
            $baselineRequest = $req;
        }

        return new self(
            baselineInstances: $instances,
            baselineSharedViews: $shared,
            baselineTerminatingCount: self::readTerminatingCount($app),
            baselineRequest: $baselineRequest,
        );
    }

    /**
     * Flush transient view, auth, and Livewire state immediately before a render pass.
     */
    public function prepareRender(ApplicationContract $app, ?string $defaultGuard): void
    {
        SessionGuardHelper::reset($defaultGuard);
        $this->flushViewState($app);
        $this->flushLivewire($app);
    }

    /**
     * Terminate the HTTP request lifecycle and reset all per-request framework,
     * Livewire, scoped, and newly-resolved application singleton state.
     */
    public function afterRender(
        ApplicationContract $app,
        Kernel $kernel,
        Request $request,
        ?Response $response,
        ?string $defaultGuard,
    ): void {
        if ($response instanceof Response) {
            $kernel->terminate($request, $response);
        }

        $this->trimTerminatingCallbacks($app);
        $aliases = self::readAbstractAliases($app);
        $this->forgetScopedAndFacades($app, $aliases);
        $this->flushViewState($app);
        SessionGuardHelper::reset($defaultGuard);
        $this->flushFrameworkSingletons($app);
        $this->flushLivewire($app);
        $this->forgetRequestSingletons($app, $aliases);
        $this->runConfiguredResets($app, $aliases);
        $this->restoreBaselineRequest($app);
    }

    private function flushViewState(ApplicationContract $app): void
    {
        if (! $app->resolved('view')) {
            return;
        }

        /** @var ViewFactory $view */
        $view = $app->make('view');
        $view->flushState();

        if ($this->baselineSharedViews !== []) {
            $baseline = $this->baselineSharedViews;
            $restore = Closure::bind(static function (ViewFactory $factory) use ($baseline): void {
                $factory->shared = $baseline;
            }, null, ViewFactory::class);
            $restore($view);
        }
    }

    private function flushFrameworkSingletons(ApplicationContract $app): void
    {
        if ($app->resolved('cookie')) {
            /** @var CookieJar $cookie */
            $cookie = $app->make('cookie');
            $cookie->flushQueuedCookies();
        }

        if ($app->resolved('session')) {
            /** @var SessionManager $session */
            $session = $app->make('session');
            $session->forgetDrivers();
        }

        if ($app->resolved('session.store')) {
            $app->forgetInstance('session.store');
            Facade::clearResolvedInstance('session.store');
        }

        if ($app->resolved(Vite::class)) {
            /** @var Vite $vite */
            $vite = $app->make(Vite::class);
            $vite->flush();
        }

        if ($app->resolved(ContextRepository::class)) {
            /** @var ContextRepository $context */
            $context = $app->make(ContextRepository::class);
            $context->flush();
        }
    }

    private function flushLivewire(ApplicationContract $app): void
    {
        if (! $app->bound('livewire')) {
            return;
        }

        $livewire = $app->make('livewire');
        $livewire->flushState();
    }

    /**
     * @param  array<string, list<string>>  $aliases
     */
    private function forgetScopedAndFacades(ApplicationContract $app, array $aliases): void
    {
        $scoped = self::readScopedInstances($app);
        $app->forgetScopedInstances();

        foreach ($scoped as $abstract) {
            if (is_string($abstract)) {
                $this->clearFacadeFor($abstract, $aliases);
            }
        }
    }

    /**
     * Forget any non-infrastructure singleton that was resolved for the first time
     * during the HTTP render so subsequent renders construct a fresh instance.
     *
     * @param  array<string, list<string>>  $aliases
     */
    private function forgetRequestSingletons(ApplicationContract $app, array $aliases): void
    {
        foreach (array_keys(self::readContainerInstances($app)) as $abstract) {
            if (isset($this->baselineInstances[$abstract]) || self::isProtectedSingleton($abstract)) {
                continue;
            }

            $app->forgetInstance($abstract);
            $this->clearFacadeFor($abstract, $aliases);
        }
    }

    /**
     * @param  array<string, list<string>>  $aliases
     */
    private function runConfiguredResets(ApplicationContract $app, array $aliases): void
    {
        /** @var array<int|string, mixed> $resets */
        $resets = config()->array('page-performance.parity_reset', []);

        foreach ($resets as $entry) {
            if (is_string($entry) && $entry !== '') {
                $resolved = $app instanceof Container ? $app->getAlias($entry) : $entry;
                $app->forgetInstance($entry);
                $app->forgetInstance($resolved);
                $this->clearFacadeFor($entry, $aliases);
                $this->clearFacadeFor($resolved, $aliases);
            } elseif (is_callable($entry)) {
                $entry($app);
            }
        }
    }

    private function restoreBaselineRequest(ApplicationContract $app): void
    {
        if ($this->baselineRequest instanceof Request) {
            $app->instance('request', $this->baselineRequest);
            Facade::clearResolvedInstance('request');
        }
    }

    private function trimTerminatingCallbacks(ApplicationContract $app): void
    {
        if (! $app instanceof Application) {
            return;
        }

        $baselineCount = $this->baselineTerminatingCount;
        $trim = Closure::bind(static function (Application $application) use ($baselineCount): void {
            if (count($application->terminatingCallbacks) > $baselineCount) {
                $application->terminatingCallbacks = array_slice($application->terminatingCallbacks, 0, $baselineCount);
            }
        }, null, Application::class);
        $trim($app);
    }

    /**
     * @param  array<string, list<string>>  $aliases
     */
    private function clearFacadeFor(string $abstract, array $aliases): void
    {
        Facade::clearResolvedInstance($abstract);

        foreach ($aliases[$abstract] ?? [] as $alias) {
            Facade::clearResolvedInstance($alias);
        }
    }

    private static function isProtectedSingleton(string $abstract): bool
    {
        if (isset(self::PROTECTED_KEYS[$abstract])) {
            return true;
        }

        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if (str_starts_with($abstract, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private static function readContainerInstances(ApplicationContract $app): array
    {
        if (! $app instanceof Container) {
            return [];
        }

        $reader = Closure::bind(static fn (Container $container): array => $container->instances, null, Container::class);

        /** @var array<string, mixed> $instances */
        $instances = $reader($app);

        return $instances;
    }

    /**
     * @return list<mixed>
     */
    private static function readScopedInstances(ApplicationContract $app): array
    {
        if (! $app instanceof Container) {
            return [];
        }

        $reader = Closure::bind(static fn (Container $container): array => array_values($container->scopedInstances), null, Container::class);

        /** @var list<mixed> $scoped */
        $scoped = $reader($app);

        return $scoped;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function readAbstractAliases(ApplicationContract $app): array
    {
        if (! $app instanceof Container) {
            return [];
        }

        $reader = Closure::bind(static fn (Container $container): array => $container->abstractAliases, null, Container::class);

        /** @var array<string, list<string>> $aliases */
        $aliases = $reader($app);

        return $aliases;
    }

    private static function readTerminatingCount(ApplicationContract $app): int
    {
        if (! $app instanceof Application) {
            return 0;
        }

        $reader = Closure::bind(static fn (Application $application): int => count($application->terminatingCallbacks), null, Application::class);

        /** @var int $count */
        $count = $reader($app);

        return $count;
    }
}

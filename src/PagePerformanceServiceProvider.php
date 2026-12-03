<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\View\View as IlluminateView;
use Olgun\PagePerformance\Blade\BladeBundleCompiler;
use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeConfig;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\ComponentResolver;
use Olgun\PagePerformance\Blade\ExternalBladeBridge;
use Olgun\PagePerformance\Blade\FoldManifest;
use Olgun\PagePerformance\Blade\FragmentCacheStore;
use Olgun\PagePerformance\Blade\SpeculationRules;
use Olgun\PagePerformance\Console\AuditPerformance;
use Olgun\PagePerformance\Console\CheckBladeParity;
use Olgun\PagePerformance\Console\DoctorCommand;
use Olgun\PagePerformance\Console\MeasurePages;
use Olgun\PagePerformance\Console\MeasureRequests;
use Olgun\PagePerformance\Console\PlanBladeOptimization;
use Olgun\PagePerformance\Console\RunBenchmarks;
use Olgun\PagePerformance\Console\TraceClearCommand;
use Olgun\PagePerformance\Console\TraceListCommand;
use Olgun\PagePerformance\Console\TraceShowCommand;
use Olgun\PagePerformance\Console\VitalsCommand;
use Olgun\PagePerformance\Console\WarmBladeCache;
use Olgun\PagePerformance\Trace\TraceMiddleware;
use Olgun\PagePerformance\Trace\TraceRecorder;
use Olgun\PagePerformance\Trace\TraceStore;
use Olgun\PagePerformance\Vitals\WebVitalsController;
use Olgun\PagePerformance\Vitals\WebVitalsScript;
use Olgun\PagePerformance\Vitals\WebVitalsStore;

/**
 * Registers the Blade component optimizer, debug-only fold invalidation &
 * flame-chart tracer, and the console measurement/audit/planning commands.
 *
 * ZERO PROFILING OVERHEAD IN PRODUCTION: no `DB::listen`, no Livewire listener,
 * no HTTP client listener, no debug middleware, and no wildcard `View::composer('*')`
 * are registered during production web requests.
 */
final class PagePerformanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        BladeRuntime::clearInstance();

        $this->mergeConfigFrom(__DIR__.'/../config/page-performance.php', 'page-performance');

        $this->app->singleton(BladeConfig::class);
        $this->app->singleton(FoldManifest::class);
        $this->app->singleton(TraceRecorder::class);
        $this->app->singleton(WebVitalsStore::class, static fn (): WebVitalsStore => WebVitalsStore::fromConfig());

        $this->app->singleton(TraceStore::class, static function (): TraceStore {
            $path = config()->string('page-performance.trace.path', storage_path('perf-traces'));
            $maxFiles = config()->integer('page-performance.trace.max_files', 100);
            $ttlHours = config()->integer('page-performance.trace.ttl_hours', 24);

            return new TraceStore($path, $maxFiles, $ttlHours);
        });

        $this->app->singleton(BladeRuntime::class, function (Application $app): BladeRuntime {
            /** @var ViewFactory $view */
            $view = $app->make('view');
            /** @var LaravelBladeCompiler $blade */
            $blade = $app->make('blade.compiler');

            $compiledRoot = config()->string('view.compiled', storage_path('framework/views'));
            $cacheDir = rtrim($compiledRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'perf-blade';
            $memoLimit = config()->integer('page-performance.blade.memo_limit', 2_048);
            $persistentMemoLimit = config()->integer('page-performance.blade.persistent_memo_limit', 1_024);
            /** @var BladeConfig $bladeConfig */
            $bladeConfig = $app->make(BladeConfig::class);

            $runtime = new BladeRuntime($app, $view, $blade, $cacheDir, $memoLimit, $bladeConfig, $persistentMemoLimit);

            $bundlePath = config()->string('page-performance.blade.bundle_path', BladeBundleCompiler::defaultBundlePath());
            $allowBundleInDebug = config()->boolean('page-performance.blade.load_bundle_in_debug', false);

            if ((! $app->hasDebugModeEnabled() || $allowBundleInDebug) && is_file($bundlePath)) {
                $runtime->loadBundle($bundlePath);
            }

            return $runtime;
        });

        $this->app->singleton(BladeCompiler::class, function (Application $app): BladeCompiler {
            /** @var LaravelBladeCompiler $blade */
            $blade = $app->make('blade.compiler');
            /** @var BladeConfig $config */
            $config = $app->make(BladeConfig::class);
            /** @var BladeRuntime $runtime */
            $runtime = $app->make(BladeRuntime::class);
            /** @var FoldManifest $manifest */
            $manifest = $app->make(FoldManifest::class);

            $compiler = new BladeCompiler($blade, $config, $runtime, $manifest);

            if (! config()->boolean('page-performance.blade.enabled', true)) {
                $compiler->disable();
            }

            if (config()->boolean('page-performance.blade.strict_fold', false)) {
                $compiler->strictFold(true);
            }

            return $compiler;
        });
    }

    public function boot(): void
    {
        $externalRuntime = ExternalBladeBridge::isInstalled();

        $this->configureBladePaths();

        if ($externalRuntime) {
            $this->app->booted(function (): void {
                /** @var BladeConfig $bladeConfig */
                $bladeConfig = $this->app->make(BladeConfig::class);
                ExternalBladeBridge::syncFromConfig($bladeConfig);
            });
        } else {
            $this->registerViewMacros();
            $this->registerBladeDirectives();
            $this->registerBladePrecompiler();
            $this->registerFoldInvalidationWatcher();
            $this->app->make(BladeCompiler::class)->syncEchoOptimizer();
        }

        $this->registerDebugTracer();
        $this->registerVitalsSupport();
        $this->registerOctaneFlush();

        if (! $this->app->runningInConsole()) {
            return;
        }

        $commands = [
            MeasurePages::class,
            MeasureRequests::class,
            AuditPerformance::class,
            CheckBladeParity::class,
            DoctorCommand::class,
            PlanBladeOptimization::class,
            RunBenchmarks::class,
            TraceListCommand::class,
            TraceShowCommand::class,
            TraceClearCommand::class,
            VitalsCommand::class,
        ];

        if (! $externalRuntime) {
            $commands[] = WarmBladeCache::class;
        }

        $this->commands($commands);

        $this->publishes([
            __DIR__.'/../config/page-performance.php' => config_path('page-performance.php'),
        ], 'page-performance-config');
    }

    private function configureBladePaths(): void
    {
        /** @var BladeConfig $bladeConfig */
        $bladeConfig = $this->app->make(BladeConfig::class);

        if (config()->boolean('page-performance.blade.auto_vendor_anonymous', false)) {
            $bladeConfig->includeVendorAnonymous(true);
        }

        if (config()->boolean('page-performance.blade.minify_whitespace', false)) {
            $bladeConfig->minifyWhitespace(true);
        }

        if (config()->boolean('page-performance.blade.auto_safe_fold', false)) {
            $bladeConfig->autoSafeFold(true);
        }

        if (config()->boolean('page-performance.blade.promote_static_memo_to_fold', false)) {
            $bladeConfig->promoteStaticMemoToFold(true);
        }

        if (config()->boolean('page-performance.blade.persistent_memo', false)) {
            $bladeConfig->persistentMemo(true);
        }

        if (! config()->boolean('page-performance.blade.optimize_echoes', true)) {
            $bladeConfig->optimizeEchoes(false);
        }

        if (config()->boolean('page-performance.blade.fragment_cache', true)) {
            FragmentCacheStore::enable();
        } else {
            FragmentCacheStore::disable();
        }

        if (config()->boolean('page-performance.blade.debug', false)) {
            $bladeConfig->debug(true);
        }

        /** @var array<int|string, mixed> $paths */
        $paths = config()->array('page-performance.blade.paths', []);

        foreach ($paths as $key => $entry) {
            if (is_string($entry)) {
                $bladeConfig->in($entry);
            } elseif (is_string($key) && is_array($entry)) {
                $bladeConfig->in(
                    path: $key,
                    compile: (bool) ($entry['compile'] ?? true),
                    memo: (bool) ($entry['memo'] ?? false),
                    fold: (bool) ($entry['fold'] ?? false),
                );
            }
        }
    }

    private function registerViewMacros(): void
    {
        if (! ViewFactory::hasMacro('pushConsumableComponentData')) {
            View::macro('pushConsumableComponentData', function (array $data): void {
                /** @var ViewFactory $this */
                $this->componentStack[] = new HtmlString('');
                $this->componentData[$this->currentComponent()] = $data;
            });
        }

        if (! ViewFactory::hasMacro('popConsumableComponentData')) {
            View::macro('popConsumableComponentData', function (): void {
                /** @var ViewFactory $this */
                array_pop($this->componentStack);
            });
        }
    }

    private function registerBladeDirectives(): void
    {
        Blade::directive('perf', static fn (): string => '');
        FragmentCacheStore::registerDirectives();

        Blade::directive('perfSpeculationRules', static function (string $expression): string {
            $expr = trim($expression);

            if ($expr === '') {
                return sprintf('<?php echo \\%s::render(); ?>', SpeculationRules::class);
            }

            return sprintf('<?php echo \\%s::render(%s); ?>', SpeculationRules::class, $expr);
        });

        // Register @blaze / @unblaze / @endunblaze only when upstream livewire/blaze is absent.
        if (! ComponentResolver::upstreamBlazeInstalled()) {
            Blade::directive('blaze', static fn (): string => '');

            Blade::directive('unblaze', static function (string $expression): string {
                $expr = trim($expression);
                $scopePhp = $expr === ''
                    ? '[]'
                    : '(static fn (array $scope = []): array => $scope)('.$expr.')';

                return '<?php $__perfScopeStack[] = $scope ?? null; $scope = '.$scopePhp.'; ?>';
            });

            Blade::directive('endunblaze', static fn (): string => '<?php $scope = array_pop($__perfScopeStack); ?>');
        }
    }

    private function registerBladePrecompiler(): void
    {
        Blade::prepareStringsForCompilationUsing(function (string $template): string {
            /** @var BladeCompiler $compiler */
            $compiler = $this->app->make(BladeCompiler::class);

            return $compiler->compile($template);
        });
    }

    /**
     * Automatically recompile parent views when a folded child component changes
     * on disk — ONLY active in debug/local mode (zero production overhead).
     */
    private function registerFoldInvalidationWatcher(): void
    {
        $watchConfig = config('page-performance.blade.watch_folded');
        $shouldWatch = is_bool($watchConfig) ? $watchConfig : $this->app->hasDebugModeEnabled();

        if (! $shouldWatch) {
            return;
        }

        View::composer('*', function (IlluminateView $view): void {
            $path = $view->getPath();

            if (! str_ends_with($path, '.blade.php') || ! is_file($path)) {
                return;
            }

            $engine = $view->getEngine();

            if (! $engine instanceof CompilerEngine) {
                return;
            }

            $compiler = $engine->getCompiler();

            if ($compiler->isExpired($path)) {
                return;
            }

            /** @var FoldManifest $manifest */
            $manifest = $this->app->make(FoldManifest::class);
            $compiledPath = $compiler->getCompiledPath($path);

            if ($manifest->isCompiledViewExpired($compiledPath)) {
                /** @var BladeCompiler $bladeOptimizer */
                $bladeOptimizer = $this->app->make(BladeCompiler::class);
                $bladeOptimizer->resetCaches();
                $compiler->compile($path);
            }
        });
    }

    /**
     * Attach local/debug flame-chart tracing middleware and routes after app boot.
     */
    private function registerDebugTracer(): void
    {
        $this->app->booted(function (): void {
            /** @var BladeConfig $config */
            $config = $this->app->make(BladeConfig::class);

            if (! $config->isDebugging()) {
                return;
            }

            if ($this->app->isProduction() && ! config()->boolean('page-performance.trace.allow_in_production', false)) {
                return;
            }

            TraceMiddleware::register();
        });
    }

    /**
     * Register the `@perfVitals` Blade directive and opt-in RUM beacon route.
     */
    private function registerVitalsSupport(): void
    {
        Blade::directive('perfVitals', static function (string $expression): string {
            $expr = trim($expression);

            return $expr === ''
                ? sprintf('<?php echo \\%s::render(); ?>', WebVitalsScript::class)
                : sprintf('<?php echo \\%s::render(%s); ?>', WebVitalsScript::class, $expr);
        });

        $this->app->booted(static function (): void {
            if (! WebVitalsScript::isEnabled()) {
                return;
            }

            $endpoint = config()->string('page-performance.vitals.endpoint', '/_perf/vitals');
            Route::post($endpoint, WebVitalsController::class)->name('page-performance.vitals.ingest');
        });
    }

    private function registerOctaneFlush(): void
    {
        /** @var list<string> $octaneEvents */
        $octaneEvents = [
            implode('\\', ['Laravel', 'Octane', 'Events', 'RequestTerminated']),
            implode('\\', ['Laravel', 'Octane', 'Events', 'OperationTerminated']),
        ];

        foreach ($octaneEvents as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, static function (): void {
                    PagePerformance::flushState();
                });
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\Factory as ViewFactory;
use Olgun\PagePerformance\Trace\TraceRecorder;

/**
 * Runtime support for compiled Blade component functions: OPcache function
 * compilation, `@aware` stack, bounded request/persistent memoization, and
 * zero-overhead observer hooks (`BladeProfiler` + `TraceRecorder`).
 */
final class BladeRuntime
{
    private static ?self $instance = null;

    public bool $observing = false;

    private bool $folding = false;

    private readonly BladeAwareStack $awareStack;

    public readonly BladeMemoStore $memoStore;

    private ?BladeProfiler $profiler = null;

    private ?TraceRecorder $traceRecorder = null;

    /** @var array<string, string> source path => compiled function file path */
    private array $compiledPaths = [];

    private bool $bundleLoaded = false;

    public function __construct(
        private readonly Application $app,
        private readonly ViewFactory $view,
        private readonly LaravelBladeCompiler $blade,
        private readonly string $cacheDirectory,
        int $memoLimit = 2_048,
        private readonly ?BladeConfig $config = null,
        int $persistentMemoLimit = 1_024,
    ) {
        $this->awareStack = new BladeAwareStack;
        $this->memoStore = new BladeMemoStore($memoLimit, $persistentMemoLimit);
    }

    /**
     * Load a precompiled single-file component bundle (`perf:blade:warm`) once
     * so every bundled component function is already defined in OPcache.
     */
    public function loadBundle(string $bundlePath): bool
    {
        if ($this->bundleLoaded || ! is_file($bundlePath)) {
            return $this->bundleLoaded;
        }

        require_once $bundlePath;
        $this->bundleLoaded = true;

        return true;
    }

    public function isBundleLoaded(): bool
    {
        return $this->bundleLoaded;
    }

    public static function instance(): self
    {
        $current = Container::getInstance();

        if (self::$instance instanceof self && self::$instance->app === $current) {
            return self::$instance;
        }

        /** @var self $resolved */
        $resolved = $current->make(self::class);
        self::$instance = $resolved;

        return $resolved;
    }

    public static function clearInstance(): void
    {
        self::$instance = null;
    }

    public function app(): Application
    {
        return $this->app;
    }

    public function env(): ViewFactory
    {
        return $this->view;
    }

    public function errors(): ViewErrorBag
    {
        $shared = $this->view->shared('errors');

        return $shared instanceof ViewErrorBag ? $shared : new ViewErrorBag;
    }

    public function isFolding(): bool
    {
        return $this->folding;
    }

    public function setFolding(bool $folding): void
    {
        $this->folding = $folding;
    }

    public function attachProfiler(?BladeProfiler $profiler): void
    {
        $this->profiler = $profiler;
        $this->observing = $this->profiler !== null || $this->traceRecorder !== null;
    }

    public function profiler(): ?BladeProfiler
    {
        return $this->profiler;
    }

    public function attachTraceRecorder(?TraceRecorder $recorder): void
    {
        $this->traceRecorder = $recorder;
        $this->observing = $this->profiler !== null || $this->traceRecorder !== null;
    }

    public function traceRecorder(): ?TraceRecorder
    {
        return $this->traceRecorder;
    }

    public function beginCall(string $name, string $strategy, ?string $file = null): int
    {
        if (! $this->observing) {
            return 0;
        }

        $this->traceRecorder?->startSpan($name, $strategy, $file);

        return hrtime(true);
    }

    public function endCall(int $startNs, string $name, string $strategy, bool $memoHit = false): void
    {
        if ($startNs === 0) {
            return;
        }

        $ms = (hrtime(true) - $startNs) / 1e6;
        $this->profiler?->record($name, $strategy, $ms, $memoHit);
        $this->traceRecorder?->stopSpan($memoHit ? true : null);
    }

    public function recordMemoHit(string $name, ?string $file = null): void
    {
        $this->profiler?->record($name, 'memoized', 0.0, true);

        if ($this->traceRecorder !== null) {
            $this->traceRecorder->startSpan($name, 'memoized', $file);
            $this->traceRecorder->stopSpan(true);
        }
    }

    /**
     * Invoke a compiled component function wrapped in profiler/tracer timing.
     * Only entered when {@see $observing} is true; production calls invoke `$fn` directly.
     *
     * @param  callable(self, array<string, mixed>, array<string, mixed>, array<string, mixed>|string, ?object, array<string, bool>): void  $fn
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|string  $slots
     * @param  array<string, bool>  $boundKeys
     */
    public function callObserved(
        callable $fn,
        string $name,
        string $strategy,
        string $file,
        array $attributes,
        array|string $slots,
        ?object $thisObj = null,
        array $boundKeys = [],
    ): void {
        $t0 = $this->beginCall($name, $strategy, $file);

        try {
            $fn($this, [], $attributes, $slots, $thisObj, $boundKeys);
        } finally {
            $this->endCall($t0, $name, $strategy);
        }
    }

    /**
     * Compile (or reuse cached) PHP function file for an anonymous component.
     */
    public function compileFunction(string $sourcePath): string
    {
        if (isset($this->compiledPaths[$sourcePath]) && is_file($this->compiledPaths[$sourcePath])) {
            return $this->compiledPaths[$sourcePath];
        }

        $real = realpath($sourcePath);
        $resolvedPath = $real !== false ? $real : $sourcePath;
        $hash = hash('xxh128', $resolvedPath);
        $target = rtrim($this->cacheDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$hash.'.php';

        $needsCompile = ! is_file($target)
            || (is_file($resolvedPath) && (int) filemtime($resolvedPath) > (int) filemtime($target));

        if ($needsCompile) {
            if (! is_dir($this->cacheDirectory)) {
                @mkdir($this->cacheDirectory, 0777, true);
            }

            $source = (string) file_get_contents($resolvedPath);
            $wrapper = new BladeWrapper($this->blade);
            $php = $wrapper->wrap(
                source: $source,
                path: $resolvedPath,
                minifyWhitespace: $this->config?->shouldMinifyWhitespace() ?? false,
            );

            // Atomic write so concurrent PHP-FPM/Octane workers never read a partial file.
            $tmp = $target.'.'.getmypid().'.tmp';
            file_put_contents($tmp, $php);
            @rename($tmp, $target);
        }

        return $this->compiledPaths[$sourcePath] = $target;
    }

    /**
     * Escape a bound attribute value while folding, converting PROP placeholders
     * into ATTR placeholders so they restore escaped inside PHP contexts (Blaze PR #244).
     */
    public static function sanitizeFoldedAttribute(mixed $value): mixed
    {
        $sanitized = LaravelBladeCompiler::sanitizeComponentAttribute($value);

        if ($value instanceof Htmlable || ! is_string($sanitized)) {
            return $sanitized;
        }

        return str_replace(FoldPlaceholderEngine::PROP_PREFIX, FoldPlaceholderEngine::ATTR_PREFIX, $sanitized);
    }

    /**
     * Merge an attribute bag passed via `:attributes="$attributes"` with the
     * component's own attributes (properly merging `class` and `style`).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function mergeAttributes(array $attributes): array
    {
        return BladeAttributeBag::mergeForwarded($attributes, $this->folding);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $slots
     */
    public function pushData(array $data, array $slots = []): void
    {
        $this->awareStack->push($data, $slots);
    }

    /**
     * @param  array<string, mixed>  $slots
     */
    public function pushSlots(array $slots): void
    {
        $this->awareStack->pushSlots($slots);
    }

    public function popData(): void
    {
        $this->awareStack->pop();
    }

    public function aware(string $key, mixed $default = null): mixed
    {
        return $this->awareStack->resolve($this->view, $key, $default);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function memoKey(string $component, array $params, string $slotFingerprint = '', bool $persistent = false): ?string
    {
        $locale = $persistent ? $this->app->getLocale() : null;

        return $this->memoStore->key($component, $params, $slotFingerprint, $locale);
    }

    public function memoHas(string $key, bool $persistent = false): bool
    {
        return $this->memoStore->has($key, $persistent);
    }

    public function memoGet(string $key, bool $persistent = false): string
    {
        return $this->memoStore->get($key, $persistent);
    }

    /**
     * Single-lookup memo hit check that records profiler/trace hits only when an observer is attached.
     */
    public function memoFetch(string $key, string $name, ?string $file = null, bool $persistent = false): ?string
    {
        $hit = $this->memoStore->getOrNull($key, $persistent);

        if ($hit !== null && $this->observing) {
            $this->recordMemoHit($name, $file);
        }

        return $hit;
    }

    /**
     * Combined single-call memo key computation + cache lookup for dynamic memo calls.
     *
     * @param  array<string, mixed>  $params
     */
    public function memoFetchFor(
        string $component,
        array $params,
        string $slotFingerprint,
        ?string $file,
        ?string &$resolvedKey,
        bool $persistent = false,
    ): ?string {
        $locale = $persistent ? $this->app->getLocale() : null;
        $hit = $this->memoStore->fetchFor($component, $params, $slotFingerprint, $locale, $resolvedKey, $persistent);

        if ($hit !== null && $this->observing) {
            $this->recordMemoHit($component, $file);
        }

        return $hit;
    }

    public function memoPut(string $key, string $html, bool $persistent = false): void
    {
        $this->memoStore->put($key, $html, $persistent);
    }

    public function memoCount(): int
    {
        return $this->memoStore->count();
    }

    public function persistentMemoCount(): int
    {
        return $this->memoStore->persistentCount();
    }

    public function clearPersistentMemo(): void
    {
        $this->memoStore->flushPersistent();
    }

    public function recordRender(string $name, string $strategy, float $ms, bool $memoHit = false): void
    {
        $this->profiler?->record($name, $strategy, $ms, $memoHit);
    }

    public function flushState(): void
    {
        $this->folding = false;
        $this->awareStack->flush();
        $this->memoStore->flush();

        if ($this->app->hasDebugModeEnabled()) {
            $this->compiledPaths = [];
            $this->memoStore->flushPersistent();
        }

        $this->profiler?->reset();
        $this->traceRecorder?->reset();
    }

    public function clearCompiledPaths(): void
    {
        $this->compiledPaths = [];
    }
}

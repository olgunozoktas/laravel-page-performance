<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\Factory as ViewFactory;

/**
 * Runtime support for compiled Blade component functions.
 *
 * Key improvements over upstream Blaze:
 * - Zero `View::composer('*')` overhead: resolved once via {@see instance()}.
 * - Separate compiled-function cache directory (`perf-blade/`), leaving
 *   Laravel's own compiled view files untouched so `view()` and `@include()`
 *   continue working without manual exclusions.
 * - Bounded request memoization (`memoLimit`, default 2,048 entries) with
 *   support for both self-closing components and static-slot components.
 * - `@aware` consumable stack with fallback to Blade's `$__env` stack across
 *   optimized/unoptimized component boundaries.
 */
final class BladeRuntime
{
    private static ?self $instance = null;

    /** @var list<array<string, mixed>> */
    private array $dataStack = [];

    /** @var array<string, string> */
    private array $memo = [];

    private ?BladeProfiler $profiler = null;

    /** @var array<string, string> source path => compiled function file path */
    private array $compiledPaths = [];

    public function __construct(
        private readonly Application $app,
        private readonly ViewFactory $view,
        private readonly LaravelBladeCompiler $blade,
        private readonly string $cacheDirectory,
        private readonly int $memoLimit = 2_048,
        private readonly ?BladeConfig $config = null,
    ) {}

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

    public function attachProfiler(?BladeProfiler $profiler): void
    {
        $this->profiler = $profiler;
    }

    public function profiler(): ?BladeProfiler
    {
        return $this->profiler;
    }

    /**
     * Compile (or reuse cached) PHP function file for an anonymous component.
     *
     * Stored in `<compiled>/perf-blade/<hash>.php`, separate from Laravel's
     * standard view cache so direct `view()` / `@include()` calls never break.
     */
    public function compileFunction(string $sourcePath): string
    {
        if (isset($this->compiledPaths[$sourcePath])) {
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
     * @param  array<string, mixed>  $data
     */
    public function pushData(array $data): void
    {
        $this->dataStack[] = $data;
    }

    public function popData(): void
    {
        array_pop($this->dataStack);
    }

    /**
     * Resolve an `@aware` value from the nearest compiled ancestor, falling
     * back to Laravel's standard Blade consumable component stack.
     */
    public function aware(string $key, mixed $default = null): mixed
    {
        for ($i = count($this->dataStack) - 1; $i >= 0; $i--) {
            if (array_key_exists($key, $this->dataStack[$i])) {
                return $this->dataStack[$i][$key];
            }
        }

        return $this->view->getConsumableComponentData($key, $default);
    }

    /**
     * Build a deterministic per-request memo key, or null when any input value
     * cannot be safely serialized (e.g. Closures or non-scalar objects).
     *
     * Fast-path avoids `serialize()` and `xxh128` for empty or small flat scalar
     * parameter maps (the 90%+ common case for icons, badges, and buttons).
     *
     * @param  array<string, mixed>  $params
     */
    public function memoKey(string $component, array $params, string $slotFingerprint = ''): ?string
    {
        if ($params === []) {
            return $component."\0".$slotFingerprint;
        }

        if (count($params) <= 8) {
            $fast = $component."\0".$slotFingerprint;
            $allFlatScalars = true;

            foreach ($params as $key => $value) {
                if (is_string($value)) {
                    $fast .= "\x1f".$key.'=s'.strlen($value).':'.$value;
                } elseif (is_int($value)) {
                    $fast .= "\x1f".$key.'=i'.$value;
                } elseif (is_bool($value)) {
                    $fast .= "\x1f".$key.'=b'.($value ? '1' : '0');
                } elseif ($value === null) {
                    $fast .= "\x1f".$key.'=n';
                } elseif (is_float($value)) {
                    $fast .= "\x1f".$key.'=f'.$value;
                } else {
                    $allFlatScalars = false;

                    break;
                }
            }

            if ($allFlatScalars) {
                return strlen($fast) <= 160 ? $fast : hash('xxh128', $fast);
            }
        }

        foreach ($params as $value) {
            if (! $this->isMemoizableValue($value)) {
                return null;
            }
        }

        return hash('xxh128', $component.'|'.$slotFingerprint.'|'.serialize($params));
    }

    public function memoHas(string $key): bool
    {
        return array_key_exists($key, $this->memo);
    }

    public function memoGet(string $key): string
    {
        return $this->memo[$key] ?? '';
    }

    public function memoPut(string $key, string $html): void
    {
        if ($this->memoLimit <= 0) {
            return;
        }

        if (count($this->memo) >= $this->memoLimit && ! array_key_exists($key, $this->memo)) {
            return;
        }

        $this->memo[$key] = $html;
    }

    public function memoCount(): int
    {
        return count($this->memo);
    }

    public function recordRender(string $name, string $strategy, float $ms, bool $memoHit = false): void
    {
        $this->profiler?->record($name, $strategy, $ms, $memoHit);
    }

    /**
     * Reset all per-request state (called between Octane requests and tests).
     *
     * Keeps compiled file path mappings across non-debug Octane requests to
     * avoid repeated realpath()/filemtime() syscalls per component render.
     */
    public function flushState(): void
    {
        $this->dataStack = [];
        $this->memo = [];

        if ($this->app->hasDebugModeEnabled()) {
            $this->compiledPaths = [];
        }

        $this->profiler?->reset();
    }

    public function clearCompiledPaths(): void
    {
        $this->compiledPaths = [];
    }

    private function isMemoizableValue(mixed $value): bool
    {
        if (is_scalar($value) || $value === null) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (! $this->isMemoizableValue($item)) {
                    return false;
                }
            }

            return true;
        }

        return $value instanceof \BackedEnum || $value instanceof \UnitEnum;
    }
}

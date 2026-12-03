<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Olgun\PagePerformance\Trace\TraceRecorder;

/**
 * Zero-coupling compatibility bridge between `olgunozoktas/laravel-page-performance`
 * (dev/CI profiler & static auditor) and `olgunozoktas/laravel-blade-optimizer`
 * (lean production Blade/HTML runtime).
 *
 * When `olgunozoktas/laravel-blade-optimizer` is installed, this bridge delegates
 * runtime toggles, mirrors legacy `PagePerformance::optimize()` rules, skips
 * duplicate Blade precompilation, and forwards span events into `TraceRecorder`
 * and `BladeProfiler` via `BladeOptimizer::tapSpans()`.
 */
final class ExternalBladeBridge
{
    private static string $optimizerClass = 'Olgun\\BladeOptimizer\\BladeOptimizer';

    public static function isInstalled(): bool
    {
        return class_exists(self::$optimizerClass);
    }

    /**
     * Override the detected class name in unit tests (pass null to restore).
     */
    public static function useClass(?string $class): void
    {
        self::$optimizerClass = $class ?? 'Olgun\\BladeOptimizer\\BladeOptimizer';
    }

    public static function enable(): void
    {
        if (self::isInstalled()) {
            self::$optimizerClass::enable();
        }
    }

    public static function disable(): void
    {
        if (self::isInstalled()) {
            self::$optimizerClass::disable();
        }
    }

    public static function isEnabled(): bool
    {
        if (! self::isInstalled()) {
            return false;
        }

        return (bool) self::$optimizerClass::isEnabled();
    }

    public static function strictFold(bool $strict = true): void
    {
        if (self::isInstalled()) {
            self::$optimizerClass::strictFold($strict);
        }
    }

    public static function autoSafeFold(bool $enabled = true): void
    {
        if (self::isInstalled()) {
            self::$optimizerClass::autoSafeFold($enabled);
        }
    }

    public static function promoteStaticMemoToFold(bool $enabled = true): void
    {
        if (self::isInstalled()) {
            self::$optimizerClass::promoteStaticMemoToFold($enabled);
        }
    }

    public static function persistentMemo(bool $enabled = true): void
    {
        if (self::isInstalled()) {
            self::$optimizerClass::persistentMemo($enabled);
        }
    }

    public static function optimizeEchoes(bool $enabled = true): void
    {
        if (self::isInstalled() && method_exists(self::$optimizerClass, 'optimizeEchoes')) {
            self::$optimizerClass::optimizeEchoes($enabled);
        }
    }

    public static function flushState(): void
    {
        if (self::isInstalled()) {
            self::$optimizerClass::flushState();
        }
    }

    /**
     * Mirror any rules/flags configured through `PagePerformance::optimize()`
     * or `config/page-performance.php` into `BladeOptimizer::optimize()`.
     */
    public static function syncFromConfig(BladeConfig $config): void
    {
        if (! self::isInstalled()) {
            return;
        }

        /** @var object $target */
        $target = self::$optimizerClass::optimize();

        if ($config->includesVendorAnonymous() && method_exists($target, 'includeVendorAnonymous')) {
            $target->includeVendorAnonymous(true);
        }

        if ($config->shouldMinifyWhitespace() && method_exists($target, 'minifyWhitespace')) {
            $target->minifyWhitespace(true);
        }

        if ($config->shouldAutoSafeFold() && method_exists($target, 'autoSafeFold')) {
            $target->autoSafeFold(true);
        }

        if ($config->shouldPromoteStaticMemoToFold() && method_exists($target, 'promoteStaticMemoToFold')) {
            $target->promoteStaticMemoToFold(true);
        }

        if ($config->shouldUsePersistentMemo() && method_exists($target, 'persistentMemo')) {
            $target->persistentMemo(true);
        }

        if (! $config->shouldOptimizeEchoes() && method_exists(self::$optimizerClass, 'optimizeEchoes')) {
            self::$optimizerClass::optimizeEchoes(false);
        }

        if (method_exists($target, 'in')) {
            foreach ($config->rules() as $path => $rule) {
                $target->in($path, $rule['compile'], $rule['memo'], $rule['fold']);
            }
        }
    }

    /**
     * Forward span lifecycle events from `laravel-blade-optimizer` into `TraceRecorder`.
     */
    public static function attachTracer(TraceRecorder $recorder): void
    {
        if (! self::isInstalled() || ! method_exists(self::$optimizerClass, 'tapSpans')) {
            return;
        }

        self::$optimizerClass::tapSpans(
            static fn (string $name, string $strategy, ?string $file = null) => $recorder->startSpan($name, $strategy, $file),
            static fn (?bool $memoHit = null) => $recorder->stopSpan($memoHit),
            static fn () => $recorder->reset(),
        );
    }

    /**
     * Forward span lifecycle events from `laravel-blade-optimizer` into `BladeProfiler`
     * during `perf:pages` and `perf:requests` sweeps.
     */
    public static function attachProfiler(BladeProfiler $profiler): void
    {
        if (! self::isInstalled() || ! method_exists(self::$optimizerClass, 'tapSpans')) {
            return;
        }

        /** @var list<array{name: string, strategy: string, startNs: int}> $stack */
        $stack = [];

        self::$optimizerClass::tapSpans(
            static function (string $name, string $strategy) use (&$stack): void {
                $stack[] = ['name' => $name, 'strategy' => $strategy, 'startNs' => hrtime(true)];
            },
            static function (?bool $memoHit = null) use (&$stack, $profiler): void {
                $frame = array_pop($stack);

                if ($frame === null) {
                    return;
                }

                $ms = $memoHit === true ? 0.0 : (hrtime(true) - $frame['startNs']) / 1e6;
                $profiler->record($frame['name'], $frame['strategy'], $ms, $memoHit === true);
            },
            static function () use (&$stack, $profiler): void {
                $stack = [];
                $profiler->reset();
            },
        );
    }

    public static function detachTracer(): void
    {
        if (! self::isInstalled() || ! method_exists(self::$optimizerClass, 'setTracer')) {
            return;
        }

        self::$optimizerClass::setTracer(null);
    }
}

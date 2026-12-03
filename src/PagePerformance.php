<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeConfig;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\ExternalBladeBridge;
use Olgun\PagePerformance\Blade\FoldManifest;
use Olgun\PagePerformance\Blade\FragmentCacheStore;
use Olgun\PagePerformance\Trace\TraceRecorder;

/**
 * Public entry point for configuring the built-in Blade component optimizer
 * and local/debug flame-chart profiler.
 *
 * Example in AppServiceProvider::boot():
 *
 *     PagePerformance::optimize()
 *         ->autoSafeFold(true)
 *         ->minifyWhitespace(true)
 *         ->in(resource_path('views/components'))
 *         ->in(resource_path('views/components/icons'), memo: true)
 *         ->in(resource_path('views/components/ui'), fold: true)
 *         ->in(resource_path('views/components/legacy'), compile: false);
 */
final class PagePerformance
{
    public static function optimize(): BladeConfig
    {
        /** @var BladeConfig $config */
        $config = app(BladeConfig::class);

        return $config;
    }

    public static function enable(): void
    {
        ExternalBladeBridge::enable();

        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);
        $compiler->enable();
    }

    public static function disable(): void
    {
        ExternalBladeBridge::disable();

        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);
        $compiler->disable();
    }

    public static function isEnabled(): bool
    {
        if (ExternalBladeBridge::isInstalled()) {
            return ExternalBladeBridge::isEnabled();
        }

        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);

        return $compiler->isEnabled();
    }

    public static function strictFold(bool $strict = true): void
    {
        ExternalBladeBridge::strictFold($strict);

        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);
        $compiler->strictFold($strict);
    }

    public static function autoSafeFold(bool $enabled = true): void
    {
        ExternalBladeBridge::autoSafeFold($enabled);
        self::optimize()->autoSafeFold($enabled);
    }

    public static function promoteStaticMemoToFold(bool $enabled = true): void
    {
        ExternalBladeBridge::promoteStaticMemoToFold($enabled);
        self::optimize()->promoteStaticMemoToFold($enabled);
    }

    public static function persistentMemo(bool $enabled = true): void
    {
        ExternalBladeBridge::persistentMemo($enabled);
        self::optimize()->persistentMemo($enabled);
    }

    public static function optimizeEchoes(bool $enabled = true): void
    {
        ExternalBladeBridge::optimizeEchoes($enabled);
        self::optimize()->optimizeEchoes($enabled);

        if (! ExternalBladeBridge::isInstalled()) {
            /** @var BladeCompiler $compiler */
            $compiler = app(BladeCompiler::class);
            $compiler->syncEchoOptimizer();
        }
    }

    /**
     * Enable local/debug unified Blade + SQL + Memory flame-chart tracing.
     */
    public static function debug(bool $enabled = true): void
    {
        self::optimize()->debug($enabled);
    }

    public static function isDebugging(): bool
    {
        return self::optimize()->isDebugging();
    }

    public static function flushState(): void
    {
        ExternalBladeBridge::flushState();

        if (app()->resolved(BladeRuntime::class)) {
            /** @var BladeRuntime $runtime */
            $runtime = app(BladeRuntime::class);
            $runtime->flushState();
        }

        if (app()->resolved(BladeCompiler::class)) {
            /** @var BladeCompiler $compiler */
            $compiler = app(BladeCompiler::class);
            $compiler->resetCaches();
        }

        if (app()->resolved(FoldManifest::class)) {
            /** @var FoldManifest $manifest */
            $manifest = app(FoldManifest::class);
            $manifest->flushCheckedPaths();
            $manifest->resetRecorded();
        }

        if (app()->resolved(TraceRecorder::class)) {
            /** @var TraceRecorder $recorder */
            $recorder = app(TraceRecorder::class);
            $recorder->reset();
        }

        FragmentCacheStore::flushState();
    }
}

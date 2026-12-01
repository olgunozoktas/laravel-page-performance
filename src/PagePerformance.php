<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeConfig;
use Olgun\PagePerformance\Blade\BladeRuntime;

/**
 * Public entry point for configuring the built-in Blade component optimizer.
 *
 * Example in AppServiceProvider::boot():
 *
 *     PagePerformance::optimize()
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
        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);
        $compiler->enable();
    }

    public static function disable(): void
    {
        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);
        $compiler->disable();
    }

    public static function isEnabled(): bool
    {
        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);

        return $compiler->isEnabled();
    }

    public static function strictFold(bool $strict = true): void
    {
        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);
        $compiler->strictFold($strict);
    }

    public static function flushState(): void
    {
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
    }
}

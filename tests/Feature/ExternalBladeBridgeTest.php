<?php

declare(strict_types=1);

use Olgun\PagePerformance\Blade\BladeConfig;
use Olgun\PagePerformance\Blade\BladeProfiler;
use Olgun\PagePerformance\Blade\ExternalBladeBridge;
use Olgun\PagePerformance\PagePerformance;
use Olgun\PagePerformance\Trace\TraceRecorder;

final class FakeExternalBladeConfig
{
    public bool $vendor = false;

    public bool $minify = false;

    public bool $autoSafe = false;

    public bool $promoteStatic = false;

    public bool $persistent = false;

    /** @var list<array{path: string, compile: bool, memo: bool, fold: bool}> */
    public array $paths = [];

    public function includeVendorAnonymous(bool $enabled = true): self
    {
        $this->vendor = $enabled;

        return $this;
    }

    public function minifyWhitespace(bool $enabled = true): self
    {
        $this->minify = $enabled;

        return $this;
    }

    public function autoSafeFold(bool $enabled = true): self
    {
        $this->autoSafe = $enabled;

        return $this;
    }

    public function promoteStaticMemoToFold(bool $enabled = true): self
    {
        $this->promoteStatic = $enabled;

        return $this;
    }

    public function persistentMemo(bool $enabled = true): self
    {
        $this->persistent = $enabled;

        return $this;
    }

    public function in(string $path, bool $compile = true, bool $memo = false, bool $fold = false): self
    {
        $this->paths[] = ['path' => $path, 'compile' => $compile, 'memo' => $memo, 'fold' => $fold];

        return $this;
    }
}

final class FakeExternalBladeOptimizer
{
    public static bool $enabled = true;

    public static bool $strictFold = false;

    public static bool $autoSafeFold = false;

    public static bool $promoteStatic = false;

    public static bool $persistentMemo = false;

    public static int $flushes = 0;

    public static ?FakeExternalBladeConfig $config = null;

    /** @var (Closure(string, string, ?string): void)|null */
    public static ?Closure $onStart = null;

    /** @var (Closure(?bool): void)|null */
    public static ?Closure $onStop = null;

    /** @var (Closure(): void)|null */
    public static ?Closure $onReset = null;

    public static function resetFake(): void
    {
        self::$enabled = true;
        self::$strictFold = false;
        self::$autoSafeFold = false;
        self::$promoteStatic = false;
        self::$persistentMemo = false;
        self::$flushes = 0;
        self::$config = new FakeExternalBladeConfig;
        self::$onStart = null;
        self::$onStop = null;
        self::$onReset = null;
    }

    public static function optimize(): FakeExternalBladeConfig
    {
        return self::$config ??= new FakeExternalBladeConfig;
    }

    public static function enable(): void
    {
        self::$enabled = true;
    }

    public static function disable(): void
    {
        self::$enabled = false;
    }

    public static function isEnabled(): bool
    {
        return self::$enabled;
    }

    public static function strictFold(bool $strict = true): void
    {
        self::$strictFold = $strict;
    }

    public static function autoSafeFold(bool $enabled = true): void
    {
        self::$autoSafeFold = $enabled;
    }

    public static function promoteStaticMemoToFold(bool $enabled = true): void
    {
        self::$promoteStatic = $enabled;
    }

    public static function persistentMemo(bool $enabled = true): void
    {
        self::$persistentMemo = $enabled;
    }

    public static function flushState(): void
    {
        self::$flushes++;
    }

    /**
     * @param  Closure(string, string, ?string): void  $onStart
     * @param  Closure(?bool): void  $onStop
     * @param  (Closure(): void)|null  $onReset
     */
    public static function tapSpans(Closure $onStart, Closure $onStop, ?Closure $onReset = null): void
    {
        self::$onStart = $onStart;
        self::$onStop = $onStop;
        self::$onReset = $onReset;
    }

    public static function setTracer(?object $tracer): void
    {
        if ($tracer === null) {
            self::$onStart = null;
            self::$onStop = null;
            self::$onReset = null;
        }
    }
}

afterEach(function (): void {
    ExternalBladeBridge::useClass(null);
});

it('delegates flags, mirrors BladeConfig rules, and forwards spans to TraceRecorder and BladeProfiler via ExternalBladeBridge', function (): void {
    FakeExternalBladeOptimizer::resetFake();
    ExternalBladeBridge::useClass(FakeExternalBladeOptimizer::class);

    expect(ExternalBladeBridge::isInstalled())->toBeTrue();

    PagePerformance::disable();
    expect(FakeExternalBladeOptimizer::$enabled)->toBeFalse()
        ->and(PagePerformance::isEnabled())->toBeFalse();

    PagePerformance::enable();
    PagePerformance::strictFold(true);
    PagePerformance::autoSafeFold(true);
    PagePerformance::promoteStaticMemoToFold(true);
    PagePerformance::persistentMemo(true);
    PagePerformance::flushState();

    expect(FakeExternalBladeOptimizer::$enabled)->toBeTrue()
        ->and(FakeExternalBladeOptimizer::$strictFold)->toBeTrue()
        ->and(FakeExternalBladeOptimizer::$autoSafeFold)->toBeTrue()
        ->and(FakeExternalBladeOptimizer::$promoteStatic)->toBeTrue()
        ->and(FakeExternalBladeOptimizer::$persistentMemo)->toBeTrue()
        ->and(FakeExternalBladeOptimizer::$flushes)->toBe(1);

    $config = new BladeConfig;
    $config->includeVendorAnonymous(true)
        ->minifyWhitespace(true)
        ->autoSafeFold(true)
        ->promoteStaticMemoToFold(true)
        ->persistentMemo(true)
        ->in(storage_path('framework'), compile: true, memo: true, fold: false);

    ExternalBladeBridge::syncFromConfig($config);
    $ext = FakeExternalBladeOptimizer::optimize();

    expect($ext->vendor)->toBeTrue()
        ->and($ext->minify)->toBeTrue()
        ->and($ext->autoSafe)->toBeTrue()
        ->and($ext->promoteStatic)->toBeTrue()
        ->and($ext->persistent)->toBeTrue()
        ->and($ext->paths)->toHaveCount(1)
        ->and($ext->paths[0]['memo'])->toBeTrue();

    // TraceRecorder span forwarding
    $recorder = new TraceRecorder;
    $recorder->startRequest('/demo', 'GET');
    ExternalBladeBridge::attachTracer($recorder);
    expect(FakeExternalBladeOptimizer::$onStart)->not->toBeNull();
    (FakeExternalBladeOptimizer::$onStart)('ui.badge', 'compiled', 'badge.blade.php');
    (FakeExternalBladeOptimizer::$onStop)(false);
    $recorder->stopRequest();
    expect($recorder->hasEntries())->toBeTrue();

    // BladeProfiler span forwarding
    $profiler = new BladeProfiler;
    ExternalBladeBridge::attachProfiler($profiler);
    (FakeExternalBladeOptimizer::$onStart)('ui.icon', 'memoized', 'icon.blade.php');
    (FakeExternalBladeOptimizer::$onStop)(true);
    expect($profiler->totalRenders())->toBe(1)
        ->and($profiler->memoHitCount())->toBe(1);

    ExternalBladeBridge::detachTracer();
    expect(FakeExternalBladeOptimizer::$onStart)->toBeNull();
});

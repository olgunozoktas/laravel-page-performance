<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\Facades\Event;
use ReflectionProperty;
use WeakMap;

/**
 * Non-destructive per-request Eloquent hydration and N+1 lazy-loading observer.
 *
 * Pattern: **Observer** over Laravel's `eloquent.retrieved:*` event and
 * `Model::handleLazyLoadingViolationUsing()`.
 *
 * Unlike strict `Model::preventLazyLoading()`, this profiler records the exact
 * `Model::$relation` and caller site without throwing, letting the page render
 * normally while restoring the host application's prior lazy-loading settings
 * unconditionally on {@see unsubscribe()}.
 */
final class EloquentProfiler
{
    /** The profiler that receives hydration events now; null between sweeps. */
    private static ?self $current = null;

    /** @var WeakMap<object, true>|null event dispatchers that already hold the listener */
    private static ?WeakMap $registeredOn = null;

    private bool $subscribed = false;

    private bool $active = false;

    private bool $previousPreventLazy = false;

    private mixed $previousLazyCallback = null;

    private ?string $basePathPrefix = null;

    private int $totalHydrated = 0;

    /** @var array<string, int> */
    private array $byModel = [];

    /**
     * Keyed by `ModelClass::$relation`.
     *
     * @var array<string, array{model: string, relation: string, count: int, location: string|null}>
     */
    private array $lazyLoads = [];

    public function subscribe(): void
    {
        if ($this->subscribed) {
            return;
        }

        $this->subscribed = true;
        $this->previousPreventLazy = Model::preventsLazyLoading();
        $this->previousLazyCallback = self::readLazyCallback();

        Model::preventLazyLoading(true);
        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
            if (! $this->active || ! $model->exists || $model->wasRecentlyCreated) {
                return;
            }

            $this->recordLazyLoad($model::class, $relation, $this->callSite());
        });

        self::$current = $this;
        self::registerHydrationListenerOnce();
    }

    /**
     * Register the `eloquent.retrieved:*` listener once per event dispatcher. It forwards to the profiler that is
     * subscribed now, so a sweep of N targets keeps one wildcard listener, not N closures on every hydrated model.
     */
    private static function registerHydrationListenerOnce(): void
    {
        $dispatcher = Event::getFacadeRoot();

        if (! is_object($dispatcher)) {
            return;
        }

        self::$registeredOn ??= new WeakMap;

        if (isset(self::$registeredOn[$dispatcher])) {
            return;
        }

        self::$registeredOn[$dispatcher] = true;

        Event::listen('eloquent.retrieved:*', static function (string $eventName, array $payload): void {
            $profiler = self::$current;

            if ($profiler === null || ! $profiler->active) {
                return;
            }

            $model = $payload[0] ?? null;
            $class = $model instanceof Model
                ? $model::class
                : trim(substr($eventName, strlen('eloquent.retrieved:')));

            if ($class === '') {
                return;
            }

            $profiler->totalHydrated++;
            $profiler->byModel[$class] = ($profiler->byModel[$class] ?? 0) + 1;
        });
    }

    public function startCapture(): void
    {
        $this->reset();
        $this->active = true;
    }

    public function stopCapture(): void
    {
        $this->active = false;
    }

    public function reset(): void
    {
        $this->totalHydrated = 0;
        $this->byModel = [];
        $this->lazyLoads = [];
    }

    public function unsubscribe(): void
    {
        $this->active = false;

        if (! $this->subscribed) {
            return;
        }

        $this->subscribed = false;

        if (self::$current === $this) {
            self::$current = null;
        }

        Model::preventLazyLoading($this->previousPreventLazy);

        /** @var (callable(Model, string, LazyLoadingViolationException): mixed)|null $prev */
        $prev = is_callable($this->previousLazyCallback) ? $this->previousLazyCallback : null;
        Model::handleLazyLoadingViolationUsing($prev);
    }

    public function recordHydration(string $modelClass, int $count = 1): void
    {
        $this->totalHydrated += $count;
        $this->byModel[$modelClass] = ($this->byModel[$modelClass] ?? 0) + $count;
    }

    public function recordLazyLoad(string $modelClass, string $relation, ?string $location = null): void
    {
        $key = $modelClass.'::$'.$relation;

        if (! isset($this->lazyLoads[$key])) {
            $this->lazyLoads[$key] = [
                'model' => $modelClass,
                'relation' => $relation,
                'count' => 0,
                'location' => $location,
            ];
        }

        $this->lazyLoads[$key]['count']++;
    }

    public function totalHydrated(): int
    {
        return $this->totalHydrated;
    }

    /**
     * @return array<string, int>
     */
    public function byModel(): array
    {
        $sorted = $this->byModel;
        arsort($sorted);

        return $sorted;
    }

    /**
     * @return list<array{model: string, relation: string, count: int, location: string|null}>
     */
    public function lazyLoads(): array
    {
        $list = array_values($this->lazyLoads);
        usort($list, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['model'], $b['model']));

        return $list;
    }

    public function isEmpty(): bool
    {
        return $this->totalHydrated === 0 && $this->lazyLoads === [];
    }

    /**
     * @return array{
     *   total_hydrated: int,
     *   by_model: array<string, int>,
     *   lazy_loads: list<array{model: string, relation: string, count: int, location: string|null}>,
     * }
     */
    public function toArray(): array
    {
        return [
            'total_hydrated' => $this->totalHydrated,
            'by_model' => $this->byModel(),
            'lazy_loads' => $this->lazyLoads(),
        ];
    }

    public static function configuredHydrationThreshold(): int
    {
        if (function_exists('app') && app()->bound('config')) {
            $val = config('page-performance.hydration_threshold', 500);

            if (is_numeric($val)) {
                return max(1, (int) $val);
            }
        }

        return 500;
    }

    private static function readLazyCallback(): mixed
    {
        if (! property_exists(Model::class, 'lazyLoadingViolationCallback')) {
            return null;
        }

        $prop = new ReflectionProperty(Model::class, 'lazyLoadingViolationCallback');

        return $prop->getValue();
    }

    private function callSite(): ?string
    {
        $this->basePathPrefix ??= (function_exists('base_path') ? base_path() : '').DIRECTORY_SEPARATOR;
        $packageDir = dirname(__DIR__, 2).DIRECTORY_SEPARATOR;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30) as $frame) {
            $file = $frame['file'] ?? '';

            if (
                $file === ''
                || str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)
                || str_starts_with($file, $packageDir)
            ) {
                continue;
            }

            $relative = $this->basePathPrefix !== DIRECTORY_SEPARATOR && str_starts_with($file, $this->basePathPrefix)
                ? substr($file, strlen($this->basePathPrefix))
                : $file;

            return sprintf('%s:%d', $relative, (int) ($frame['line'] ?? 0));
        }

        return null;
    }
}

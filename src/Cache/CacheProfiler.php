<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Cache;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Event;
use WeakMap;

/**
 * Per-request Laravel cache telemetry observer.
 *
 * Pattern: **Observer** over `CacheHit`, `CacheMissed`, and `KeyWritten`.
 *
 * Tracks hit ratio, duplicate reads of the same key within one request
 * (Redis/store N+1 candidates for Laravel's `Cache::memo()`), and repeated
 * misses on the same key (stampede risk). Never retains cached values (zero PII).
 */
final class CacheProfiler
{
    /** The profiler that receives events now; null between sweeps. */
    private static ?self $current = null;

    /** @var WeakMap<object, true>|null event dispatchers that already hold the listeners */
    private static ?WeakMap $registeredOn = null;

    private bool $subscribed = false;

    private bool $active = false;

    private int $hits = 0;

    private int $misses = 0;

    private int $writes = 0;

    /** @var array<string, int> key => read count (hits + misses) */
    private array $readsByKey = [];

    /** @var array<string, int> key => miss count */
    private array $missesByKey = [];

    public function subscribe(): void
    {
        if ($this->subscribed) {
            return;
        }

        $this->subscribed = true;
        self::$current = $this;
        self::registerListenersOnce();
    }

    /**
     * Detach this profiler. The listeners stay on the dispatcher but call nothing until the next subscribe().
     */
    public function unsubscribe(): void
    {
        $this->active = false;
        $this->subscribed = false;

        if (self::$current === $this) {
            self::$current = null;
        }
    }

    /**
     * Register the three cache listeners once per event dispatcher. They forward to the profiler that is
     * subscribed now, so a sweep of N targets keeps 3 listeners, not 3 x N closures that each hold a profiler.
     */
    private static function registerListenersOnce(): void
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

        Event::listen(CacheHit::class, static function (CacheHit $event): void {
            $profiler = self::$current;

            if ($profiler !== null && $profiler->active) {
                $profiler->recordHit($event->key);
            }
        });

        Event::listen(CacheMissed::class, static function (CacheMissed $event): void {
            $profiler = self::$current;

            if ($profiler !== null && $profiler->active) {
                $profiler->recordMiss($event->key);
            }
        });

        Event::listen(KeyWritten::class, static function (KeyWritten $event): void {
            $profiler = self::$current;

            if ($profiler !== null && $profiler->active) {
                $profiler->recordWrite($event->key);
            }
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
        $this->hits = 0;
        $this->misses = 0;
        $this->writes = 0;
        $this->readsByKey = [];
        $this->missesByKey = [];
    }

    public function recordHit(string $key): void
    {
        $this->hits++;
        $this->readsByKey[$key] = ($this->readsByKey[$key] ?? 0) + 1;
    }

    public function recordMiss(string $key): void
    {
        $this->misses++;
        $this->readsByKey[$key] = ($this->readsByKey[$key] ?? 0) + 1;
        $this->missesByKey[$key] = ($this->missesByKey[$key] ?? 0) + 1;
    }

    public function recordWrite(string $key): void
    {
        $this->writes++;
    }

    public function isEmpty(): bool
    {
        return $this->hits === 0 && $this->misses === 0 && $this->writes === 0;
    }

    public function hitRatio(): float
    {
        $reads = $this->hits + $this->misses;

        return $reads === 0 ? 100.0 : round(($this->hits / $reads) * 100, 1);
    }

    /**
     * Keys read more than once in the same request (candidates for `Cache::memo()`).
     *
     * @return array<string, int>
     */
    public function duplicateKeys(): array
    {
        $dups = array_filter($this->readsByKey, static fn (int $count): bool => $count > 1);
        arsort($dups);

        return $dups;
    }

    /**
     * Keys that missed more than once in the same request without being populated.
     *
     * @return array<string, int>
     */
    public function repeatedMissKeys(): array
    {
        $dups = array_filter($this->missesByKey, static fn (int $count): bool => $count > 1);
        arsort($dups);

        return $dups;
    }

    /**
     * @return array{
     *   hits: int,
     *   misses: int,
     *   writes: int,
     *   hit_ratio: float,
     *   duplicate_reads: int,
     *   duplicate_keys: array<string, int>,
     *   repeated_miss_keys: array<string, int>,
     * }
     */
    public function toArray(): array
    {
        $dupKeys = $this->duplicateKeys();
        $dupReads = 0;

        foreach ($dupKeys as $count) {
            $dupReads += $count - 1;
        }

        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            'writes' => $this->writes,
            'hit_ratio' => $this->hitRatio(),
            'duplicate_reads' => $dupReads,
            'duplicate_keys' => array_slice($dupKeys, 0, 10, true),
            'repeated_miss_keys' => array_slice($this->repeatedMissKeys(), 0, 10, true),
        ];
    }

    public static function configuredDuplicateThreshold(): int
    {
        if (function_exists('app') && app()->bound('config')) {
            $val = config('page-performance.cache_duplicate_threshold', 3);

            if (is_numeric($val)) {
                return max(1, (int) $val);
            }
        }

        return 3;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;

/**
 * Safe Blade HTML fragment cache (`@perfCache($key, $ttl = 60, $store = null)` ... `@endPerfCache`).
 *
 * Pattern: **Proxy / Decorator** over Laravel's Cache repository with a bounded
 * per-request L1 memo map (256 entries max) and mandatory output safety checks.
 *
 * Safety invariants:
 * - Locale-scoped keys (`perf:frag:<locale>:<key>`) prevent cross-language leaks.
 * - Refuses to cache any rendered HTML containing CSRF tokens (`name="_token"`,
 *   `csrf-token`), Livewire state snapshots (`wire:snapshot`, `wire:id`), or
 *   per-request CSP nonces (`nonce="`) — outputs the HTML untouched instead.
 * - Supports arbitrarily nested `@perfCache` blocks and aborts cleanly on throw.
 * - Octane-safe: {@see flushState()} clears L1 memo, active stack, and stats.
 */
final class FragmentCacheStore
{
    private const int L1_MAX_ENTRIES = 256;

    private static bool $enabled = true;

    /** @var array<string, string> */
    private static array $localeCache = [];

    /** @var array<string, string> */
    private static array $l1 = [];

    /**
     * Active render capture frames for nested `@perfCache` blocks.
     *
     * @var list<array{scopedKey: string, l1Key: string, ttl: int, store: ?string, shouldStore: bool}>
     */
    private static array $stack = [];

    private static int $l1Hits = 0;

    private static int $storeHits = 0;

    private static int $misses = 0;

    private static int $stored = 0;

    private static int $skippedUnsafe = 0;

    /**
     * Register `@perfCache` and `@endPerfCache` Blade directives.
     */
    public static function registerDirectives(): void
    {
        $class = '\\'.self::class;

        Blade::directive('perfCache', static function (string $expression) use ($class): string {
            $expr = trim($expression);

            return $expr === ''
                ? "<?php if (! {$class}::start('')): try { ?>"
                : "<?php if (! {$class}::start({$expr})): try { ?>";
        });

        Blade::directive('endPerfCache', static function () use ($class): string {
            return "<?php {$class}::end(); } catch (\\Throwable \$__perfFragErr) { {$class}::abort(); throw \$__perfFragErr; } endif; ?>";
        });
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

    /**
     * Attempt to serve a cached fragment directly to output.
     *
     * Returns `true` on cache HIT (HTML has already been echoed — caller skips body).
     * Returns `false` on MISS or bypass (output buffering started — caller renders body
     * and closes with {@see end()} or {@see abort()}).
     */
    public static function start(string $key, int $ttl = 60, ?string $store = null): bool
    {
        $normalizedKey = trim($key);

        if (! self::$enabled || $normalizedKey === '' || $ttl <= 0) {
            self::$stack[] = [
                'scopedKey' => '',
                'l1Key' => '',
                'ttl' => 0,
                'store' => null,
                'shouldStore' => false,
            ];
            ob_start();

            return false;
        }

        $scopedKey = self::scopedKey($normalizedKey);
        $l1Key = ($store ?? '_default').'|'.$scopedKey;

        if (isset(self::$l1[$l1Key])) {
            self::$l1Hits++;
            echo self::$l1[$l1Key];

            return true;
        }

        $cached = Cache::store($store)->get($scopedKey);

        if (is_string($cached)) {
            self::$storeHits++;
            self::rememberL1($l1Key, $cached);
            echo $cached;

            return true;
        }

        self::$misses++;
        self::$stack[] = [
            'scopedKey' => $scopedKey,
            'l1Key' => $l1Key,
            'ttl' => $ttl,
            'store' => $store,
            'shouldStore' => true,
        ];
        ob_start();

        return false;
    }

    /**
     * Finish capturing a fragment miss, echo the rendered HTML, and persist it
     * in L1 + Laravel Cache iff it passes {@see isSafeToCache()}.
     */
    public static function end(): void
    {
        $frame = array_pop(self::$stack);

        if ($frame === null) {
            return;
        }

        $html = (string) ob_get_clean();
        echo $html;

        if (! $frame['shouldStore']) {
            return;
        }

        if (! self::isSafeToCache($html)) {
            self::$skippedUnsafe++;

            return;
        }

        Cache::store($frame['store'])->put($frame['scopedKey'], $html, $frame['ttl']);
        self::rememberL1($frame['l1Key'], $html);
        self::$stored++;
    }

    /**
     * Discard the active output buffer frame when the fragment body throws.
     */
    public static function abort(): void
    {
        $frame = array_pop(self::$stack);

        if ($frame !== null && ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    /**
     * Invalidate a cached fragment key for the current (or given) locale.
     */
    public static function forget(string $key, ?string $locale = null, ?string $store = null): bool
    {
        $normalizedKey = trim($key);

        if ($normalizedKey === '') {
            return false;
        }

        $scopedKey = self::scopedKey($normalizedKey, $locale);
        unset(self::$l1[($store ?? '_default').'|'.$scopedKey]);

        return Cache::store($store)->forget($scopedKey);
    }

    /**
     * Return true iff `$html` contains no user-specific CSRF tokens, Livewire
     * state snapshots, or per-request CSP nonces.
     */
    public static function isSafeToCache(string $html): bool
    {
        if ($html === '') {
            return true;
        }

        $lower = strtolower($html);

        if (str_contains($lower, 'name="_token"')
            || str_contains($lower, "name='_token'")
            || str_contains($lower, 'name="csrf-token"')
            || str_contains($lower, "name='csrf-token'")
            || str_contains($lower, 'wire:snapshot')
            || str_contains($lower, 'wire:id')
            || str_contains($lower, 'nonce="')
            || str_contains($lower, "nonce='")) {
            return false;
        }

        return true;
    }

    /**
     * Build the locale-isolated cache key used by L1 and Laravel Cache.
     */
    public static function scopedKey(string $key, ?string $locale = null): string
    {
        $resolvedLocale = $locale ?? (function_exists('app') ? app()->getLocale() : 'en');
        $safeLocale = self::$localeCache[$resolvedLocale]
            ??= (preg_replace('/[^a-zA-Z0-9_-]/', '', $resolvedLocale) ?: 'en');

        if (strlen($key) > 160 || strcspn($key, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f ") !== strlen($key)) {
            return 'perf:frag:'.$safeLocale.':h:'.hash('xxh128', $key);
        }

        return 'perf:frag:'.$safeLocale.':'.$key;
    }

    /**
     * @return array{l1_hits: int, store_hits: int, misses: int, stored: int, skipped_unsafe: int}
     */
    public static function stats(): array
    {
        return [
            'l1_hits' => self::$l1Hits,
            'store_hits' => self::$storeHits,
            'misses' => self::$misses,
            'stored' => self::$stored,
            'skipped_unsafe' => self::$skippedUnsafe,
        ];
    }

    /**
     * Clear per-request L1 memo, stack frames, and stats (safe for Octane & tests).
     */
    public static function flushState(): void
    {
        self::$l1 = [];
        self::$localeCache = [];
        self::$stack = [];
        self::$l1Hits = 0;
        self::$storeHits = 0;
        self::$misses = 0;
        self::$stored = 0;
        self::$skippedUnsafe = 0;
    }

    private static function rememberL1(string $scopedKey, string $html): void
    {
        if (count(self::$l1) >= self::L1_MAX_ENTRIES && ! isset(self::$l1[$scopedKey])) {
            array_shift(self::$l1);
        }

        self::$l1[$scopedKey] = $html;
    }
}

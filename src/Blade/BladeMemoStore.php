<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use BackedEnum;
use UnitEnum;

/**
 * Bounded per-request + optional cross-request worker memoization store for
 * compiled Blade components.
 *
 * Uses a zero-`serialize()` fast-path key for empty or small flat scalar
 * parameter maps and bounds both per-request (`$limit`) and cross-request pure
 * worker entries (`$persistentLimit`).
 */
final class BladeMemoStore
{
    /** @var array<string, string> */
    public array $entries = [];

    /** @var array<string, string> */
    public array $persistentEntries = [];

    public function __construct(
        private readonly int $limit = 2_048,
        private readonly int $persistentLimit = 1_024,
    ) {}

    /**
     * Build a deterministic memo key, or null when any parameter value cannot
     * be safely serialized (e.g. Closures or arbitrary objects).
     *
     * @param  array<string, mixed>  $params
     */
    public function key(string $component, array $params, string $slotFingerprint = '', ?string $localePrefix = null): ?string
    {
        $prefix = $localePrefix !== null && $localePrefix !== ''
            ? $localePrefix."\0".$component."\0".$slotFingerprint
            : $component."\0".$slotFingerprint;

        if ($params === []) {
            return $prefix;
        }

        if (count($params) <= 8) {
            $fast = $prefix;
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

        return hash('xxh128', $prefix.'|'.serialize($params));
    }

    public function has(string $key, bool $persistent = false): bool
    {
        if ($persistent && isset($this->persistentEntries[$key])) {
            return true;
        }

        return isset($this->entries[$key]);
    }

    public function get(string $key, bool $persistent = false): string
    {
        if ($persistent && isset($this->persistentEntries[$key])) {
            return $this->persistentEntries[$key];
        }

        return $this->entries[$key] ?? '';
    }

    /**
     * Single-lookup memo fetch returning the cached HTML on hit or null on miss.
     */
    public function getOrNull(string $key, bool $persistent = false): ?string
    {
        if ($persistent) {
            return $this->persistentEntries[$key] ?? $this->entries[$key] ?? null;
        }

        return $this->entries[$key] ?? null;
    }

    /**
     * Combined key computation + cache lookup for dynamic memo call sites.
     *
     * @param  array<string, mixed>  $params
     */
    public function fetchFor(
        string $component,
        array $params,
        string $slotFingerprint,
        ?string $localePrefix,
        ?string &$resolvedKey,
        bool $persistent = false,
    ): ?string {
        $resolvedKey = $this->key($component, $params, $slotFingerprint, $localePrefix);

        if ($resolvedKey === null) {
            return null;
        }

        return $persistent
            ? ($this->persistentEntries[$resolvedKey] ?? $this->entries[$resolvedKey] ?? null)
            : ($this->entries[$resolvedKey] ?? null);
    }

    public function put(string $key, string $html, bool $persistent = false): void
    {
        if ($persistent) {
            if ($this->persistentLimit <= 0) {
                return;
            }

            if (count($this->persistentEntries) >= $this->persistentLimit && ! isset($this->persistentEntries[$key])) {
                return;
            }

            $this->persistentEntries[$key] = $html;

            return;
        }

        if ($this->limit <= 0) {
            return;
        }

        if (count($this->entries) >= $this->limit && ! isset($this->entries[$key])) {
            return;
        }

        $this->entries[$key] = $html;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function persistentCount(): int
    {
        return count($this->persistentEntries);
    }

    public function flush(): void
    {
        $this->entries = [];
    }

    public function flushPersistent(): void
    {
        $this->persistentEntries = [];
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

        return $value instanceof BackedEnum || $value instanceof UnitEnum;
    }
}

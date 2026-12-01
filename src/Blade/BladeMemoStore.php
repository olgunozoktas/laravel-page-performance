<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use BackedEnum;
use UnitEnum;

/**
 * Bounded per-request memoization store for compiled Blade components.
 *
 * Uses a zero-`serialize()` fast-path key for empty or small flat scalar
 * parameter maps (the common case for icons, badges, and buttons) and bounds
 * memory growth via `$limit` (default 2,048 entries).
 */
final class BladeMemoStore
{
    /** @var array<string, string> */
    private array $entries = [];

    public function __construct(
        private readonly int $limit = 2_048,
    ) {}

    /**
     * Build a deterministic memo key, or null when any parameter value cannot
     * be safely serialized (e.g. Closures or arbitrary objects).
     *
     * @param  array<string, mixed>  $params
     */
    public function key(string $component, array $params, string $slotFingerprint = ''): ?string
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

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->entries);
    }

    public function get(string $key): string
    {
        return $this->entries[$key] ?? '';
    }

    public function put(string $key, string $html): void
    {
        if ($this->limit <= 0) {
            return;
        }

        if (count($this->entries) >= $this->limit && ! array_key_exists($key, $this->entries)) {
            return;
        }

        $this->entries[$key] = $html;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function flush(): void
    {
        $this->entries = [];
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

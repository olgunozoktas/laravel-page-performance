<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Collects per-request Blade component counts, timings, and strategy hits.
 *
 * ZERO PRODUCTION COST: the runtime keeps `$profiler = null` unless explicitly
 * attached by `perf:pages` or a test.
 */
final class BladeProfiler
{
    /** @var array<string, array{strategy: string, count: int, ms: float, memoHits: int}> */
    private array $components = [];

    private int $foldedCount = 0;

    public function reset(): void
    {
        $this->components = [];
        $this->foldedCount = 0;
    }

    public function record(string $name, string $strategy, float $ms, bool $memoHit = false): void
    {
        if (! isset($this->components[$name])) {
            $this->components[$name] = [
                'strategy' => $strategy,
                'count' => 0,
                'ms' => 0.0,
                'memoHits' => 0,
            ];
        }

        $this->components[$name]['count']++;
        $this->components[$name]['ms'] += $ms;

        if ($memoHit) {
            $this->components[$name]['memoHits']++;
        }
    }

    public function recordFolded(): void
    {
        $this->foldedCount++;
    }

    public function totalRenders(): int
    {
        return array_sum(array_column($this->components, 'count'));
    }

    public function totalMs(): float
    {
        return array_sum(array_column($this->components, 'ms'));
    }

    public function foldedCount(): int
    {
        return $this->foldedCount;
    }

    public function memoHitCount(): int
    {
        return array_sum(array_column($this->components, 'memoHits'));
    }

    /**
     * @return array<string, int>
     */
    public function byStrategy(): array
    {
        $counts = [
            'compiled' => 0,
            'memoized' => 0,
            'folded' => $this->foldedCount,
            'blade' => 0,
        ];

        foreach ($this->components as $entry) {
            $strategy = $entry['strategy'];
            $counts[$strategy] = ($counts[$strategy] ?? 0) + $entry['count'];
        }

        return $counts;
    }

    /**
     * Components rendered via standard unoptimized Blade at least `$threshold` times.
     *
     * @return list<array{name: string, count: int, ms: float}>
     */
    public function hotUnoptimized(int $threshold = 10): array
    {
        $hot = [];

        foreach ($this->components as $name => $entry) {
            if ($entry['strategy'] === 'blade' && $entry['count'] >= $threshold) {
                $hot[] = ['name' => $name, 'count' => $entry['count'], 'ms' => round($entry['ms'], 2)];
            }
        }

        usort($hot, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $hot;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'renders' => $this->totalRenders(),
            'total_ms' => round($this->totalMs(), 2),
            'memo_hits' => $this->memoHitCount(),
            'strategies' => $this->byStrategy(),
            'hot_unoptimized' => $this->hotUnoptimized(),
        ];
    }
}

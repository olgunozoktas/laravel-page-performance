<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Trace;

/**
 * Records hierarchical Blade component spans correlated with SQL queries,
 * duplicate queries, peak memory, and wire payload size for a single request.
 *
 * ZERO PRODUCTION COST: never instantiated or attached unless debug tracing is
 * explicitly enabled (`PagePerformance::debug()` or `PAGE_PERFORMANCE_DEBUG=true`).
 */
final class TraceRecorder
{
    private bool $active = false;

    private ?int $requestStartNs = null;

    private ?int $traceOriginNs = null;

    private string $url = '/';

    private string $method = 'GET';

    /** @var list<array{name: string, strategy: string, depth: int, start: float, children: int, file: ?string}> */
    private array $stack = [];

    /** @var list<array{name: string, strategy: string, depth: int, start: float, end: float, duration: float, self_time: float, children: int, file: ?string}> */
    private array $entries = [];

    private int $sqlCount = 0;

    private float $sqlMs = 0.0;

    /** @var array<string, int> normalized SQL => count */
    private array $sqlFingerprints = [];

    public function startRequest(string $url, string $method = 'GET'): void
    {
        $this->reset();
        $this->active = true;
        $this->url = $url;
        $this->method = strtoupper($method);
        $this->requestStartNs = hrtime(true);
    }

    public function stopRequest(): void
    {
        $this->active = false;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function startSpan(string $name, string $strategy = 'compiled', ?string $file = null): void
    {
        $now = hrtime(true);

        if ($this->traceOriginNs === null) {
            $this->traceOriginNs = $now;
        }

        $this->stack[] = [
            'name' => $name,
            'strategy' => $strategy,
            'depth' => count($this->stack),
            'start' => ($now - $this->traceOriginNs) / 1e6,
            'children' => 0,
            'file' => $file,
        ];
    }

    public function stopSpan(?bool $memoHit = null): void
    {
        if ($this->stack === []) {
            return;
        }

        $now = hrtime(true);
        $entry = array_pop($this->stack);

        if ($memoHit === true) {
            $entry['strategy'] = 'memoized';
        }

        $end = $this->traceOriginNs !== null ? ($now - $this->traceOriginNs) / 1e6 : $entry['start'];
        $duration = max(0.0, $end - $entry['start']);

        if ($this->stack !== []) {
            $this->stack[count($this->stack) - 1]['children']++;
        }

        $this->entries[] = [
            'name' => $entry['name'],
            'strategy' => $entry['strategy'],
            'depth' => $entry['depth'],
            'start' => round($entry['start'], 4),
            'end' => round($end, 4),
            'duration' => round($duration, 4),
            'self_time' => round($duration, 4),
            'children' => $entry['children'],
            'file' => $entry['file'],
        ];
    }

    public function recordQuery(string $sql, float $timeMs): void
    {
        $this->sqlCount++;
        $this->sqlMs += max(0.0, $timeMs);

        $normalized = self::normalizeSql($sql);
        $this->sqlFingerprints[$normalized] = ($this->sqlFingerprints[$normalized] ?? 0) + 1;
    }

    public function hasEntries(): bool
    {
        return $this->entries !== [] || $this->sqlCount > 0;
    }

    /**
     * Finalize request metrics, compute per-span self-times, aggregate component
     * hotspots, and derive automatic optimization recommendations.
     *
     * @return array<string, mixed>
     */
    public function finalize(int $responseBytes = 0, int $gzipBytes = 0, bool $optimizerEnabled = true): array
    {
        $requestMs = $this->requestStartNs !== null
            ? round((hrtime(true) - $this->requestStartNs) / 1e6, 2)
            : 0.0;

        $entries = $this->entries;
        usort($entries, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $entries = $this->computeSelfTimes($entries);

        $components = $this->aggregateComponents($entries);
        $strategies = $this->countStrategies($entries);
        $renderMs = round(array_sum(array_column($components, 'self_time')), 2);
        $duplicateQueries = $this->countDuplicateQueries();
        $peakMemoryMb = round(memory_get_peak_usage(true) / 1_048_576, 2);

        $recommendations = $this->buildRecommendations(
            components: $components,
            duplicateQueries: $duplicateQueries,
            sqlCount: $this->sqlCount,
            responseBytes: $responseBytes,
        );

        return [
            'url' => $this->url,
            'method' => $this->method,
            'mode' => $optimizerEnabled ? 'optimized' : 'blade',
            'timestamp' => gmdate('c'),
            'request_ms' => $requestMs,
            'render_ms' => $renderMs,
            'sql_count' => $this->sqlCount,
            'sql_duplicates' => $duplicateQueries,
            'sql_ms' => round($this->sqlMs, 2),
            'peak_memory_mb' => $peakMemoryMb,
            'response_bytes' => $responseBytes,
            'gzip_bytes' => $gzipBytes,
            'total_components' => count($entries),
            'strategies' => $strategies,
            'components' => $components,
            'entries' => $entries,
            'recommendations' => $recommendations,
        ];
    }

    public function reset(): void
    {
        $this->active = false;
        $this->requestStartNs = null;
        $this->traceOriginNs = null;
        $this->url = '/';
        $this->method = 'GET';
        $this->stack = [];
        $this->entries = [];
        $this->sqlCount = 0;
        $this->sqlMs = 0.0;
        $this->sqlFingerprints = [];
    }

    /**
     * @param  list<array{name: string, strategy: string, depth: int, start: float, end: float, duration: float, self_time: float, children: int, file: ?string}>  $entries
     * @return list<array{name: string, strategy: string, depth: int, start: float, end: float, duration: float, self_time: float, children: int, file: ?string}>
     */
    private function computeSelfTimes(array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        /** @var array<int, list<int>> $directChildren */
        $directChildren = array_fill(0, count($entries), []);
        /** @var list<int> $activeStack */
        $activeStack = [];

        foreach ($entries as $idx => $entry) {
            while ($activeStack !== [] && $entries[$activeStack[count($activeStack) - 1]]['end'] <= $entry['start']) {
                array_pop($activeStack);
            }

            if ($activeStack !== []) {
                $parentIdx = $activeStack[count($activeStack) - 1];

                if ($entry['depth'] === $entries[$parentIdx]['depth'] + 1) {
                    $directChildren[$parentIdx][] = $idx;
                }
            }

            $activeStack[] = $idx;
        }

        foreach ($entries as $idx => $entry) {
            $childSum = 0.0;

            foreach ($directChildren[$idx] as $childIdx) {
                $childSum += $entries[$childIdx]['duration'];
            }

            $entries[$idx]['self_time'] = round(max(0.0, $entry['duration'] - $childSum), 4);
        }

        return $entries;
    }

    /**
     * @param  list<array{name: string, strategy: string, depth: int, start: float, end: float, duration: float, self_time: float, children: int, file: ?string}>  $entries
     * @return list<array{name: string, count: int, total_ms: float, self_time: float, strategies: array<string, int>, file: ?string}>
     */
    private function aggregateComponents(array $entries): array
    {
        /** @var array<string, array{name: string, count: int, total_ms: float, self_time: float, strategies: array<string, int>, file: ?string}> $byName */
        $byName = [];

        foreach ($entries as $entry) {
            $name = $entry['name'];

            if (! isset($byName[$name])) {
                $byName[$name] = [
                    'name' => $name,
                    'count' => 0,
                    'total_ms' => 0.0,
                    'self_time' => 0.0,
                    'strategies' => [],
                    'file' => $entry['file'],
                ];
            }

            $byName[$name]['count']++;
            $byName[$name]['total_ms'] += $entry['duration'];
            $byName[$name]['self_time'] += $entry['self_time'];
            $strategy = $entry['strategy'];
            $byName[$name]['strategies'][$strategy] = ($byName[$name]['strategies'][$strategy] ?? 0) + 1;
        }

        foreach ($byName as $key => $comp) {
            $byName[$key]['total_ms'] = round($comp['total_ms'], 2);
            $byName[$key]['self_time'] = round($comp['self_time'], 2);
        }

        $list = array_values($byName);
        usort($list, static fn (array $a, array $b): int => $b['self_time'] <=> $a['self_time']);

        return $list;
    }

    /**
     * @param  list<array{name: string, strategy: string, depth: int, start: float, end: float, duration: float, self_time: float, children: int, file: ?string}>  $entries
     * @return array<string, int>
     */
    private function countStrategies(array $entries): array
    {
        $counts = [
            'compiled' => 0,
            'memoized' => 0,
            'folded' => 0,
            'blade' => 0,
        ];

        foreach ($entries as $entry) {
            $strategy = $entry['strategy'];
            $counts[$strategy] = ($counts[$strategy] ?? 0) + 1;
        }

        return $counts;
    }

    private function countDuplicateQueries(): int
    {
        $duplicates = 0;

        foreach ($this->sqlFingerprints as $count) {
            if ($count > 1) {
                $duplicates += $count - 1;
            }
        }

        return $duplicates;
    }

    /**
     * @param  list<array{name: string, count: int, total_ms: float, self_time: float, strategies: array<string, int>, file: ?string}>  $components
     * @return list<string>
     */
    private function buildRecommendations(
        array $components,
        int $duplicateQueries,
        int $sqlCount,
        int $responseBytes,
    ): array {
        $hints = [];

        foreach ($components as $comp) {
            $isUnmemoized = ($comp['strategies']['memoized'] ?? 0) === 0 && ($comp['strategies']['folded'] ?? 0) === 0;

            if ($isUnmemoized && $comp['count'] >= 10) {
                $hints[] = sprintf(
                    'Component <%s> rendered %dx (%s ms self): consider memo: true or fold: true.',
                    $comp['name'],
                    $comp['count'],
                    number_format($comp['self_time'], 2),
                );
            }

            if (count($hints) >= 5) {
                break;
            }
        }

        if ($duplicateQueries > 0) {
            $hints[] = sprintf(
                '%d duplicate SQL %s detected (total %d queries): eager-load or cache repeated lookups.',
                $duplicateQueries,
                $duplicateQueries === 1 ? 'query' : 'queries',
                $sqlCount,
            );
        }

        if ($responseBytes >= 150_000) {
            $hints[] = sprintf(
                'HTML response is %s KB raw: enable PagePerformance::optimize()->minifyWhitespace(true) and run php artisan perf:audit.',
                number_format($responseBytes / 1024, 1),
            );
        }

        return $hints;
    }

    private static function normalizeSql(string $sql): string
    {
        $collapsed = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);

        return preg_replace("/'[^']*'|\\b\\d+\\b/", '?', $collapsed) ?? $collapsed;
    }
}

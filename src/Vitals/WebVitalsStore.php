<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Vitals;

/**
 * Bounded JSONL storage and Google p75 Core Web Vitals aggregator (LCP, INP,
 * CLS, FCP, TTFB) with zero-PII sanitization and official Google rating thresholds.
 */
final readonly class WebVitalsStore
{
    /**
     * Official Google Core Web Vitals thresholds: [good_ceiling, poor_floor].
     *
     * @var array<string, array{0: float, 1: float}>
     */
    public const array THRESHOLDS = [
        'lcp' => [2500.0, 4000.0],
        'inp' => [200.0, 500.0],
        'cls' => [0.1, 0.25],
        'fcp' => [1800.0, 3000.0],
        'ttfb' => [800.0, 1800.0],
    ];

    public function __construct(
        private string $filePath,
        private int $maxEntries = 5_000,
    ) {}

    public static function fromConfig(): self
    {
        $path = config()->string('page-performance.vitals.path', storage_path('perf-vitals/vitals.jsonl'));
        $max = config()->integer('page-performance.vitals.max_entries', 5_000);

        return new self($path, max(100, $max));
    }

    /**
     * @param  array{
     *   r: string,
     *   lcp: float|null,
     *   lcpEl?: string,
     *   cls: float|null,
     *   inp: float|null,
     *   inpEl?: string,
     *   fcp: float|null,
     *   ttfb: float|null,
     *   ts?: int,
     * }  $sample
     */
    public function record(array $sample): void
    {
        $dir = dirname($this->filePath);

        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $record = [
            'r' => self::sanitizeRoute($sample['r']),
            'lcp' => $sample['lcp'],
            'lcpEl' => self::sanitizeSelector($sample['lcpEl'] ?? ''),
            'cls' => $sample['cls'],
            'inp' => $sample['inp'],
            'inpEl' => self::sanitizeSelector($sample['inpEl'] ?? ''),
            'fcp' => $sample['fcp'],
            'ttfb' => $sample['ttfb'],
            'ts' => $sample['ts'] ?? time(),
        ];

        $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        @file_put_contents($this->filePath, $line, FILE_APPEND | LOCK_EX);

        $this->pruneIfOversized();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(?string $routeFilter = null): array
    {
        if (! is_file($this->filePath)) {
            return [];
        }

        $lines = @file($this->filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if (! is_array($lines)) {
            return [];
        }

        $records = [];

        foreach ($lines as $line) {
            $decoded = json_decode($line, true);

            if (! is_array($decoded) || ! is_string($decoded['r'] ?? null)) {
                continue;
            }

            if ($routeFilter !== null && $routeFilter !== '' && ! str_contains($decoded['r'], $routeFilter)) {
                continue;
            }

            /** @var array<string, mixed> $decoded */
            $records[] = $decoded;
        }

        return $records;
    }

    /**
     * Compute per-route Google Core Web Vitals p75 summary and Good/Needs-Work/Poor ratings.
     *
     * @return list<array{
     *   route: string,
     *   samples: int,
     *   lcp_p75: float|null,
     *   lcp_rating: string,
     *   lcp_element: string,
     *   inp_p75: float|null,
     *   inp_rating: string,
     *   inp_element: string,
     *   cls_p75: float|null,
     *   cls_rating: string,
     *   fcp_p75: float|null,
     *   ttfb_p75: float|null,
     *   ttfb_rating: string,
     *   overall: string,
     * }>
     */
    public function summarize(?string $routeFilter = null): array
    {
        $records = $this->all($routeFilter);

        if ($records === []) {
            return [];
        }

        /** @var array<string, array{lcp: list<float>, inp: list<float>, cls: list<float>, fcp: list<float>, ttfb: list<float>, lcpEl: array<string, int>, inpEl: array<string, int>, n: int}> $byRoute */
        $byRoute = [];

        foreach ($records as $rec) {
            $route = is_string($rec['r'] ?? null) ? $rec['r'] : '/';
            $byRoute[$route] ??= [
                'lcp' => [],
                'inp' => [],
                'cls' => [],
                'fcp' => [],
                'ttfb' => [],
                'lcpEl' => [],
                'inpEl' => [],
                'n' => 0,
            ];
            $byRoute[$route]['n']++;

            foreach (['lcp', 'inp', 'cls', 'fcp', 'ttfb'] as $m) {
                if (is_numeric($rec[$m] ?? null)) {
                    $byRoute[$route][$m][] = (float) $rec[$m];
                }
            }

            if (is_string($rec['lcpEl'] ?? null) && $rec['lcpEl'] !== '') {
                $el = $rec['lcpEl'];
                $byRoute[$route]['lcpEl'][$el] = ($byRoute[$route]['lcpEl'][$el] ?? 0) + 1;
            }

            if (is_string($rec['inpEl'] ?? null) && $rec['inpEl'] !== '') {
                $el = $rec['inpEl'];
                $byRoute[$route]['inpEl'][$el] = ($byRoute[$route]['inpEl'][$el] ?? 0) + 1;
            }
        }

        $rows = [];

        foreach ($byRoute as $route => $bucket) {
            $lcpP75 = self::percentile($bucket['lcp'], 75);
            $inpP75 = self::percentile($bucket['inp'], 75);
            $clsP75 = self::percentile($bucket['cls'], 75);
            $fcpP75 = self::percentile($bucket['fcp'], 75);
            $ttfbP75 = self::percentile($bucket['ttfb'], 75);

            $lcpRate = self::rate('lcp', $lcpP75);
            $inpRate = self::rate('inp', $inpP75);
            $clsRate = self::rate('cls', $clsP75);
            $ttfbRate = self::rate('ttfb', $ttfbP75);

            $core = [$lcpRate, $inpRate, $clsRate];
            $overall = in_array('poor', $core, true)
                ? 'poor'
                : (in_array('needs-improvement', $core, true) ? 'needs-improvement' : 'good');

            $rows[] = [
                'route' => $route,
                'samples' => $bucket['n'],
                'lcp_p75' => $lcpP75 !== null ? round($lcpP75, 1) : null,
                'lcp_rating' => $lcpRate,
                'lcp_element' => self::topKey($bucket['lcpEl']),
                'inp_p75' => $inpP75 !== null ? round($inpP75, 1) : null,
                'inp_rating' => $inpRate,
                'inp_element' => self::topKey($bucket['inpEl']),
                'cls_p75' => $clsP75 !== null ? round($clsP75, 4) : null,
                'cls_rating' => $clsRate,
                'fcp_p75' => $fcpP75 !== null ? round($fcpP75, 1) : null,
                'ttfb_p75' => $ttfbP75 !== null ? round($ttfbP75, 1) : null,
                'ttfb_rating' => $ttfbRate,
                'overall' => $overall,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ($b['lcp_p75'] ?? -1.0) <=> ($a['lcp_p75'] ?? -1.0));

        return $rows;
    }

    public function clear(): void
    {
        if (is_file($this->filePath)) {
            @file_put_contents($this->filePath, '', LOCK_EX);
        }
    }

    public static function rate(string $metric, ?float $value): string
    {
        if ($value === null || ! isset(self::THRESHOLDS[$metric])) {
            return 'n/a';
        }

        [$good, $poor] = self::THRESHOLDS[$metric];

        if ($value <= $good) {
            return 'good';
        }

        return $value <= $poor ? 'needs-improvement' : 'poor';
    }

    /**
     * @param  list<float>  $values
     */
    public static function percentile(array $values, int $p): ?float
    {
        $n = count($values);

        if ($n === 0) {
            return null;
        }

        sort($values);
        $index = (int) ceil(($p / 100) * $n) - 1;
        $index = max(0, min($n - 1, $index));

        return $values[$index];
    }

    public static function sanitizeRoute(string $route): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9\/._:-]/', '', trim($route)) ?? '/';
        $clean = '/'.ltrim($clean, '/');

        return substr($clean, 0, 120);
    }

    public static function sanitizeSelector(string $selector): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9#._:-]/', '', trim($selector)) ?? '';

        return substr($clean, 0, 64);
    }

    /**
     * @param  array<string, int>  $counts
     */
    private static function topKey(array $counts): string
    {
        if ($counts === []) {
            return '';
        }

        arsort($counts);

        return (string) array_key_first($counts);
    }

    private function pruneIfOversized(): void
    {
        if (! is_file($this->filePath)) {
            return;
        }

        // Only prune once file exceeds ~256 B per max entry to avoid reading on every beacon.
        if ((int) @filesize($this->filePath) < $this->maxEntries * 256) {
            return;
        }

        $lines = @file($this->filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if (! is_array($lines) || count($lines) <= $this->maxEntries) {
            return;
        }

        $kept = array_slice($lines, -$this->maxEntries);
        @file_put_contents($this->filePath, implode("\n", $kept)."\n", LOCK_EX);
    }
}

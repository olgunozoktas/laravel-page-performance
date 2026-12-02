<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Olgun\PagePerformance\Trace\TraceStore;

final class TraceShowCommand extends Command
{
    protected $signature = 'perf:trace:show
        {id? : Trace ID to inspect (defaults to the most recent trace)}
        {--limit=30 : Number of slowest components to display}
        {--tree : Print an ASCII hierarchical component flame tree}
        {--json : Output the full trace payload as JSON}';

    protected $description = 'Inspect a recorded Page Performance trace (component hotspots, flame tree, SQL, memory, and hints)';

    public function handle(TraceStore $store): int
    {
        $idArg = $this->argument('id');
        $trace = is_string($idArg) && $idArg !== '' ? $store->get($idArg) : $store->latest();

        if ($trace === null) {
            $message = is_string($idArg) && $idArg !== ''
                ? sprintf('Trace [%s] not found.', $idArg)
                : 'No traces recorded yet.';
            $this->components->error($message);

            return self::FAILURE;
        }

        if ((bool) $this->option('json')) {
            $this->line(json_encode($trace, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        /** @var array<string, int> $strategies */
        $strategies = is_array($trace['strategies'] ?? null) ? $trace['strategies'] : [];

        $this->table([], [
            ['ID', self::toString($trace['id'] ?? '-')],
            ['URL', sprintf('%s %s', self::toString($trace['method'] ?? 'GET'), self::toString($trace['url'] ?? '/'))],
            ['Mode', self::toString($trace['mode'] ?? 'optimized')],
            ['Blade Render', self::formatMs(self::toFloat($trace['render_ms'] ?? 0))],
            ['Total Request', self::formatMs(self::toFloat($trace['request_ms'] ?? 0))],
            ['SQL Queries', sprintf('%d (%d duplicates · %s)', self::toInt($trace['sql_count'] ?? 0), self::toInt($trace['sql_duplicates'] ?? 0), self::formatMs(self::toFloat($trace['sql_ms'] ?? 0)))],
            ['Peak Memory', number_format(self::toFloat($trace['peak_memory_mb'] ?? 0), 2).' MB'],
            ['Response Size', sprintf('%s KB raw / %s KB gzip', number_format(self::toInt($trace['response_bytes'] ?? 0) / 1024, 1), number_format(self::toInt($trace['gzip_bytes'] ?? 0) / 1024, 1))],
            ['Components', (string) self::toInt($trace['total_components'] ?? 0)],
            ['Strategies', self::formatStrategies($strategies)],
        ]);

        /** @var list<array<string, mixed>> $components */
        $components = is_array($trace['components'] ?? null) ? $trace['components'] : [];
        $limit = max(1, (int) $this->option('limit'));

        if ($components !== []) {
            $rows = [];

            foreach (array_slice($components, 0, $limit) as $index => $comp) {
                /** @var array<string, int> $compStrategies */
                $compStrategies = is_array($comp['strategies'] ?? null) ? $comp['strategies'] : [];
                $rows[] = [
                    $index + 1,
                    self::toString($comp['name'] ?? '-'),
                    self::toInt($comp['count'] ?? 0),
                    self::formatStrategies($compStrategies),
                    self::formatMs(self::toFloat($comp['self_time'] ?? 0)),
                    self::formatMs(self::toFloat($comp['total_ms'] ?? 0)),
                ];
            }

            $this->table(['#', 'Component', 'Count', 'Strategies', 'Self Time', 'Total Time'], $rows);
        }

        /** @var list<array<string, mixed>> $sqlQueries */
        $sqlQueries = is_array($trace['sql_queries'] ?? null) ? $trace['sql_queries'] : [];

        if ($sqlQueries !== []) {
            $sqlRows = [];

            foreach (array_slice($sqlQueries, 0, $limit) as $index => $query) {
                $rawFlags = is_array($query['flags'] ?? null) ? $query['flags'] : [];
                $flags = array_values(array_filter($rawFlags, is_string(...)));
                $sqlRows[] = [
                    $index + 1,
                    self::toInt($query['runs'] ?? 0),
                    self::formatMs(self::toFloat($query['total_ms'] ?? 0)),
                    self::formatMs(self::toFloat($query['max_ms'] ?? 0)),
                    $flags === [] ? '-' : implode(', ', $flags),
                    Str::limit(self::toString($query['sql'] ?? '-'), 90),
                ];
            }

            $this->newLine();
            $this->line('<fg=cyan>SQL Queries (normalized, zero bindings):</>');
            $this->table(['#', 'Runs', 'Total', 'Max', 'Flags', 'SQL'], $sqlRows);
        }

        if ((bool) $this->option('tree')) {
            /** @var list<array<string, mixed>> $entries */
            $entries = is_array($trace['entries'] ?? null) ? $trace['entries'] : [];

            if ($entries !== []) {
                $this->newLine();
                $this->line('<fg=cyan>Flame Tree:</>');

                foreach ($entries as $entry) {
                    $depth = max(0, self::toInt($entry['depth'] ?? 0));
                    $indent = str_repeat('  ', $depth);
                    $prefix = $depth === 0 ? '' : '└─ ';
                    $this->line(sprintf(
                        '  %s%s<%s> [%s] %s (self %s)',
                        $indent,
                        $prefix,
                        self::toString($entry['name'] ?? '-'),
                        self::toString($entry['strategy'] ?? 'compiled'),
                        self::formatMs(self::toFloat($entry['duration'] ?? 0)),
                        self::formatMs(self::toFloat($entry['self_time'] ?? 0)),
                    ));
                }
            }
        }

        /** @var list<string> $recommendations */
        $recommendations = is_array($trace['recommendations'] ?? null) ? $trace['recommendations'] : [];

        if ($recommendations !== []) {
            $this->newLine();
            $this->line('<fg=yellow>Recommendations:</>');

            foreach ($recommendations as $hint) {
                $this->line('  • '.$hint);
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $strategies
     */
    private static function formatStrategies(array $strategies): string
    {
        $parts = [];

        foreach ($strategies as $strategy => $count) {
            if ($count > 0) {
                $parts[] = $count.' '.$strategy;
            }
        }

        return $parts === [] ? '-' : implode(', ', $parts);
    }

    private static function toString(mixed $value, string $fallback = ''): string
    {
        return is_string($value) ? $value : (is_numeric($value) ? (string) $value : $fallback);
    }

    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function toFloat(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private static function formatMs(float $ms): string
    {
        if ($ms >= 1000.0) {
            return number_format($ms / 1000.0, 2).'s';
        }

        if ($ms > 0.0 && $ms < 0.01) {
            return number_format($ms * 1000.0, 1).'us';
        }

        return number_format($ms, 2).'ms';
    }
}

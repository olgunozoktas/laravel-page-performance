<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Olgun\PagePerformance\Trace\TraceStore;

final class TraceListCommand extends Command
{
    protected $signature = 'perf:trace:list
        {--limit=30 : Maximum number of recorded traces to display}
        {--sort=recent : Sort order (recent, render, request, queries)}
        {--json : Output traces as JSON}';

    protected $description = 'List recorded Page Performance flame-chart traces (Blade + SQL + Memory)';

    public function handle(TraceStore $store): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $sort = is_string($this->option('sort')) ? $this->option('sort') : 'recent';
        $traces = $store->list($limit);

        if ($sort === 'render') {
            usort($traces, static fn (array $a, array $b): int => self::toFloat($b['render_ms'] ?? 0) <=> self::toFloat($a['render_ms'] ?? 0));
        } elseif ($sort === 'request') {
            usort($traces, static fn (array $a, array $b): int => self::toFloat($b['request_ms'] ?? 0) <=> self::toFloat($a['request_ms'] ?? 0));
        } elseif ($sort === 'queries') {
            usort($traces, static fn (array $a, array $b): int => self::toInt($b['sql_count'] ?? 0) <=> self::toInt($a['sql_count'] ?? 0));
        }

        if ((bool) $this->option('json')) {
            $this->line(json_encode($traces, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        if ($traces === []) {
            $this->components->warn('No traces recorded yet. Enable PagePerformance::debug() or PAGE_PERFORMANCE_DEBUG=true and visit a page.');

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($traces as $trace) {
            $sql = sprintf(
                '%d (%d dup · %s)',
                self::toInt($trace['sql_count'] ?? 0),
                self::toInt($trace['sql_duplicates'] ?? 0),
                self::formatMs(self::toFloat($trace['sql_ms'] ?? 0)),
            );

            $rows[] = [
                self::toString($trace['id'] ?? '-'),
                self::toString($trace['url'] ?? '/'),
                self::toString($trace['mode'] ?? 'optimized'),
                self::formatMs(self::toFloat($trace['render_ms'] ?? 0)),
                self::formatMs(self::toFloat($trace['request_ms'] ?? 0)),
                $sql,
                number_format(self::toFloat($trace['peak_memory_mb'] ?? 0), 1).' MB',
                number_format(self::toInt($trace['response_bytes'] ?? 0) / 1024, 1).' KB',
            ];
        }

        $this->table(
            ['ID', 'URL', 'Mode', 'Render', 'Total', 'SQL', 'Peak RAM', 'Wire'],
            $rows,
        );

        $this->line('  Run `php artisan perf:trace:show [id] --tree` to inspect a trace.');

        return self::SUCCESS;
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

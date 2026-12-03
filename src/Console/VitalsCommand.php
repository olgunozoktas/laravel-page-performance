<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Olgun\PagePerformance\Vitals\WebVitalsStore;

/**
 * Displays per-route real-user Google Core Web Vitals (p75 LCP, INP, CLS, FCP,
 * TTFB) collected by `@perfVitals`, rated against Google's official thresholds.
 */
final class VitalsCommand extends Command
{
    protected $signature = 'perf:vitals
        {--route= : Filter by route substring}
        {--clear : Clear stored Web Vitals samples}
        {--json : Output p75 metrics as JSON}';

    protected $description = 'Show p75 real-user Google Core Web Vitals (LCP, INP, CLS, TTFB) collected via @perfVitals';

    public function handle(WebVitalsStore $store): int
    {
        if ($this->option('clear') === true) {
            $store->clear();
            $this->components->info('Cleared stored Web Vitals samples.');

            return self::SUCCESS;
        }

        $filter = $this->option('route');
        $rows = $store->summarize(is_string($filter) ? $filter : null);

        if ($this->option('json') === true) {
            $this->line(json_encode($rows, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($rows === []) {
            $this->components->info('No Web Vitals samples recorded yet. Enable page-performance.vitals.enabled and add @perfVitals to your layout.');

            return self::SUCCESS;
        }

        $table = [];

        foreach ($rows as $row) {
            $table[] = [
                $row['route'],
                (string) $row['samples'],
                $row['lcp_p75'] !== null ? sprintf('%.0f ms (%s)', $row['lcp_p75'], $row['lcp_rating']) : '-',
                $row['inp_p75'] !== null ? sprintf('%.0f ms (%s)', $row['inp_p75'], $row['inp_rating']) : '-',
                $row['cls_p75'] !== null ? sprintf('%.3f (%s)', $row['cls_p75'], $row['cls_rating']) : '-',
                $row['ttfb_p75'] !== null ? sprintf('%.0f ms (%s)', $row['ttfb_p75'], $row['ttfb_rating']) : '-',
                $row['lcp_element'] !== '' ? $row['lcp_element'] : '-',
                strtoupper($row['overall']),
            ];
        }

        $this->components->twoColumnDetail('<options=bold>Google Core Web Vitals (p75 RUM)</>', sprintf('%d route(s)', count($table)));
        $this->table(['route', 'n', 'LCP p75', 'INP p75', 'CLS p75', 'TTFB p75', 'LCP el', 'status'], $table);

        return self::SUCCESS;
    }
}

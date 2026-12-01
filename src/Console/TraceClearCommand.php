<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Olgun\PagePerformance\Trace\TraceStore;

final class TraceClearCommand extends Command
{
    protected $signature = 'perf:trace:clear';

    protected $description = 'Remove all recorded Page Performance flame-chart traces';

    public function handle(TraceStore $store): int
    {
        $removed = $store->clear();
        $this->components->info(sprintf('Cleared %d recorded %s.', $removed, $removed === 1 ? 'trace' : 'traces'));

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Olgun\PagePerformance\Audit\RustAuditorBridge;

final class PlanBladeOptimization extends Command
{
    protected $signature = 'perf:blade-plan
        {--path=* : Component directories to scan (defaults to resources/views/components)}
        {--include-vendor : Also scan registered package anonymous component directories}
        {--engine=auto : Analyzer engine (auto, php, rust)}
        {--detail : Print every component classification with safe/unsafe props and reasons}
        {--json : Output the full plan as JSON}';

    protected $description = 'Analyze anonymous Blade components and generate an optimal fold/memo/compile configuration';

    public function handle(): int
    {
        $paths = $this->resolveScanPaths();

        if ($paths === []) {
            $this->components->warn('No anonymous component directories found to scan.');

            return self::SUCCESS;
        }

        $engineArg = $this->option('engine');
        $engine = is_string($engineArg) && in_array($engineArg, ['auto', 'php', 'rust'], true)
            ? $engineArg
            : 'auto';

        $bridge = RustAuditorBridge::fromConfig();

        if ($engine === 'rust' && ! $bridge->available()) {
            $this->components->error('Rust binary not found. Run bin/build-rust.sh or use --engine=php.');

            return self::FAILURE;
        }

        $plan = $bridge->plan($paths, base_path(), $engine);

        if ((bool) $this->option('json')) {
            $this->line(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('<options=bold>Engine</>', sprintf('%s · %d components in %.2f ms', $plan['engine'], $plan['summary']['total'], $plan['elapsed_ms']));

        $summary = $plan['summary'];
        $this->table(
            ['Total', 'Fold (0ms)', 'Memo (cached)', 'Compile (fast fn)', 'Exclude (standard Blade)'],
            [[
                $summary['total'],
                $summary['fold'],
                $summary['memo'],
                $summary['compile'],
                $summary['exclude'],
            ]],
        );

        if ($plan['directories'] !== []) {
            $dirRows = [];

            foreach ($plan['directories'] as $dir => $counts) {
                $dirRows[] = [
                    $dir,
                    $counts['fold'],
                    $counts['memo'],
                    $counts['compile'],
                    $counts['exclude'],
                    $counts['recommended'],
                ];
            }

            $this->table(['Directory', 'Fold', 'Memo', 'Compile', 'Exclude', 'Recommended'], $dirRows);
        }

        if ((bool) $this->option('detail') && $plan['components'] !== []) {
            $detailRows = [];

            foreach ($plan['components'] as $comp) {
                $detailRows[] = [
                    $comp['name'],
                    $comp['strategy'],
                    implode(', ', $comp['safe_props']) ?: '-',
                    implode('; ', $comp['reasons']),
                ];
            }

            $this->table(['Component', 'Strategy', 'Auto-Safe Props', 'Reason'], $detailRows);
        }

        $this->newLine();
        $this->line('<fg=cyan>Recommended AppServiceProvider::boot() configuration:</>');
        $this->newLine();
        $this->line($plan['snippet']);

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function resolveScanPaths(): array
    {
        /** @var list<string> $custom */
        $custom = array_values(array_filter(
            (array) $this->option('path'),
            static fn (mixed $p): bool => is_string($p) && $p !== '',
        ));

        $dirs = $custom !== [] ? $custom : [resource_path('views/components')];

        if ((bool) $this->option('include-vendor')) {
            /** @var LaravelBladeCompiler $blade */
            $blade = app('blade.compiler');

            foreach ($blade->getAnonymousComponentPaths() as $entry) {
                if (is_array($entry) && is_string($entry['path'] ?? null) && $entry['path'] !== '') {
                    $dirs[] = $entry['path'];
                }
            }
        }

        return array_values(array_unique(array_filter($dirs, static fn (string $d): bool => is_dir($d))));
    }
}

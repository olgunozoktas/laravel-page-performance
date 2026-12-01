<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Olgun\PagePerformance\Blade\BladeBundleCompiler;
use Olgun\PagePerformance\Blade\BladeConfig;

final class WarmBladeCache extends Command
{
    protected $signature = 'perf:blade:warm
        {--path=* : Component directories to precompile (defaults to configured Blade paths + resources/views/components)}
        {--include-vendor : Include registered package anonymous component directories}
        {--output= : Custom output file path (defaults to bootstrap/cache/perf-blade-bundle.php)}
        {--clear : Remove the precompiled bundle file instead of building it}';

    protected $description = 'Precompile anonymous Blade components into a single OPcache-preloadable PHP bundle';

    public function handle(BladeConfig $config): int
    {
        $outputOpt = $this->option('output');
        $outputPath = is_string($outputOpt) && $outputOpt !== ''
            ? $outputOpt
            : config()->string('page-performance.blade.bundle_path', BladeBundleCompiler::defaultBundlePath());

        if ((bool) $this->option('clear')) {
            $removed = BladeBundleCompiler::clear($outputPath);
            $this->components->info($removed
                ? sprintf('Removed precompiled Blade bundle [%s].', $outputPath)
                : sprintf('No precompiled Blade bundle found at [%s].', $outputPath));

            return self::SUCCESS;
        }

        $paths = $this->resolveDirectories($config);

        if ($paths === []) {
            $this->components->warn('No anonymous component directories found to precompile.');

            return self::SUCCESS;
        }

        /** @var LaravelBladeCompiler $blade */
        $blade = app('blade.compiler');
        $compiler = new BladeBundleCompiler($blade, $config);
        $result = $compiler->compile($paths, $outputPath);

        $this->components->twoColumnDetail('<options=bold>Bundle</>', $result['bundle']);
        $this->components->twoColumnDetail('<options=bold>Compiled</>', sprintf('%d components (%s KB in %.2f ms)', $result['compiled'], number_format($result['bytes'] / 1024, 1), $result['elapsed_ms']));

        if ($result['skipped'] > 0 || $result['conflicts'] > 0) {
            $this->components->twoColumnDetail('<options=bold>Fallback</>', sprintf('%d skipped, %d import-alias conflicts (compiled individually)', $result['skipped'], $result['conflicts']));
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function resolveDirectories(BladeConfig $config): array
    {
        /** @var list<string> $custom */
        $custom = array_values(array_filter(
            (array) $this->option('path'),
            static fn (mixed $p): bool => is_string($p) && $p !== '',
        ));

        $dirs = $custom !== [] ? $custom : array_merge($config->configuredDirectories(), [resource_path('views/components')]);

        if ((bool) $this->option('include-vendor') || $config->includesVendorAnonymous()) {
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

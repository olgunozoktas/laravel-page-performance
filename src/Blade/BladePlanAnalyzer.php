<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Static auto-optimization advisor for anonymous Blade components.
 *
 * Scans component directories and classifies every `.blade.php` component into
 * the optimal strategy (`fold`, `memo`, `compile`, or `exclude`), infers
 * pass-through `safe: [...]` props via {@see FoldSafePropAnalyzer}, and emits
 * a ready-to-paste `PagePerformance::optimize()` configuration.
 */
final readonly class BladePlanAnalyzer
{
    /**
     * Analyze all `.blade.php` anonymous components inside the given directories.
     *
     * @param  list<string>  $directories
     * @return array{
     *   summary: array{total: int, fold: int, memo: int, compile: int, exclude: int},
     *   directories: array<string, array{fold: int, memo: int, compile: int, exclude: int, recommended: string}>,
     *   components: list<array{
     *     name: string,
     *     path: string,
     *     directory: string,
     *     strategy: string,
     *     safe_props: list<string>,
     *     unsafe_props: list<string>,
     *     reasons: list<string>,
     *     is_leaf: bool,
     *   }>,
     *   snippet: string,
     * }
     */
    public static function analyze(array $directories, ?string $basePath = null): array
    {
        $summary = ['total' => 0, 'fold' => 0, 'memo' => 0, 'compile' => 0, 'exclude' => 0];
        /** @var array<string, array{fold: int, memo: int, compile: int, exclude: int, recommended: string}> $byDirectory */
        $byDirectory = [];
        $components = [];

        foreach ($directories as $rootDir) {
            if (! is_dir($rootDir)) {
                continue;
            }

            $realRoot = realpath($rootDir) ?: $rootDir;
            $files = self::collectBladeFiles($realRoot);

            foreach ($files as $filePath) {
                $item = self::classifyFile($filePath, $realRoot, $basePath);
                $components[] = $item;
                $summary['total']++;

                $dirKey = $item['directory'];

                if (! isset($byDirectory[$dirKey])) {
                    $byDirectory[$dirKey] = ['fold' => 0, 'memo' => 0, 'compile' => 0, 'exclude' => 0, 'recommended' => 'compile'];
                }

                if ($item['strategy'] === 'fold') {
                    $summary['fold']++;
                    $byDirectory[$dirKey]['fold']++;
                } elseif ($item['strategy'] === 'memo') {
                    $summary['memo']++;
                    $byDirectory[$dirKey]['memo']++;
                } elseif ($item['strategy'] === 'exclude') {
                    $summary['exclude']++;
                    $byDirectory[$dirKey]['exclude']++;
                } else {
                    $summary['compile']++;
                    $byDirectory[$dirKey]['compile']++;
                }
            }
        }

        foreach ($byDirectory as $dirKey => $counts) {
            $byDirectory[$dirKey]['recommended'] = self::recommendDirectoryStrategy($counts);
        }

        ksort($byDirectory);
        usort($components, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return [
            'summary' => $summary,
            'directories' => $byDirectory,
            'components' => $components,
            'snippet' => self::buildConfigSnippet($directories, $byDirectory, $components, $basePath),
        ];
    }

    /**
     * Classify a single anonymous component file.
     *
     * @return array{
     *   name: string,
     *   path: string,
     *   directory: string,
     *   strategy: string,
     *   safe_props: list<string>,
     *   unsafe_props: list<string>,
     *   reasons: list<string>,
     *   is_leaf: bool,
     * }
     */
    public static function classifyFile(string $filePath, string $rootDir, ?string $basePath = null): array
    {
        $source = (string) @file_get_contents($filePath);
        $parsed = DirectiveParser::parse($source);
        $compileBlockers = FoldSafetyChecker::compileBlockers($source);
        $foldReasons = FoldSafetyChecker::unsafeFoldReasons($source);
        $isLeaf = ! str_contains($source, '<x-')
            && ! str_contains($source, '@include')
            && ! str_contains($source, 'view(')
            && ! str_contains($source, '<livewire:')
            && ! str_contains($source, '@livewire');

        $propNames = array_keys($parsed->props);
        $safeProps = FoldSafePropAnalyzer::safeProps($source, $parsed->props);
        $unsafeProps = array_values(array_diff($propNames, $safeProps));

        $relativePath = self::relativePath($filePath, $basePath);
        $relativeToRoot = ltrim(str_replace($rootDir, '', $filePath), DIRECTORY_SEPARATOR);
        $componentName = preg_replace('/\.blade\.php$/', '', str_replace(DIRECTORY_SEPARATOR, '.', $relativeToRoot)) ?? $relativeToRoot;
        $componentName = preg_replace('/\.index$/', '', $componentName) ?? $componentName;
        $dirPath = self::relativePath(dirname($filePath), $basePath);

        if ($compileBlockers !== []) {
            return [
                'name' => $componentName,
                'path' => $relativePath,
                'directory' => $dirPath,
                'strategy' => 'exclude',
                'safe_props' => [],
                'unsafe_props' => $propNames,
                'reasons' => $compileBlockers,
                'is_leaf' => $isLeaf,
            ];
        }

        if ($foldReasons !== [] || $parsed->aware !== []) {
            $reasons = $foldReasons;

            if ($parsed->aware !== []) {
                $reasons[] = 'uses @aware('.implode(', ', array_keys($parsed->aware)).')';
            }

            return [
                'name' => $componentName,
                'path' => $relativePath,
                'directory' => $dirPath,
                'strategy' => 'compile',
                'safe_props' => $safeProps,
                'unsafe_props' => $unsafeProps,
                'reasons' => $reasons,
                'is_leaf' => $isLeaf,
            ];
        }

        // Pure component with zero fold blockers:
        // - If all props are pass-through safe (or no props), it can FOLD!
        // - If it branches on dynamic props (`$unsafeProps !== []`), `memo` is ideal for repeated renders!
        if ($unsafeProps === []) {
            return [
                'name' => $componentName,
                'path' => $relativePath,
                'directory' => $dirPath,
                'strategy' => 'fold',
                'safe_props' => $safeProps,
                'unsafe_props' => [],
                'reasons' => $safeProps === []
                    ? ['pure static/pass-through component']
                    : ['all @props are pass-through safe: '.implode(', ', $safeProps)],
                'is_leaf' => $isLeaf,
            ];
        }

        return [
            'name' => $componentName,
            'path' => $relativePath,
            'directory' => $dirPath,
            'strategy' => 'memo',
            'safe_props' => $safeProps,
            'unsafe_props' => $unsafeProps,
            'reasons' => ['pure component branching on dynamic props: '.implode(', ', $unsafeProps)],
            'is_leaf' => $isLeaf,
        ];
    }

    /**
     * @return list<string>
     */
    private static function collectBladeFiles(string $rootDir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @param  array{fold: int, memo: int, compile: int, exclude: int, recommended?: string}  $counts
     */
    private static function recommendDirectoryStrategy(array $counts): string
    {
        if ($counts['compile'] === 0 && $counts['exclude'] === 0 && $counts['fold'] > 0 && $counts['memo'] === 0) {
            return 'fold';
        }

        if ($counts['compile'] === 0 && $counts['exclude'] === 0 && ($counts['memo'] > 0 || $counts['fold'] > 0)) {
            return $counts['fold'] >= $counts['memo'] ? 'fold' : 'memo';
        }

        return 'compile';
    }

    /**
     * @param  list<string>  $directories
     * @param  array<string, array{fold: int, memo: int, compile: int, exclude: int, recommended: string}>  $byDirectory
     * @param  list<array{name: string, path: string, directory: string, strategy: string, safe_props: list<string>, unsafe_props: list<string>, reasons: list<string>, is_leaf: bool}>  $components
     */
    public static function buildSnippet(
        array $directories,
        array $byDirectory,
        array $components,
        ?string $basePath,
    ): string {
        return self::buildConfigSnippet($directories, $byDirectory, $components, $basePath);
    }

    /**
     * @param  list<string>  $directories
     * @param  array<string, array{fold: int, memo: int, compile: int, exclude: int, recommended: string}>  $byDirectory
     * @param  list<array{name: string, path: string, directory: string, strategy: string, safe_props: list<string>, unsafe_props: list<string>, reasons: list<string>, is_leaf: bool}>  $components
     */
    private static function buildConfigSnippet(
        array $directories,
        array $byDirectory,
        array $components,
        ?string $basePath,
    ): string {
        $lines = ['PagePerformance::optimize()'];
        $hasAutoSafe = false;

        foreach ($components as $comp) {
            if ($comp['strategy'] === 'fold' && $comp['safe_props'] !== []) {
                $hasAutoSafe = true;

                break;
            }
        }

        if ($hasAutoSafe) {
            $lines[] = '    ->autoSafeFold(true)';
        }

        foreach ($directories as $dir) {
            $rel = self::relativePath($dir, $basePath);
            $lines[] = sprintf('    ->in(base_path(%s))', var_export($rel, true));
        }

        foreach ($byDirectory as $dirKey => $info) {
            if ($info['recommended'] === 'fold') {
                $lines[] = sprintf('    ->in(base_path(%s), fold: true)', var_export($dirKey, true));
            } elseif ($info['recommended'] === 'memo') {
                $lines[] = sprintf('    ->in(base_path(%s), memo: true)', var_export($dirKey, true));
            }
        }

        foreach ($components as $comp) {
            if ($comp['strategy'] === 'exclude') {
                $lines[] = sprintf('    ->in(base_path(%s), compile: false)', var_export($comp['path'], true));
            }
        }

        $lines[] = '    ->minifyWhitespace(true);';

        return implode("\n", $lines);
    }

    private static function relativePath(string $path, ?string $basePath): string
    {
        if ($basePath === null || $basePath === '') {
            return $path;
        }

        $realBase = rtrim(realpath($basePath) ?: $basePath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $realPath = realpath($path) ?: $path;

        if (str_starts_with($realPath, $realBase)) {
            return substr($realPath, strlen($realBase));
        }

        return $path;
    }
}

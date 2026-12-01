<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Str;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Livewire\Blaze\Blaze;

/**
 * Resolves a `<x-...>` tag name to an anonymous `.blade.php` component file
 * and determines which optimization strategy applies.
 */
final readonly class ComponentResolver
{
    public function __construct(
        private LaravelBladeCompiler $blade,
        private BladeConfig $config,
    ) {}

    /**
     * Resolve an anonymous component tag name to an absolute `.blade.php` file,
     * or null when the component is class-based or does not exist.
     */
    public function resolvePath(string $name): ?string
    {
        if ($this->isClassComponent($name)) {
            return null;
        }

        if (str_contains($name, '::')) {
            [$namespace, $component] = explode('::', $name, 2);

            return $this->resolveNamespaced($namespace, $component);
        }

        $relative = str_replace('.', DIRECTORY_SEPARATOR, $name);

        // 1. Default application anonymous component directory.
        $found = $this->findInDirectory(resource_path('views/components'), $relative);

        if ($found !== null) {
            return $found;
        }

        // 2. Registered anonymous component paths (Laravel Blade::anonymousComponentPath).
        foreach ($this->blade->getAnonymousComponentPaths() as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $prefix = $entry['prefix'] ?? null;
            $dir = $entry['path'] ?? null;

            if (! is_string($dir) || $dir === '') {
                continue;
            }

            if (is_string($prefix) && $prefix !== '') {
                if (! str_starts_with($name, $prefix.'.')) {
                    continue;
                }

                $sub = str_replace('.', DIRECTORY_SEPARATOR, substr($name, strlen($prefix) + 1));
                $found = $this->findInDirectory($dir, $sub);
            } else {
                $found = $this->findInDirectory($dir, $relative);
            }

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Decide the optimization strategy for a resolved anonymous component file.
     *
     * @return array{compile: bool, memo: bool, fold: bool, safe: list<string>, unsafe: list<string>, source: string, parsed: DirectiveParser}|null
     */
    public function strategyFor(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $source = (string) file_get_contents($path);
        $parsed = DirectiveParser::parse($source);
        $opt = $parsed->optimization;

        // Explicit exclusion always wins unless overridden by a file-level directive.
        if ($opt['compile'] === false) {
            return null;
        }

        // Coexistence with upstream livewire/blaze: if livewire/blaze is installed
        // and the file uses @blaze (without @perf) and is NOT configured in our
        // BladeConfig, leave it to livewire/blaze so the two compilers never collide.
        if (
            self::upstreamBlazeInstalled()
            && $opt['present']
            && ! preg_match('/(?<![\w@])@perf\b/', DirectiveParser::stripNonDirectiveRegions($source))
            && ! $this->config->shouldCompile($path)
        ) {
            return null;
        }

        if (! FoldSafetyChecker::isSafeToCompile($source)) {
            return null;
        }

        $configuredCompile = $this->config->shouldCompile($path);
        $configuredMemo = $this->config->shouldMemoize($path);
        $configuredFold = $this->config->shouldFold($path);

        // Support vendor anonymous component paths when opted in.
        if (! $configuredCompile && ! $this->config->isExplicitlyExcluded($path) && $this->config->includesVendorAnonymous()) {
            $configuredCompile = $this->isRegisteredAnonymousPath($path);
        }

        $shouldCompile = $opt['present']
            ? ($opt['compile'] ?? true)
            : $configuredCompile;

        if (! $shouldCompile) {
            return null;
        }

        $shouldMemo = $opt['memo'] ?? $configuredMemo;
        $shouldFold = $opt['fold'] ?? $configuredFold;

        return [
            'compile' => true,
            'memo' => $shouldMemo,
            'fold' => $shouldFold,
            'safe' => $opt['safe'],
            'unsafe' => $opt['unsafe'],
            'source' => $source,
            'parsed' => $parsed,
        ];
    }

    public static function upstreamBlazeInstalled(): bool
    {
        return class_exists(Blaze::class);
    }

    private function resolveNamespaced(string $namespace, string $component): ?string
    {
        $relative = str_replace('.', DIRECTORY_SEPARATOR, $component);

        $namespaces = $this->blade->getAnonymousComponentNamespaces();

        if (isset($namespaces[$namespace]) && is_string($namespaces[$namespace])) {
            $base = $namespaces[$namespace];
            $dir = is_dir($base) ? $base : resource_path('views/'.str_replace('.', DIRECTORY_SEPARATOR, $base));
            $found = $this->findInDirectory($dir, $relative);

            if ($found !== null) {
                return $found;
            }
        }

        // Laravel's Blade::anonymousComponentPath($dir, $prefix) registers prefixed paths
        // invoked with `<x-prefix::component>` syntax!
        foreach ($this->blade->getAnonymousComponentPaths() as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $prefix = $entry['prefix'] ?? null;
            $dir = $entry['path'] ?? null;

            if ($prefix === $namespace && is_string($dir) && $dir !== '') {
                $found = $this->findInDirectory($dir, $relative);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function findInDirectory(string $directory, string $relative): ?string
    {
        $base = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$relative;
        $leaf = basename($relative);

        $candidates = [
            $base.'.blade.php',
            $base.DIRECTORY_SEPARATOR.'index.blade.php',
            $base.DIRECTORY_SEPARATOR.$leaf.'.blade.php',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $real = realpath($candidate);

                return $real !== false ? $real : $candidate;
            }
        }

        return null;
    }

    private function isClassComponent(string $name): bool
    {
        $aliases = $this->blade->getClassComponentAliases();

        if (isset($aliases[$name])) {
            return true;
        }

        if (str_contains($name, '::')) {
            return false;
        }

        $segments = array_map(
            static fn (string $part): string => Str::studly($part),
            explode('.', $name),
        );

        $className = 'App\\View\\Components\\'.implode('\\', $segments);

        return class_exists($className);
    }

    private function isRegisteredAnonymousPath(string $file): bool
    {
        $realFile = realpath($file);

        if ($realFile === false) {
            return false;
        }

        foreach ($this->blade->getAnonymousComponentPaths() as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $dir = $entry['path'] ?? null;

            if (! is_string($dir)) {
                continue;
            }

            $realDir = realpath($dir);

            if ($realDir !== false && str_starts_with($realFile, rtrim($realDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        foreach ($this->blade->getAnonymousComponentNamespaces() as $base) {
            if (! is_string($base)) {
                continue;
            }

            $realDir = realpath($base);

            if ($realDir !== false && str_starts_with($realFile, rtrim($realDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}

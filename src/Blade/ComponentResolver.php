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
final class ComponentResolver
{
    /** @var array<string, ?string> */
    private array $pathCache = [];

    /** @var array<string, array{mtime: int, pass: int, strategy: array{compile: bool, memo: bool, fold: bool, isLeaf: bool, usesThis: bool, isPure: bool, safe: list<string>, unsafe: list<string>, source: string, parsed: DirectiveParser}|null}> */
    private array $strategyCache = [];

    private int $compilePassDepth = 0;

    private int $compilePassId = 0;

    public function __construct(
        private readonly LaravelBladeCompiler $blade,
        private readonly BladeConfig $config,
    ) {}

    public function beginCompilePass(): void
    {
        if ($this->compilePassDepth === 0) {
            $this->compilePassId++;
        }

        $this->compilePassDepth++;
    }

    public function endCompilePass(): void
    {
        $this->compilePassDepth = max(0, $this->compilePassDepth - 1);
    }

    public function clearCache(): void
    {
        $this->pathCache = [];
        $this->strategyCache = [];
    }

    /**
     * Recursively check whether any nested `<x-...>` component inside `$tag`'s
     * slots uses `@aware`.
     */
    public function hasAwareDescendant(ComponentTag $tag, int $depth = 0): bool
    {
        if ($tag->selfClosing || $depth > 8) {
            return false;
        }

        $bodies = [$tag->defaultSlot];

        foreach ($tag->namedSlots as $slotData) {
            $bodies[] = $slotData['body'];
        }

        foreach ($bodies as $body) {
            if (! str_contains($body, '<x-')) {
                continue;
            }

            foreach (BladeTagParser::parseTopLevel($body) as $child) {
                $childPath = $this->resolvePath($child->name);

                if ($childPath !== null) {
                    $strategy = $this->strategyFor($childPath);

                    if ($strategy !== null && $strategy['parsed']->aware !== []) {
                        return true;
                    }

                    if ($strategy === null && is_file($childPath)) {
                        $parsed = DirectiveParser::parse((string) @file_get_contents($childPath));

                        if ($parsed->aware !== []) {
                            return true;
                        }
                    }
                }

                if ($this->hasAwareDescendant($child, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve an anonymous component tag name to an absolute `.blade.php` file,
     * or null when the component is class-based or does not exist.
     */
    public function resolvePath(string $name): ?string
    {
        if (array_key_exists($name, $this->pathCache)) {
            return $this->pathCache[$name];
        }

        return $this->pathCache[$name] = $this->resolvePathUncached($name);
    }

    private function resolvePathUncached(string $name): ?string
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
     * @return array{compile: bool, memo: bool, fold: bool, isLeaf: bool, usesThis: bool, isPure: bool, safe: list<string>, unsafe: list<string>, source: string, parsed: DirectiveParser}|null
     */
    public function strategyFor(string $path): ?array
    {
        if (
            $this->compilePassDepth > 0
            && isset($this->strategyCache[$path])
            && $this->strategyCache[$path]['pass'] === $this->compilePassId
        ) {
            return $this->strategyCache[$path]['strategy'];
        }

        $exists = is_file($path);
        $mtime = $exists ? (int) filemtime($path) : -1;

        if (isset($this->strategyCache[$path]) && $this->strategyCache[$path]['mtime'] === $mtime) {
            $this->strategyCache[$path]['pass'] = $this->compilePassId;

            return $this->strategyCache[$path]['strategy'];
        }

        if (! $exists) {
            $this->strategyCache[$path] = ['mtime' => -1, 'pass' => $this->compilePassId, 'strategy' => null];

            return null;
        }

        $source = (string) file_get_contents($path);
        $parsed = DirectiveParser::parse($source);
        $opt = $parsed->optimization;

        // Explicit exclusion always wins unless overridden by a file-level directive.
        if ($opt['compile'] === false) {
            $this->strategyCache[$path] = ['mtime' => $mtime, 'pass' => $this->compilePassId, 'strategy' => null];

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
            $this->strategyCache[$path] = ['mtime' => $mtime, 'pass' => $this->compilePassId, 'strategy' => null];

            return null;
        }

        if (! FoldSafetyChecker::isSafeToCompile($source)) {
            $this->strategyCache[$path] = ['mtime' => $mtime, 'pass' => $this->compilePassId, 'strategy' => null];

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
            $this->strategyCache[$path] = ['mtime' => $mtime, 'pass' => $this->compilePassId, 'strategy' => null];

            return null;
        }

        $shouldMemo = $opt['memo'] ?? $configuredMemo;
        $shouldFold = $opt['fold'] ?? $configuredFold;
        $isLeaf = ! str_contains($source, '<x-')
            && ! str_contains($source, '@include')
            && ! str_contains($source, 'view(')
            && ! str_contains($source, '<livewire:')
            && ! str_contains($source, '@livewire');
        $usesThis = str_contains($source, '$this')
            || str_contains($source, '@entangle')
            || str_contains($source, '@script')
            || str_contains($source, '@assets');

        $strategy = [
            'compile' => true,
            'memo' => $shouldMemo,
            'fold' => $shouldFold,
            'isLeaf' => $isLeaf,
            'usesThis' => $usesThis,
            'isPure' => FoldSafetyChecker::isSafeToFold($source) && $parsed->aware === [],
            'safe' => $opt['safe'],
            'unsafe' => $opt['unsafe'],
            'source' => $source,
            'parsed' => $parsed,
        ];

        $this->strategyCache[$path] = ['mtime' => $mtime, 'pass' => $this->compilePassId, 'strategy' => $strategy];

        return $strategy;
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

        $dirs = array_values($this->blade->getAnonymousComponentNamespaces());

        foreach ($this->blade->getAnonymousComponentPaths() as $entry) {
            if (is_array($entry) && is_string($entry['path'] ?? null)) {
                $dirs[] = $entry['path'];
            }
        }

        foreach ($dirs as $dir) {
            if (! is_string($dir)) {
                continue;
            }

            $realDir = realpath($dir);

            if ($realDir !== false && str_starts_with($realFile, rtrim($realDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}

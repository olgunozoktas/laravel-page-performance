<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Path-based optimization rules for the built-in Blade component compiler.
 *
 * The most specific path wins: an exact file rule beats a nested directory,
 * and a nested directory beats a parent directory.
 */
final class BladeConfig
{
    /** @var array<string, array{compile: bool, memo: bool, fold: bool}> */
    private array $rules = [];

    private bool $autoVendorAnonymous = false;

    private bool $minifyWhitespace = false;

    private bool $autoSafeFold = false;

    private bool $promoteStaticMemoToFold = false;

    private bool $persistentMemo = false;

    private bool $optimizeEchoes = true;

    private bool $debug = false;

    private int $revision = 0;

    /** @var array<string, string> */
    private array $normalizedCache = [];

    public function in(string $path, bool $compile = true, bool $memo = false, bool $fold = false): self
    {
        $normalized = $this->normalize($path);

        if ($normalized === '') {
            return $this;
        }

        $this->rules[$normalized] = [
            'compile' => $compile,
            'memo' => $memo,
            'fold' => $fold,
        ];
        $this->revision++;

        return $this;
    }

    /**
     * Optimize anonymous component directories registered by packages
     * (Blade::anonymousComponentPath / anonymousComponentNamespace) using
     * compiled functions unless excluded by a more specific path rule.
     */
    public function includeVendorAnonymous(bool $enabled = true): self
    {
        $this->autoVendorAnonymous = $enabled;
        $this->revision++;

        return $this;
    }

    public function includesVendorAnonymous(): bool
    {
        return $this->autoVendorAnonymous;
    }

    /**
     * Enable compile-time structural HTML whitespace compaction for optimized
     * views and components (zero runtime cost; preserves <pre>, <code>,
     * <textarea>, <script>, <style>, and inline spacing).
     */
    public function minifyWhitespace(bool $enabled = true): self
    {
        $this->minifyWhitespace = $enabled;
        $this->revision++;

        return $this;
    }

    public function shouldMinifyWhitespace(): bool
    {
        return $this->minifyWhitespace;
    }

    /**
     * Automatically treat `@props` variables that are only echoed via `{{ $prop }}`
     * (never branched on or used in PHP blocks) as pass-through safe when folding.
     */
    public function autoSafeFold(bool $enabled = true): self
    {
        $this->autoSafeFold = $enabled;
        $this->revision++;

        return $this;
    }

    public function shouldAutoSafeFold(): bool
    {
        return $this->autoSafeFold;
    }

    /**
     * Automatically promote 100%-static calls of pure `memo: true` components
     * to compile-time folding (0 ms runtime, 0 memo RAM). Enabled by default.
     */
    public function promoteStaticMemoToFold(bool $enabled = true): self
    {
        $this->promoteStaticMemoToFold = $enabled;
        $this->revision++;

        return $this;
    }

    public function shouldPromoteStaticMemoToFold(): bool
    {
        return $this->promoteStaticMemoToFold;
    }

    /**
     * Opt-in cross-request worker memoization for pure components under
     * long-lived PHP workers (Laravel Octane / FrankenPHP / Swoole).
     */
    public function persistentMemo(bool $enabled = true): self
    {
        $this->persistentMemo = $enabled;
        $this->revision++;

        return $this;
    }

    public function shouldUsePersistentMemo(): bool
    {
        return $this->persistentMemo;
    }

    /**
     * Route regular parent `.blade.php` `{{ ... }}` echoes through the fast
     * scalar escaper via Laravel's native `Blade::setEchoFormat()` hook
     * (never overrides a custom user echo format). Enabled by default.
     */
    public function optimizeEchoes(bool $enabled = true): self
    {
        $this->optimizeEchoes = $enabled;
        $this->revision++;

        return $this;
    }

    public function shouldOptimizeEchoes(): bool
    {
        return $this->optimizeEchoes;
    }

    /**
     * Return all raw configured path rules for mirroring to an external optimizer.
     *
     * @return array<string, array{compile: bool, memo: bool, fold: bool}>
     */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * Return all configured directories registered via `in()`.
     *
     * @return list<string>
     */
    public function configuredDirectories(): array
    {
        $dirs = [];

        foreach ($this->rules as $path => $rule) {
            if (($rule['compile'] || $rule['memo'] || $rule['fold']) && is_dir($path)) {
                $dirs[] = $path;
            }
        }

        return $dirs;
    }

    /**
     * Enable local/debug flame-chart component + SQL + memory tracing.
     */
    public function debug(bool $enabled = true): self
    {
        $this->debug = $enabled;
        $this->revision++;

        return $this;
    }

    public function isDebugging(): bool
    {
        return $this->debug;
    }

    public function revision(): int
    {
        return $this->revision;
    }

    public function hasRules(): bool
    {
        return $this->rules !== [] || $this->autoVendorAnonymous;
    }

    public function shouldCompile(string $file): bool
    {
        $rule = $this->match($file);

        if ($rule === null) {
            return false;
        }

        return $rule['compile'] || $rule['memo'] || $rule['fold'];
    }

    public function shouldMemoize(string $file): bool
    {
        $rule = $this->match($file);

        return $rule !== null && $rule['compile'] && $rule['memo'];
    }

    public function shouldFold(string $file): bool
    {
        $rule = $this->match($file);

        return $rule !== null && $rule['compile'] && $rule['fold'];
    }

    public function isExplicitlyExcluded(string $file): bool
    {
        $rule = $this->match($file);

        return $rule !== null && ! $rule['compile'];
    }

    public function clear(): self
    {
        $this->rules = [];
        $this->autoVendorAnonymous = false;
        $this->minifyWhitespace = false;
        $this->autoSafeFold = false;
        $this->promoteStaticMemoToFold = false;
        $this->persistentMemo = false;
        $this->optimizeEchoes = true;
        $this->debug = false;
        $this->normalizedCache = [];
        $this->revision++;

        return $this;
    }

    /**
     * @return array{compile: bool, memo: bool, fold: bool}|null
     */
    private function match(string $file): ?array
    {
        $resolvedFile = $this->normalize($file);

        if ($resolvedFile === '') {
            return null;
        }

        $bestRule = null;
        $bestDepth = -1;
        $separator = DIRECTORY_SEPARATOR;

        foreach ($this->rules as $path => $rule) {
            if ($resolvedFile === $path) {
                return $rule;
            }

            $dir = rtrim($path, $separator).$separator;

            if (! str_starts_with($resolvedFile, $dir)) {
                continue;
            }

            $depth = substr_count($dir, $separator);

            if ($depth >= $bestDepth) {
                $bestDepth = $depth;
                $bestRule = $rule;
            }
        }

        return $bestRule;
    }

    private function normalize(string $path): string
    {
        if ($path === '') {
            return '';
        }

        if (isset($this->normalizedCache[$path])) {
            return $this->normalizedCache[$path];
        }

        $real = realpath($path);

        return $this->normalizedCache[$path] = ($real !== false ? $real : rtrim($path, DIRECTORY_SEPARATOR));
    }
}

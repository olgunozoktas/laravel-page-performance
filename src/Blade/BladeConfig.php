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

        return $this;
    }

    public function includesVendorAnonymous(): bool
    {
        return $this->autoVendorAnonymous;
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

        $real = realpath($path);

        return $real !== false ? $real : rtrim($path, DIRECTORY_SEPARATOR);
    }
}

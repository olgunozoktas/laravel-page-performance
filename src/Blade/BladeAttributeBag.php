<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Arr;
use Illuminate\View\AppendableAttributeValue;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\ComponentAttributeBag;

/**
 * Collection-free, fold-placeholder-aware replacement for Laravel's
 * ComponentAttributeBag.
 *
 * Eliminates the 4 Illuminate\Support\Collection allocations per `merge()`,
 * `class()`, `style()`, `filter()`, and `whereStartsWith()` call, while also
 * emitting `[PERF_ATTR:placeholder:key]` markers during compile-time dynamic
 * folding and matching `wire:*` / `x-data` boolean attribute semantics.
 */
final class BladeAttributeBag extends ComponentAttributeBag
{
    /**
     * @param  array<array-key, mixed>  $attributes
     */
    public function __construct(array $attributes = [])
    {
        $this->attributes = $attributes;
    }

    /**
     * @param  array<string, mixed>  $attributeDefaults
     * @param  bool  $escape
     */
    public function merge(array $attributeDefaults = [], $escape = true): static
    {
        // Fast-path for the dominant `merge(['class' => '...'])` pattern (zero intermediate arrays).
        if (
            count($attributeDefaults) === 1
            && isset($attributeDefaults['class'])
            && is_string($attributeDefaults['class'])
            && (! isset($this->attributes['class']) || is_string($this->attributes['class']))
        ) {
            $defaultClass = $attributeDefaults['class'];

            if ($escape && strpbrk($defaultClass, '&"\'<>') !== false) {
                $defaultClass = htmlspecialchars($defaultClass, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
            }

            $existing = isset($this->attributes['class']) && is_string($this->attributes['class'])
                ? $this->attributes['class']
                : '';
            $merged = $defaultClass === ''
                ? $existing
                : ($existing === '' || $existing === $defaultClass ? $defaultClass : $defaultClass.' '.$existing);

            return new self(['class' => $merged] + $this->attributes);
        }

        if ($this->attributes === []) {
            if ($attributeDefaults === []) {
                return new self([]);
            }

            foreach ($attributeDefaults as $key => $value) {
                if ($value instanceof AppendableAttributeValue) {
                    $attributeDefaults[$key] = $this->resolveAppendableAttributeDefault($attributeDefaults, $key, $escape);
                } elseif ($escape) {
                    if (is_string($value)) {
                        $attributeDefaults[$key] = strpbrk($value, '&"\'<>') === false
                            ? $value
                            : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
                    } elseif ($this->shouldEscapeAttributeValue($escape, $value)) {
                        if (is_int($value) || is_float($value) || $value instanceof \BackedEnum) {
                            $attributeDefaults[$key] = e($value);
                        } elseif ($value instanceof \Stringable) {
                            $attributeDefaults[$key] = e((string) $value);
                        }
                    }
                }
            }

            return new self($attributeDefaults);
        }

        $result = $attributeDefaults;

        foreach ($result as $key => $value) {
            if ($value instanceof AppendableAttributeValue) {
                $result[$key] = $this->resolveAppendableAttributeDefault($result, $key, $escape);
            } elseif ($escape) {
                if (is_string($value)) {
                    $result[$key] = strpbrk($value, '&"\'<>') === false
                        ? $value
                        : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
                } elseif ($this->shouldEscapeAttributeValue($escape, $value)) {
                    if (is_int($value) || is_float($value) || $value instanceof \BackedEnum) {
                        $result[$key] = e($value);
                    } elseif ($value instanceof \Stringable) {
                        $result[$key] = e((string) $value);
                    }
                }
            }
        }

        $nonAppendable = [];

        foreach ($this->attributes as $key => $value) {
            $isAppendable = $key === 'class'
                || $key === 'style'
                || (isset($attributeDefaults[$key]) && $attributeDefaults[$key] instanceof AppendableAttributeValue);

            if (! $isAppendable) {
                $nonAppendable[$key] = $value;

                continue;
            }

            $defaultsValue = $result[$key] ?? '';
            $valueStr = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
            $defaultsStr = is_scalar($defaultsValue) || $defaultsValue instanceof \Stringable ? (string) $defaultsValue : '';

            if ($key === 'style') {
                if ($valueStr !== '') {
                    $valueStr = rtrim($valueStr, ';').';';
                }

                if ($defaultsStr !== '') {
                    $defaultsStr = rtrim($defaultsStr, ';').';';
                }
            }

            if ($defaultsStr === '') {
                $result[$key] = $valueStr;
            } elseif ($valueStr === '' || $valueStr === $defaultsStr) {
                $result[$key] = $defaultsStr;
            } else {
                $result[$key] = $defaultsStr.' '.$valueStr;
            }
        }

        foreach ($nonAppendable as $key => $value) {
            $result[$key] = $value;
        }

        return new self($result);
    }

    /**
     * @param  mixed  $classList
     */
    public function class($classList): static
    {
        return $this->merge(['class' => self::toCssClasses(Arr::wrap($classList))]);
    }

    /**
     * @param  mixed  $styleList
     */
    public function style($styleList): static
    {
        return $this->merge(['style' => self::toCssStyles(Arr::wrap($styleList))]);
    }

    /**
     * @param  callable  $callback
     */
    public function filter($callback): static
    {
        $filtered = [];

        foreach ($this->attributes as $key => $value) {
            if ($callback($value, $key)) {
                $filtered[$key] = $value;
            }
        }

        return new self($filtered);
    }

    /**
     * @param  string|string[]  $needles
     */
    public function whereStartsWith($needles): static
    {
        $needles = (array) $needles;
        $filtered = [];

        foreach ($this->attributes as $key => $value) {
            foreach ($needles as $needle) {
                if ($needle !== '' && strncmp((string) $key, $needle, strlen($needle)) === 0) {
                    $filtered[$key] = $value;

                    break;
                }
            }
        }

        return new self($filtered);
    }

    /**
     * @param  string|string[]  $needles
     */
    public function whereDoesntStartWith($needles): static
    {
        $needles = (array) $needles;
        $filtered = [];

        foreach ($this->attributes as $key => $value) {
            $matched = false;

            foreach ($needles as $needle) {
                if ($needle !== '' && strncmp((string) $key, $needle, strlen($needle)) === 0) {
                    $matched = true;

                    break;
                }
            }

            if (! $matched) {
                $filtered[$key] = $value;
            }
        }

        return new self($filtered);
    }

    public function __toString(): string
    {
        return self::renderRaw($this->attributes);
    }

    /**
     * Render a raw attribute array directly to an HTML attribute string without
     * allocating a `BladeAttributeBag` instance.
     *
     * @param  array<array-key, mixed>  $attributes
     */
    public static function renderRaw(array $attributes): string
    {
        $out = '';

        foreach ($attributes as $key => $value) {
            if ($value === false || $value === null) {
                continue;
            }

            $keyStr = (string) $key;

            if ($value === true) {
                $value = ($keyStr === 'x-data' || str_starts_with($keyStr, 'wire:')) ? '' : $keyStr;
            }

            if (is_string($value) && str_starts_with($value, '__PERF_FOLD_') && FoldPlaceholderEngine::isPlaceholder($value)) {
                $out .= ($out === '' ? '' : ' ').'[PERF_ATTR:'.$value.':'.$keyStr.']';

                continue;
            }

            $str = is_string($value) ? $value : (is_scalar($value) || $value instanceof \Stringable ? (string) $value : '');
            $trimmed = trim($str);
            $escaped = str_contains($trimmed, '"') ? str_replace('"', '\\"', $trimmed) : $trimmed;
            $out .= ($out === '' ? '' : ' ').$keyStr.'="'.$escaped.'"';
        }

        return $out;
    }

    /**
     * Render `$attributes->merge(['class' => $defaultClass])` directly to an HTML
     * attribute string with zero `BladeAttributeBag` object allocations and exact
     * Laravel key ordering (`class` emitted first).
     *
     * @param  array<array-key, mixed>  $attributes
     */
    public static function renderWithClass(array $attributes, string $defaultClass): string
    {
        if (strpbrk($defaultClass, '&"\'<>') !== false) {
            $defaultClass = htmlspecialchars($defaultClass, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
        }

        $rawExisting = $attributes['class'] ?? '';
        $existing = is_string($rawExisting)
            ? $rawExisting
            : (is_scalar($rawExisting) || $rawExisting instanceof \Stringable ? (string) $rawExisting : '');
        $mergedClass = $defaultClass === ''
            ? $existing
            : ($existing === '' || $existing === $defaultClass ? $defaultClass : $defaultClass.' '.$existing);
        $trimmedClass = trim($mergedClass);
        $escapedClass = str_contains($trimmedClass, '"') ? str_replace('"', '\\"', $trimmedClass) : $trimmedClass;
        $out = 'class="'.$escapedClass.'"';

        foreach ($attributes as $key => $value) {
            if ($key === 'class' || $value === false || $value === null) {
                continue;
            }

            $keyStr = (string) $key;

            if ($value === true) {
                $value = ($keyStr === 'x-data' || str_starts_with($keyStr, 'wire:')) ? '' : $keyStr;
            }

            if (is_string($value) && str_starts_with($value, '__PERF_FOLD_') && FoldPlaceholderEngine::isPlaceholder($value)) {
                $out .= ' [PERF_ATTR:'.$value.':'.$keyStr.']';

                continue;
            }

            $str = is_string($value) ? $value : (is_scalar($value) || $value instanceof \Stringable ? (string) $value : '');
            $trimmed = trim($str);
            $escaped = str_contains($trimmed, '"') ? str_replace('"', '\\"', $trimmed) : $trimmed;
            $out .= ' '.$keyStr.'="'.$escaped.'"';
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $classList
     */
    private static function toCssClasses(array $classList): string
    {
        $classes = [];

        foreach ($classList as $class => $constraint) {
            if (is_numeric($class)) {
                $classes[] = is_scalar($constraint) || $constraint instanceof \Stringable ? (string) $constraint : '';
            } elseif ($constraint) {
                $classes[] = (string) $class;
            }
        }

        return implode(' ', $classes);
    }

    /**
     * @param  array<array-key, mixed>  $styleList
     */
    private static function toCssStyles(array $styleList): string
    {
        $styles = [];

        foreach ($styleList as $style => $constraint) {
            if (is_numeric($style)) {
                $str = is_scalar($constraint) || $constraint instanceof \Stringable ? (string) $constraint : '';
                $styles[] = rtrim($str, ';').';';
            } elseif ($constraint) {
                $styles[] = rtrim((string) $style, ';').';';
            }
        }

        return implode(' ', $styles);
    }

    /**
     * Merge an attribute bag forwarded via `:attributes="$attributes"` with the
     * component's own attributes (properly merging `class` and `style`).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function mergeForwarded(array $attributes, bool $folding = false): array
    {
        if (! array_key_exists('attributes', $attributes)) {
            return $attributes;
        }

        $parent = $attributes['attributes'];

        if (! $parent instanceof ComponentAttributeBag) {
            $attributes['attributes'] = $folding
                ? BladeRuntime::sanitizeFoldedAttribute($parent)
                : LaravelBladeCompiler::sanitizeComponentAttribute($parent);

            return $attributes;
        }

        unset($attributes['attributes']);

        /** @var array<string, mixed> $parentAttrs */
        $parentAttrs = $parent->getAttributes();

        if ($attributes === [] && ! array_key_exists('class', $parentAttrs) && ! array_key_exists('style', $parentAttrs)) {
            return $parentAttrs;
        }

        /** @var array<string, mixed> $merged */
        $merged = (new self($parentAttrs))->merge($attributes, false)->getAttributes();

        return $merged;
    }
}

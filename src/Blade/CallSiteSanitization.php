<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Str;

/**
 * Moves the bound-attribute sanitization of a compiled component call from the
 * component function to the call site.
 *
 * The component function sanitizes each `$__boundKeys` entry that is not a
 * `@props` key (or its kebab-case form) with a runtime loop. When the compiler
 * knows the props, the call site can wrap exactly those values in
 * `sanitizeComponentAttribute()` and pass no `$__boundKeys`, so the loop never
 * runs. The result is byte-equal; measured on 2026-12-03 it saves 57–72 ns per
 * call (3.7–6.5%).
 *
 * It keeps the general path (returns null) when the component has no `@props`
 * (its raw attributes also become variables), when its source does not read
 * `$attributes`, and for a call that forwards `:attributes`, spreads
 * `{{ $attributes }}` or repeats a key (merged `class` / `style`).
 */
final readonly class CallSiteSanitization
{
    /**
     * @return string|null the call's attribute array PHP, or null for the general path
     */
    public static function attributesPhp(ComponentTag $tag, DirectiveParser $parsed, string $source): ?string
    {
        if ($parsed->props === [] || ! str_contains($source, '$attributes')) {
            return null;
        }

        $seen = [];

        foreach ($tag->attributes as $attr) {
            if ($attr['rawAttr'] || $attr['name'] === 'attributes' || isset($seen[$attr['name']])) {
                return null;
            }

            $seen[$attr['name']] = true;
        }

        $propKeys = [];

        foreach (array_keys($parsed->props) as $name) {
            $propKeys[$name] = true;
            $propKeys[Str::kebab($name)] = true;
        }

        return AttributePhpEmitter::compile($tag->attributes, escapeBound: true, rawKeys: $propKeys);
    }
}

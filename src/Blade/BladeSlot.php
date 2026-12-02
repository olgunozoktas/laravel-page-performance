<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\View\ComponentSlot;

/**
 * Drop-in `ComponentSlot` subclass that skips allocating an empty
 * `ComponentAttributeBag` during construction unless `$slot->attributes`
 * is actually accessed.
 */
final class BladeSlot extends ComponentSlot
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(string $contents = '', array $attributes = [])
    {
        $this->contents = $contents;

        if ($attributes === []) {
            unset($this->attributes);
        } else {
            $this->attributes = new BladeAttributeBag($attributes);
        }
    }

    public function __get(string $name): mixed
    {
        if ($name === 'attributes') {
            return $this->attributes = new BladeAttributeBag;
        }

        return null;
    }

    public function __isset(string $name): bool
    {
        return $name === 'attributes';
    }
}

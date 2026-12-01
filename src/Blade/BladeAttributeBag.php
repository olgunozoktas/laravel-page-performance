<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\View\ComponentAttributeBag;

/**
 * Lightweight attribute bag for compiled Blade components.
 *
 * Extends Laravel's ComponentAttributeBag so every Blade helper (`merge()`,
 * `class()`, `except()`, `only()`, `wire()`, `has()`) keeps full parity.
 */
final class BladeAttributeBag extends ComponentAttributeBag
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(array $attributes = [])
    {
        $this->attributes = $attributes;
    }
}

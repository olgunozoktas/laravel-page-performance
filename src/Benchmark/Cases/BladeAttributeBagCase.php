<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Blade\BladeAttributeBag;

/**
 * Benchmarks collection-free {@see BladeAttributeBag} merge, class, and filter
 * hot paths across repeated attribute manipulations.
 */
final class BladeAttributeBagCase extends AbstractBenchmarkCase
{
    public function id(): string
    {
        return 'blade.attribute-bag-merge';
    }

    public function suite(): string
    {
        return 'blade';
    }

    public function label(): string
    {
        return 'BladeAttributeBag merge + class + whereStartsWith';
    }

    public function defaultIterations(): int
    {
        return 10_000;
    }

    public function runOnce(int $iterations): string
    {
        $bytes = 0;
        $last = '';

        for ($i = 0; $i < $iterations; $i++) {
            $bag = new BladeAttributeBag([
                'class' => 'px-4 py-2',
                'data-id' => (string) $i,
                'wire:click' => 'select',
                'type' => 'submit',
            ]);

            $merged = $bag->merge([
                'type' => 'button',
                'class' => 'btn btn-primary',
                'data-role' => 'action',
            ])->class(['is-active' => ($i % 2) === 0]);

            $wire = $merged->whereStartsWith('wire:');
            $last = (string) $merged.'|'.(string) $wire;
            $bytes += strlen($last);
        }

        return $bytes.':'.$last;
    }
}

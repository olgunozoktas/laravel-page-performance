<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Audit\CodeAuditor;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;

/**
 * Benchmarks pure-PHP {@see CodeAuditor::scanSource()} across synthetic Blade,
 * Livewire, and Alpine templates.
 */
final class CodeAuditorCase extends AbstractBenchmarkCase
{
    /** @var array<string, string> */
    private array $sources = [];

    private CodeAuditor $auditor;

    public function __construct()
    {
        $this->auditor = new CodeAuditor;
    }

    public function id(): string
    {
        return 'audit.code-auditor';
    }

    public function suite(): string
    {
        return 'audit';
    }

    public function label(): string
    {
        return 'CodeAuditor::scanSource() (Blade + Livewire + Alpine)';
    }

    public function defaultIterations(): int
    {
        return 100;
    }

    public function prepare(int $iterations): void
    {
        $this->sources = [
            'resources/views/catalog.blade.php' => <<<'BLADE'
<!doctype html>
<html lang="en">
<head>
    <script src="/legacy.js"></script>
    <link rel="preload" as="font" href="/fonts/sans.woff2">
</head>
<body>
    @foreach($items as $item)
        <livewire:product-card :item="$item" />
        <input wire:model.live="search" />
        <svg viewBox="0 0 24 24"><path d="M5 12h14"/></svg>
    @endforeach
    <div x-on:scroll.window="handleScroll()"></div>
</body>
</html>
BLADE,
            'app/Livewire/ProductGrid.php' => <<<'PHP'
<?php
namespace App\Livewire;
use App\Models\Product;
use Livewire\Component;
class ProductGrid extends Component
{
    public Product $featured;
    public function render()
    {
        $items = Product::all();
        return view('livewire.product-grid', compact('items'));
    }
}
PHP,
            'resources/views/components/badge.blade.php' => <<<'BLADE'
@props(['label' => 'New'])
<span {{ $attributes->merge(['class' => 'badge']) }}>{{ $label }}</span>
BLADE,
        ];
    }

    public function runOnce(int $iterations): string
    {
        $total = 0;
        $rules = [];

        for ($i = 0; $i < $iterations; $i++) {
            $rules = [];

            foreach ($this->sources as $path => $source) {
                foreach ($this->auditor->scanSource($path, $source) as $finding) {
                    $total++;
                    $rules[] = $finding->rule;
                }
            }
        }

        return $total.':'.implode(',', $rules);
    }
}

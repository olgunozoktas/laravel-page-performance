<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Html\SvgSpriteDeduplicator;

/**
 * Benchmarks single-pass linear inline `<svg>` sprite deduplication on an
 * icon-heavy HTML response (200 repeated icons).
 */
final class SvgSpriteDeduplicatorCase extends AbstractBenchmarkCase
{
    private string $html = '';

    public function id(): string
    {
        return 'html.svg-sprite-dedup';
    }

    public function suite(): string
    {
        return 'html';
    }

    public function label(): string
    {
        return 'SvgSpriteDeduplicator (200 repeated inline SVGs)';
    }

    public function defaultIterations(): int
    {
        return 20;
    }

    public function prepare(int $iterations): void
    {
        $icons = [
            '<svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/><circle cx="12" cy="12" r="9"/></svg>',
            '<svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/><rect x="3" y="3" width="18" height="18" rx="2"/></svg>',
            '<svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>',
            '<svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6 6 0 10-12 0v3.159"/></svg>',
        ];

        $rows = [];

        for ($i = 0; $i < 200; $i++) {
            $rows[] = '<div class="row">'.$icons[$i % count($icons)].'<span>Row '.$i.'</span></div>';
        }

        $this->html = '<!doctype html><html lang="en"><body>'.implode('', $rows).'</body></html>';
    }

    public function runOnce(int $iterations): string
    {
        $out = '';

        for ($i = 0; $i < $iterations; $i++) {
            $out = SvgSpriteDeduplicator::deduplicate($this->html)['html'];
        }

        return $out;
    }
}

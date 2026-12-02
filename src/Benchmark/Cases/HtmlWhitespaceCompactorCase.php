<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Blade\BladeWhitespaceCompactor;

/**
 * Benchmarks compile-time structural HTML compaction on a realistic 50-card grid
 * containing protected `<pre>`, `<code>`, and `<textarea>` blocks.
 */
final class HtmlWhitespaceCompactorCase extends AbstractBenchmarkCase
{
    private string $document = '';

    public function id(): string
    {
        return 'html.whitespace-compactor';
    }

    public function suite(): string
    {
        return 'html';
    }

    public function label(): string
    {
        return 'BladeWhitespaceCompactor (50-card grid + protected tags)';
    }

    public function defaultIterations(): int
    {
        return 100;
    }

    public function prepare(int $iterations): void
    {
        $card = <<<'HTML'
            <article class="rounded-lg border p-4 shadow-sm">
                <header class="flex items-center justify-between">
                    <h2 class="text-base font-semibold">Listing Title</h2>
                    <span class="badge">Active</span>
                </header>
                <p class="mt-2 text-sm text-slate-600">
                    Description text with   internal   spaces.
                </p>
                <pre>  keep   indentation  </pre>
            </article>

HTML;

        $this->document = "<!doctype html>\n<html lang=\"en\">\n<body>\n<main>\n"
            .str_repeat($card, 50)
            ."</main>\n</body>\n</html>\n";
    }

    public function runOnce(int $iterations): string
    {
        $out = '';

        for ($i = 0; $i < $iterations; $i++) {
            $out = BladeWhitespaceCompactor::compact($this->document);
        }

        return $out;
    }
}

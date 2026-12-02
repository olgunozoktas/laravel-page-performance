<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;

/**
 * Benchmarks deterministic SEO, Core Web Vitals, and DOM/Alpine HTML auditing
 * on a realistic ~90 KB document.
 */
final class HtmlAuditorCase extends AbstractBenchmarkCase
{
    private string $html = '';

    public function id(): string
    {
        return 'html.auditor';
    }

    public function suite(): string
    {
        return 'html';
    }

    public function label(): string
    {
        return 'HtmlAuditor::audit() (90 KB rich HTML document)';
    }

    public function defaultIterations(): int
    {
        return 20;
    }

    public function prepare(int $iterations): void
    {
        $head = '<head><meta charset="utf-8"><title>Catalog Directory</title>'
            .'<meta name="description" content="Directory of curated items.">'
            .'<link rel="canonical" href="https://example.test/catalog">'
            .'<link rel="preload" as="font" href="/fonts/inter.woff2" crossorigin>'
            .'<script src="/assets/app.js" defer></script></head>';

        $cards = [];

        for ($i = 0; $i < 220; $i++) {
            $cards[] = '<article class="card" x-data="{open:false,id:'.$i.'}">'
                .'<img src="/img/'.$i.'.webp" alt="Item '.$i.'" width="320" height="180" loading="lazy">'
                .'<h2>Item #'.$i.'</h2>'
                .'<p>Summary paragraph for catalog listing number '.$i.' with descriptive text.</p>'
                .'<svg viewBox="0 0 24 24" width="16" height="16"><path d="M5 12h14"/></svg>'
                .'</article>';
        }

        $this->html = '<!doctype html><html lang="en">'.$head.'<body><h1>Catalog</h1>'.implode('', $cards).'</body></html>';
    }

    public function runOnce(int $iterations): string
    {
        $last = '';

        for ($i = 0; $i < $iterations; $i++) {
            $result = HtmlAuditor::audit($this->html);
            $last = $result->domNodes.':'.$result->alpineDataBytes.':'.implode(',', array_map(
                static fn ($f): string => $f->label,
                $result->findings,
            ));
        }

        return $last;
    }
}

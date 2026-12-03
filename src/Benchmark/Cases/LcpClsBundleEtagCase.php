<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Olgun\PagePerformance\Audit\Html\HtmlAuditContext;
use Olgun\PagePerformance\Audit\Html\LcpAndClsExtendedCheck;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Http\Middleware\AddPerformanceHints;
use Olgun\PagePerformance\Http\Middleware\AddWeakEtag;

/**
 * Benchmarks extended Core Web Vitals HTML auditing, automatic LCP Early Hints
 * extraction, and Weak ETag/304 middleware hashing.
 */
final class LcpClsBundleEtagCase extends AbstractBenchmarkCase
{
    private string $sampleHtml = '';

    public function id(): string
    {
        return 'html.cwv-early-hints-etag';
    }

    public function suite(): string
    {
        return 'html';
    }

    public function label(): string
    {
        return 'Extended CWV check + Auto LCP Early Hints + Weak ETag';
    }

    public function defaultIterations(): int
    {
        return 1_000;
    }

    public function prepare(int $iterations): void
    {
        $this->sampleHtml = '<!doctype html><html lang="en"><head>'
            .'<title>Storefront</title>'
            .'<link rel="stylesheet" href="/build/assets/app.css">'
            .'<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600">'
            .'<style>@import url("/legacy.css");</style>'
            .'</head><body>'
            .'<img src="/images/hero.webp" fetchpriority="high" loading="lazy" width="1200" height="630" alt="Hero">'
            .'<iframe src="https://example.test/embed"></iframe>'
            .str_repeat('<section class="card"><p>Fast Laravel rendering</p></section>', 30)
            .'</body></html>';
    }

    public function runOnce(int $iterations): string
    {
        $check = new LcpAndClsExtendedCheck;
        $etagMw = new AddWeakEtag;
        $req = Request::create('/storefront', 'GET');
        $found = 0;

        for ($i = 0; $i < $iterations; $i++) {
            $ctx = new HtmlAuditContext($this->sampleHtml);
            $found = count($check->check($ctx));
            $hints = AddPerformanceHints::extractEarlyHints($this->sampleHtml);
            $resp = $etagMw->handle($req, fn (): Response => new Response($this->sampleHtml, 200));
            $found += count($hints) + ($resp->headers->has('ETag') ? 1 : 0);
        }

        return 'score='.$found;
    }
}

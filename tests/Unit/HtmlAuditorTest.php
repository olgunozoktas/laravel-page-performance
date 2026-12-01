<?php

declare(strict_types=1);

use Olgun\PagePerformance\Audit\HtmlAuditor;

function validHtmlDocument(string $headExtra = '', string $bodyExtra = ''): string
{
    return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Fast Page</title>
    <meta name="description" content="A fast, SEO-ready page.">
    <link rel="canonical" href="https://example.test/fast">
    <link rel="preload" href="/fonts/inter.woff2" as="font" type="font/woff2" crossorigin>
    <script defer src="/build/app.js"></script>
    {$headExtra}
</head>
<body>
    <h1>Welcome</h1>
    <img src="/hero.webp" alt="Hero banner" width="1200" height="600" fetchpriority="high">
    <img src="/footer.webp" alt="" width="100" height="40" loading="lazy">
    {$bodyExtra}
</body>
</html>
HTML;
}

it('stays completely quiet on a clean SEO and Core Web Vitals HTML page', function (): void {
    $result = HtmlAuditor::audit(validHtmlDocument());

    expect($result->isHtmlDocument)->toBeTrue()
        ->and($result->defects())->toBeEmpty()
        ->and($result->characteristics())->toBeEmpty();
});

it('ignores non-HTML responses such as plain text and JSON', function (): void {
    expect(HtmlAuditor::audit('ok')->isHtmlDocument)->toBeFalse()
        ->and(HtmlAuditor::audit('{"ok":true}')->findings)->toBeEmpty();
});

it('detects SEO defects: missing lang, title, meta description, h1, multiple h1, missing alt', function (): void {
    $bad = '<html><head><title></title></head><body><img src="/a.jpg" width="10" height="10"></body></html>';
    $labels = HtmlAuditor::audit($bad)->defectLabels();

    expect($labels)->toContain('missing-html-lang')
        ->and($labels)->toContain('missing-title')
        ->and($labels)->toContain('missing-meta-description')
        ->and($labels)->toContain('missing-h1')
        ->and($labels)->toContain('image-missing-alt');

    $multiH1 = HtmlAuditor::audit(validHtmlDocument('', '<h1>Second</h1>'))->defectLabels();
    expect($multiH1)->toContain('multiple-h1');
});

it('detects Core Web Vitals defects: render-blocking script, font preload without crossorigin, CLS images, LCP lazy conflict, excess high priority, duplicate Alpine', function (): void {
    $badHead = '<script src="/blocking.js"></script>'
        .'<link rel="preload" href="/fonts/bad.woff2" as="font">'
        .'<script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.17.5/dist/cdn.min.js"></script>';

    $badBody = '<div wire:snapshot="{}"></div>'
        .'<img src="/bad-lcp.webp" alt="x" fetchpriority="high" loading="lazy">'
        .'<img src="/p2.webp" alt="y" width="100" height="100" fetchpriority="high">'
        .'<img src="/p3.webp" alt="z" width="100" height="100" fetchpriority="high">';

    $labels = HtmlAuditor::audit(validHtmlDocument($badHead, $badBody))->defectLabels();

    expect($labels)->toContain('render-blocking-script')
        ->and($labels)->toContain('font-preload-no-crossorigin')
        ->and($labels)->toContain('image-missing-dimensions')
        ->and($labels)->toContain('lcp-lazy-conflict')
        ->and($labels)->toContain('excess-high-priority')
        ->and($labels)->toContain('duplicate-alpine');
});

it('reports large DOM, heavy inline x-data, and missing canonical as characteristics, not defects', function (): void {
    $bigDom = str_repeat('<span>x</span>', 1_600);
    $heavyXData = '<div x-data="'.str_repeat('a', 5_000).'"></div>';

    $html = str_replace('<link rel="canonical" href="https://example.test/fast">', '', validHtmlDocument('', $bigDom.$heavyXData));
    $result = HtmlAuditor::audit($html);

    expect($result->defects())->toBeEmpty()
        ->and($result->characteristicLabels())->toContain('missing-canonical')
        ->and($result->characteristicLabels())->toContain('large-dom')
        ->and($result->characteristicLabels())->toContain('alpine-data-heavy');
});

it('honours per-check html_checks disable overrides', function (): void {
    $bad = '<html><head><title>Only Title</title></head><body><h1>Hi</h1></body></html>';

    $result = HtmlAuditor::audit($bad, [
        'missing-html-lang' => false,
        'missing-meta-description' => false,
        'missing-canonical' => false,
    ]);

    expect($result->defects())->toBeEmpty()
        ->and($result->characteristics())->toBeEmpty();
});

it('reports inline SVG bloat and heavy inline JS as characteristics while ignoring JSON script blocks', function (): void {
    $svgs = str_repeat('<svg viewBox="0 0 24 24"><path d="'.str_repeat('M0 0 ', 80).'"></path></svg>', 55);
    $heavyJs = '<script>'.str_repeat('var x = 1;', 3_500).'</script>';
    $heavyJson = '<script type="application/ld+json">'.str_repeat('{"a":1},', 6_000).'</script>';

    $bloated = HtmlAuditor::audit(validHtmlDocument('', $svgs.$heavyJs));
    expect($bloated->defects())->toBeEmpty()
        ->and($bloated->characteristicLabels())->toContain('inline-svg-bloat')
        ->and($bloated->characteristicLabels())->toContain('inline-script-heavy');

    $jsonOnly = HtmlAuditor::audit(validHtmlDocument('', $heavyJson));
    expect($jsonOnly->characteristicLabels())->not->toContain('inline-script-heavy');
});

<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Olgun\PagePerformance\Audit\BundleBudgetAnalyzer;
use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Http\Middleware\AddPerformanceHints;
use Olgun\PagePerformance\Http\Middleware\AddWeakEtag;
use Olgun\PagePerformance\Vitals\WebVitalsController;
use Olgun\PagePerformance\Vitals\WebVitalsScript;
use Olgun\PagePerformance\Vitals\WebVitalsStore;

afterEach(function (): void {
    AddPerformanceHints::flushState();
    config()->set('page-performance.auto_early_hints', false);
    config()->set('page-performance.vitals.enabled', false);
});

it('detects extended LCP, CLS, font-display, iframe, @import, stylesheet, and preconnect issues in HtmlAuditor', function (): void {
    $badHtml = '<!doctype html><html lang="en"><head>'
        .'<title>Bad Page</title><meta name="description" content="Desc">'
        .'<link rel="stylesheet" href="/a.css">'
        .'<link rel="stylesheet" href="/b.css">'
        .'<link rel="stylesheet" href="/c.css">'
        .'<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700">'
        .'<style>@import url("/legacy.css");</style>'
        .'</head><body><h1>Hero</h1>'
        .'<img src="/hero.jpg" width="1200" height="600" alt="Hero" loading="lazy">'
        .'<iframe src="https://example.test/embed"></iframe>'
        .'</body></html>';

    $audit = HtmlAuditor::audit($badHtml);
    expect($audit->defectLabels())->toContain(
        'first-image-lazy',
        'font-display-missing',
        'iframe-missing-dimensions',
        'css-import-blocking',
    )->and($audit->characteristicLabels())->toContain(
        'render-blocking-stylesheet',
        'third-party-missing-preconnect',
    );

    $cleanHtml = '<!doctype html><html lang="en"><head>'
        .'<title>Clean</title><meta name="description" content="Desc">'
        .'<link rel="preconnect" href="https://fonts.googleapis.com">'
        .'<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter&display=swap">'
        .'</head><body><h1>Hero</h1>'
        .'<img src="/hero.webp" width="1200" height="600" alt="Hero" fetchpriority="high">'
        .'<img src="/below.webp" width="400" height="300" alt="Below" loading="lazy">'
        .'<iframe src="https://example.test/embed" width="600" height="400" loading="lazy"></iframe>'
        .'</body></html>';

    $cleanAudit = HtmlAuditor::audit($cleanHtml);
    expect($cleanAudit->defectLabels())->toBe([])
        ->and($cleanAudit->characteristicLabels())->not->toContain('render-blocking-stylesheet', 'third-party-missing-preconnect');
});

it('measures Vite/public JS and CSS bundles, detects exposed sourcemaps, and blocks path traversal', function (): void {
    $pub = sys_get_temp_dir().'/perf-bundles-'.uniqid();
    mkdir($pub.'/build/assets', 0755, true);

    // High-entropy JS payload > 2 KB gzip so tight budget triggers deterministically.
    $jsBody = 'window.__app = "'.bin2hex(random_bytes(3_000)).'";';
    $cssBody = '.hero { color: #111; } /* '.bin2hex(random_bytes(1_500)).' */';
    file_put_contents($pub.'/build/assets/app.js', $jsBody);
    file_put_contents($pub.'/build/assets/app.js.map', '{"version":3}');
    file_put_contents($pub.'/build/assets/app.css', $cssBody);
    file_put_contents($pub.'/build/manifest.json', json_encode([
        'resources/js/app.js' => ['file' => 'assets/app.js', 'css' => ['assets/app.css']],
    ], JSON_THROW_ON_ERROR));

    $secretFile = dirname($pub).'/perf-outside-secret.js';
    file_put_contents($secretFile, 'console.log("secret");');

    $html = '<head><link rel="stylesheet" href="/build/assets/app.css"><script src="/build/assets/app.js" defer></script><script src="/../perf-outside-secret.js"></script></head>';
    $res = BundleBudgetAnalyzer::analyzeHtml($html, $pub, maxJsGzipBytes: 1_024, maxJsRawBytes: 2_048, maxCssGzipBytes: 512);

    expect($res['js_files'])->toBe(1)
        ->and($res['css_files'])->toBe(1)
        ->and($res['exposed_sourcemaps'])->toBe(['/build/assets/app.js.map'])
        ->and($res['flags'])->toContain('js-bundle-heavy', 'css-bundle-heavy', 'sourcemap-exposed');

    $manifest = BundleBudgetAnalyzer::analyzeViteManifest($pub);
    expect($manifest['manifest_found'])->toBeTrue()
        ->and($manifest['entry_count'])->toBe(1)
        ->and($manifest['js_raw_bytes'])->toBe(strlen($jsBody))
        ->and($manifest['css_raw_bytes'])->toBe(strlen($cssBody));

    @unlink($secretFile);
    @unlink($pub.'/build/assets/app.js');
    @unlink($pub.'/build/assets/app.js.map');
    @unlink($pub.'/build/assets/app.css');
    @unlink($pub.'/build/manifest.json');
});

it('emits automatic LCP Early Hints Link headers safely and returns 304 Not Modified via AddWeakEtag', function (): void {
    config()->set('page-performance.auto_early_hints', true);

    $html = '<!doctype html><html><head>'
        .'<link rel="stylesheet" href="/build/app.css">'
        .'<link rel="preload" as="font" href="/fonts/inter.woff2" crossorigin>'
        .'</head><body>'
        .'<img src="/bad'."\r\n".'X-Injected: 1" fetchpriority="high" alt="Bad">'
        .'<img src="/img/hero.webp" fetchpriority="high" alt="Hero">'
        .'</body></html>';

    $hintsMw = new AddPerformanceHints;
    $req = Request::create('/landing', 'GET');
    $resp = $hintsMw->handle($req, static fn (): Response => new Response($html, 200));

    $link = (string) $resp->headers->get('Link');
    expect($link)->toContain('</img/hero.webp>; rel=preload; as=image; fetchpriority=high')
        ->and($link)->toContain('</build/app.css>; rel=preload; as=style')
        ->and($link)->toContain('</fonts/inter.woff2>; rel=preload; as=font; crossorigin')
        ->and($link)->not->toContain('X-Injected');

    $etagMw = new AddWeakEtag;
    $first = $etagMw->handle(Request::create('/landing', 'GET'), static fn (): Response => new Response($html, 200));
    $etag = (string) $first->headers->get('ETag');

    expect($first->getStatusCode())->toBe(200)
        ->and($etag)->toStartWith('W/"');

    $condReq = Request::create('/landing', 'GET', server: ['HTTP_IF_NONE_MATCH' => $etag]);
    $second = $etagMw->handle($condReq, static fn (): Response => new Response($html, 200));

    expect($second->getStatusCode())->toBe(304)
        ->and($second->getContent())->toBe('');

    $postResp = $etagMw->handle(Request::create('/landing', 'POST'), static fn (): Response => new Response($html, 200));
    expect($postResp->headers->has('ETag'))->toBeFalse();
});

it('renders sub-1KB gzipped @perfVitals script, validates beacons, and reports Google p75 ratings via perf:vitals', function (): void {
    config()->set('page-performance.vitals.enabled', true);

    $script = WebVitalsScript::render('/_perf/vitals', '/pricing', 1.0, 'abc"nonce');
    $gzipBytes = strlen((string) gzencode($script, 6));

    expect($script)->toContain('nonce="abc&quot;nonce"')
        ->and($script)->toContain('largest-contentful-paint')
        ->and($script)->toContain('sendBeacon')
        ->and($gzipBytes)->toBeLessThan(1_024);

    $path = sys_get_temp_dir().'/perf-vitals-'.uniqid().'.jsonl';
    config()->set('page-performance.vitals.path', $path);
    $store = new WebVitalsStore($path, 500);
    app()->instance(WebVitalsStore::class, $store);

    $controller = new WebVitalsController;

    // Oversized valid JSON payload must be refused (422) by MAX_PAYLOAD_BYTES.
    $oversizedJson = json_encode(['r' => '/pricing', 'lcp' => 1000, 'pad' => str_repeat('a', 2_500)], JSON_THROW_ON_ERROR);
    $tooBig = $controller(Request::create('/_perf/vitals', 'POST', content: $oversizedJson), $store);
    expect($tooBig->getStatusCode())->toBe(422);

    // Record 4 samples for /pricing with LCP values yielding p75 = 3100 ms (needs-improvement).
    $samples = [
        ['r' => '/pricing?secret=1', 'lcp' => 1800, 'lcpEl' => 'img#hero', 'inp' => 90, 'inpEl' => 'button#buy', 'cls' => 0.02, 'fcp' => 900, 'ttfb' => 220],
        ['r' => '/pricing', 'lcp' => 2100, 'lcpEl' => 'img#hero', 'inp' => 110, 'inpEl' => 'button#buy', 'cls' => 0.04, 'fcp' => 1000, 'ttfb' => 240],
        ['r' => '/pricing', 'lcp' => 3100, 'lcpEl' => 'img#hero', 'inp' => 140, 'inpEl' => 'button#buy', 'cls' => 0.05, 'fcp' => 1100, 'ttfb' => 300],
        ['r' => '/pricing', 'lcp' => 4500, 'lcpEl' => 'img#hero', 'inp' => 260, 'inpEl' => 'button#buy', 'cls' => 0.12, 'fcp' => 1500, 'ttfb' => 400],
    ];

    foreach ($samples as $sample) {
        $req = Request::create('/_perf/vitals', 'POST', content: json_encode($sample, JSON_THROW_ON_ERROR));
        expect($controller($req, $store)->getStatusCode())->toBe(204);
    }

    $exit = Artisan::call('perf:vitals', ['--json' => true, '--route' => '/pricing']);
    $rows = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0)
        ->and($rows)->toHaveCount(2);

    $pricing = null;
    foreach ($rows as $row) {
        if ($row['route'] === '/pricing') {
            $pricing = $row;
        }
    }

    expect($pricing)->not->toBeNull()
        ->and($pricing['samples'])->toBe(3)
        ->and((float) $pricing['lcp_p75'])->toBe(4500.0)
        ->and($pricing['lcp_rating'])->toBe('poor')
        ->and($pricing['lcp_element'])->toBe('img#hero')
        ->and($pricing['overall'])->toBe('poor');

    @unlink($path);
});

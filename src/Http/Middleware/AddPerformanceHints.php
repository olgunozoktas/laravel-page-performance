<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opt-in middleware that emits HTTP `Link` preload headers (enabling HTTP/2
 * and HTTP 103 Early Hints on proxies such as Cloudflare, Caddy, or FrankenPHP)
 * and optional safe public-page caching.
 *
 * SAFETY INVARIANT: public `Cache-Control` is NEVER applied to a response that
 * contains a CSRF token, a `wire:snapshot`, or a `Set-Cookie` header, preventing
 * cross-visitor token/session leaks.
 */
final class AddPerformanceHints
{
    /** @var list<mixed>|null */
    private static ?array $cachedPreloads = null;

    private static string $cachedLinkHeader = '';

    /** @var array<string, string> routePath => extracted Link header */
    private static array $autoEarlyHintsCache = [];

    private const int MAX_AUTO_ROUTES = 256;

    public static function flushState(): void
    {
        self::$cachedPreloads = null;
        self::$cachedLinkHeader = '';
        self::$autoEarlyHintsCache = [];
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, ?int $publicCacheSeconds = null): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return $response;
        }

        $this->appendPreloadLinks($response);

        if (config()->boolean('page-performance.auto_early_hints', false)) {
            $this->appendAutoEarlyHints($request, $response);
        }

        if ($publicCacheSeconds !== null && $publicCacheSeconds > 0) {
            $this->applySafePublicCache($response, $publicCacheSeconds);
        }

        return $response;
    }

    /**
     * Extract safe RFC 8288 preload Link headers from rendered HTML:
     * LCP hero `<img>` (`fetchpriority="high"`), up to 2 critical stylesheets,
     * and up to 2 font preloads.
     *
     * @return list<string>
     */
    public static function extractEarlyHints(string $html): array
    {
        if ($html === '' || stripos($html, '<html') === false) {
            return [];
        }

        $links = [];
        /** @var array<string, true> $seen */
        $seen = [];

        // 1. LCP hero image (`fetchpriority="high"`).
        if (stripos($html, 'fetchpriority') !== false && preg_match_all('/<img\b([^>]*)>/i', $html, $im) > 0) {
            foreach ($im[1] as $attrs) {
                if (
                    preg_match('/\bfetchpriority\s*=\s*["\']high["\']/i', $attrs) === 1
                    && preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $attrs, $sm) === 1
                ) {
                    $href = self::sanitizeHref($sm[1]);

                    if ($href !== null && ! isset($seen[$href])) {
                        $seen[$href] = true;
                        $links[] = sprintf('<%s>; rel=preload; as=image; fetchpriority=high', $href);

                        break;
                    }
                }
            }
        }

        // 2. Render-critical stylesheets & font preloads from <head>.
        $headEnd = stripos($html, '</head>');
        $head = $headEnd !== false ? substr($html, 0, $headEnd) : substr($html, 0, 16_384);
        $cssCount = 0;
        $fontCount = 0;

        if (preg_match_all('/<link\b([^>]*)>/i', $head, $lm) > 0) {
            foreach ($lm[1] as $attrs) {
                if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $attrs, $hm) !== 1) {
                    continue;
                }

                $href = self::sanitizeHref($hm[1]);

                if ($href === null || isset($seen[$href])) {
                    continue;
                }

                if ($cssCount < 2 && preg_match('/\brel\s*=\s*["\']stylesheet["\']/i', $attrs) === 1 && preg_match('/\bmedia\s*=\s*["\']print["\']/i', $attrs) !== 1) {
                    $seen[$href] = true;
                    $links[] = sprintf('<%s>; rel=preload; as=style', $href);
                    $cssCount++;
                } elseif ($fontCount < 2 && preg_match('/\brel\s*=\s*["\']preload["\']/i', $attrs) === 1 && preg_match('/\bas\s*=\s*["\']font["\']/i', $attrs) === 1) {
                    $seen[$href] = true;
                    $links[] = sprintf('<%s>; rel=preload; as=font; crossorigin', $href);
                    $fontCount++;
                }
            }
        }

        return $links;
    }

    private function appendAutoEarlyHints(Request $request, Response $response): void
    {
        $routeKey = '/'.ltrim($request->path(), '/');

        if (! array_key_exists($routeKey, self::$autoEarlyHintsCache)) {
            $body = $response->getContent();

            if (! is_string($body)) {
                return;
            }

            if (count(self::$autoEarlyHintsCache) >= self::MAX_AUTO_ROUTES) {
                self::$autoEarlyHintsCache = array_slice(self::$autoEarlyHintsCache, -128, null, true);
            }

            $extracted = self::extractEarlyHints($body);
            self::$autoEarlyHintsCache[$routeKey] = implode(', ', $extracted);
        }

        $header = self::$autoEarlyHintsCache[$routeKey];

        if ($header !== '') {
            $response->headers->set('Link', $header, false);
        }
    }

    private static function sanitizeHref(string $href): ?string
    {
        $trimmed = trim($href);

        if ($trimmed === '' || str_starts_with($trimmed, 'data:') || strpbrk($trimmed, "\r\n<>") !== false) {
            return null;
        }

        return $trimmed;
    }

    private function appendPreloadLinks(Response $response): void
    {
        /** @var list<mixed> $preloads */
        $preloads = config()->array('page-performance.preload', []);

        if ($preloads === []) {
            return;
        }

        if (self::$cachedPreloads === $preloads) {
            if (self::$cachedLinkHeader !== '') {
                $response->headers->set('Link', self::$cachedLinkHeader, false);
            }

            return;
        }

        $links = [];

        foreach ($preloads as $item) {
            if (! is_array($item)) {
                continue;
            }

            $href = is_string($item['href'] ?? null) ? $item['href'] : '';
            $as = is_string($item['as'] ?? null) ? $item['as'] : '';

            if ($href === '' || $as === '') {
                continue;
            }

            $parts = [sprintf('<%s>; rel=preload; as=%s', $href, $as)];

            if (is_string($item['type'] ?? null) && $item['type'] !== '') {
                $parts[] = 'type="'.$item['type'].'"';
            }

            // Font preloads always require crossorigin per browser spec (avoids double fetch).
            if ($as === 'font' || ($item['crossorigin'] ?? false) === true) {
                $parts[] = 'crossorigin';
            }

            if (is_string($item['fetchpriority'] ?? null) && in_array($item['fetchpriority'], ['high', 'low'], true)) {
                $parts[] = 'fetchpriority='.$item['fetchpriority'];
            }

            $links[] = implode('; ', $parts);
        }

        self::$cachedPreloads = $preloads;
        self::$cachedLinkHeader = implode(', ', $links);

        if (self::$cachedLinkHeader !== '') {
            $response->headers->set('Link', self::$cachedLinkHeader, false);
        }
    }

    private function applySafePublicCache(Response $response, int $maxAge): void
    {
        if ($response->headers->getCookies() !== []) {
            return;
        }

        $body = $response->getContent();

        if (! is_string($body)) {
            return;
        }

        // Refuse to public-cache any response carrying per-session state or a Livewire snapshot.
        if (
            str_contains($body, 'csrf-token')
            || str_contains($body, 'name="_token"')
            || str_contains($body, 'wire:snapshot')
        ) {
            return;
        }

        $stale = min($maxAge * 2, 86_400);
        $response->headers->set(
            'Cache-Control',
            sprintf('public, max-age=%d, s-maxage=%d, stale-while-revalidate=%d', $maxAge, $maxAge, $stale),
        );
    }
}

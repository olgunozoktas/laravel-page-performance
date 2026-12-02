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

        if ($publicCacheSeconds !== null && $publicCacheSeconds > 0) {
            $this->applySafePublicCache($response, $publicCacheSeconds);
        }

        return $response;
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

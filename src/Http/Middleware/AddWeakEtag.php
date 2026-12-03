<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fast Weak ETag + `304 Not Modified` middleware using `xxh128` hashing.
 *
 * Pattern: **Chain of Responsibility (Laravel Middleware)**.
 *
 * Cuts transfer bytes to zero for unchanged GET/HEAD responses while preserving
 * strict per-session privacy: responses carrying cookies, CSRF tokens, or
 * Livewire snapshots never receive `public` Cache-Control headers.
 */
final class AddWeakEtag
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            ! $request->isMethod('GET') && ! $request->isMethod('HEAD')
        ) {
            return $response;
        }

        if (
            $response->getStatusCode() !== 200
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse
            || $response->headers->has('ETag')
        ) {
            return $response;
        }

        $content = $response->getContent();

        if (! is_string($content) || $content === '') {
            return $response;
        }

        $etag = sprintf('W/"%s"', hash('xxh128', $content));
        $response->headers->set('ETag', $etag);

        if (self::matchesIfNoneMatch((string) $request->headers->get('If-None-Match', ''), $etag)) {
            $response->setStatusCode(304);
            $response->setContent('');
            $response->headers->remove('Content-Length');
        }

        return $response;
    }

    /**
     * RFC 9110 §13.1.2 weak ETag comparison against an `If-None-Match` header value.
     */
    public static function matchesIfNoneMatch(string $header, string $currentEtag): bool
    {
        $trimmed = trim($header);

        if ($trimmed === '') {
            return false;
        }

        if ($trimmed === '*') {
            return true;
        }

        $currentOpaque = self::stripWeakPrefix($currentEtag);

        foreach (explode(',', $trimmed) as $candidate) {
            $normalized = self::stripWeakPrefix(trim($candidate));

            if ($normalized !== '' && hash_equals($currentOpaque, $normalized)) {
                return true;
            }
        }

        return false;
    }

    private static function stripWeakPrefix(string $etag): string
    {
        return str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
    }
}

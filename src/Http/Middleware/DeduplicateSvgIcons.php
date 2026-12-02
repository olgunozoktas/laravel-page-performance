<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Olgun\PagePerformance\Html\SvgSpriteDeduplicator;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Opt-in HTTP middleware that deduplicates repeated inline `<svg>` icons on
 * full HTML responses into a single hidden `<symbol>` sprite before `</body>`.
 *
 * Skips JSON, Livewire XHR updates, non-200 responses, and non-HTML payloads.
 */
final class DeduplicateSvgIcons
{
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        /** @var SymfonyResponse $response */
        $response = $next($request);

        if ($this->shouldSkip($request, $response)) {
            return $response;
        }

        $content = $response->getContent();

        if (! is_string($content) || stripos($content, '<svg') === false) {
            return $response;
        }

        $minBytes = config()->integer('page-performance.svg_sprite.min_bytes', 100);
        $minCount = config()->integer('page-performance.svg_sprite.min_occurrences', 2);

        $result = SvgSpriteDeduplicator::deduplicate($content, $minBytes, $minCount);

        if ($result['hoisted'] === 0) {
            return $response;
        }

        $original = $response instanceof Response ? $response->getOriginalContent() : null;
        $response->setContent($result['html']);
        $response->headers->remove('Content-Length');

        if ($response instanceof Response && $original !== null) {
            $response->original = $original;
        }

        return $response;
    }

    private function shouldSkip(Request $request, SymfonyResponse $response): bool
    {
        if ($response->getStatusCode() !== 200 || $response instanceof JsonResponse) {
            return true;
        }

        if ($request->isXmlHttpRequest() || $request->headers->has('X-Livewire')) {
            return true;
        }

        $contentType = (string) $response->headers->get('Content-Type', 'text/html');

        return ! str_contains(strtolower($contentType), 'html');
    }
}

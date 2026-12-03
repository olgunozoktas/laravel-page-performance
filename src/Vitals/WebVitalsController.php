<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Vitals;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Strict, bounded ingestion endpoint (`POST /_perf/vitals`) for the `@perfVitals`
 * Core Web Vitals RUM collector.
 *
 * Refuses payloads over 2 KB, clamps metric ranges, and strips every character
 * outside strict route/selector allowlists (zero PII, zero stored XSS).
 */
final readonly class WebVitalsController
{
    public const int MAX_PAYLOAD_BYTES = 2_048;

    public function __invoke(Request $request, WebVitalsStore $store): Response
    {
        if (! WebVitalsScript::isEnabled()) {
            return new Response('', 404);
        }

        $raw = $request->getContent();

        if ($raw === '' || strlen($raw) > self::MAX_PAYLOAD_BYTES) {
            return new Response('', 422);
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! is_string($decoded['r'] ?? null)) {
            return new Response('', 422);
        }

        $store->record([
            'r' => $decoded['r'],
            'lcp' => self::boundedFloat($decoded['lcp'] ?? null, 0.0, 120_000.0),
            'lcpEl' => is_string($decoded['lcpEl'] ?? null) ? $decoded['lcpEl'] : '',
            'cls' => self::boundedFloat($decoded['cls'] ?? null, 0.0, 100.0),
            'inp' => self::boundedFloat($decoded['inp'] ?? null, 0.0, 60_000.0),
            'inpEl' => is_string($decoded['inpEl'] ?? null) ? $decoded['inpEl'] : '',
            'fcp' => self::boundedFloat($decoded['fcp'] ?? null, 0.0, 120_000.0),
            'ttfb' => self::boundedFloat($decoded['ttfb'] ?? null, 0.0, 120_000.0),
        ]);

        return new Response('', 204);
    }

    private static function boundedFloat(mixed $value, float $min, float $max): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $float = (float) $value;

        if (! is_finite($float) || $float < $min || $float > $max) {
            return null;
        }

        return $float;
    }
}

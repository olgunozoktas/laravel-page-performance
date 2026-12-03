<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingCollector;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Extracts Vite / external JS & CSS bundle budget and exposed sourcemap findings.
 *
 * Pattern: **Strategy** plugged into {@see FindingCollector}.
 */
final readonly class BundleFindingExtractor implements FindingExtractor
{
    public function extract(
        PageResult $result,
        RequestMeasurement $run,
        array $labels,
        ?float $runMedianMs,
    ): array {
        $bundle = $run->bundleMetrics;

        if ($bundle === []) {
            return [];
        }

        $findings = [];

        if (in_array('js-bundle-heavy', $labels, true)) {
            $jsGz = is_int($bundle['js_gzip_bytes'] ?? null) ? $bundle['js_gzip_bytes'] : 0;
            $jsRaw = is_int($bundle['js_raw_bytes'] ?? null) ? $bundle['js_raw_bytes'] : 0;
            $jsFiles = is_int($bundle['js_files'] ?? null) ? $bundle['js_files'] : 0;

            $findings[] = new PageFinding(
                finding: 'js-bundle-heavy',
                evidence: sprintf(
                    '%d JS bundle(s) totaling %.1f KB gzip (%.1f KB raw) — hurts INP/TBT; code-split or lazy-import heavy modules',
                    $jsFiles,
                    $jsGz / 1_024,
                    $jsRaw / 1_024,
                ),
            );
        }

        if (in_array('css-bundle-heavy', $labels, true)) {
            $cssGz = is_int($bundle['css_gzip_bytes'] ?? null) ? $bundle['css_gzip_bytes'] : 0;
            $cssRaw = is_int($bundle['css_raw_bytes'] ?? null) ? $bundle['css_raw_bytes'] : 0;
            $cssFiles = is_int($bundle['css_files'] ?? null) ? $bundle['css_files'] : 0;

            $findings[] = new PageFinding(
                finding: 'css-bundle-heavy',
                evidence: sprintf(
                    '%d CSS bundle(s) totaling %.1f KB gzip (%.1f KB raw) — purge unused CSS or split route styles to speed up FCP/LCP',
                    $cssFiles,
                    $cssGz / 1_024,
                    $cssRaw / 1_024,
                ),
            );
        }

        if (in_array('sourcemap-exposed', $labels, true)) {
            /** @var list<string> $maps */
            $maps = is_array($bundle['exposed_sourcemaps'] ?? null) ? $bundle['exposed_sourcemaps'] : [];

            $findings[] = new PageFinding(
                finding: 'sourcemap-exposed',
                evidence: sprintf(
                    '%d public sourcemap file(s) exposed (%s) — disable build.sourcemap in production Vite config',
                    count($maps),
                    implode(', ', array_slice($maps, 0, 2)),
                ),
            );
        }

        return $findings;
    }
}

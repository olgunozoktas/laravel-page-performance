<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Generates Google Modern Web Guidance compliant `<script type="speculationrules">`
 * tags for near-instant multi-page navigation.
 *
 * Follows Chrome's Speculation Rules guidance:
 * - Prefers `prefetch` with `moderate` eagerness by default (safe resource use).
 * - Excludes state-changing routes (`/logout`, `/admin`, `/livewire-*`) in BOTH
 *   bare and wildcard forms (a trailing `/*` does not match the bare path).
 * - Excludes `[wire\:navigate]` links so Livewire SPA links never collide with
 *   MPA speculation rules, plus `[data-no-speculate]` and `[rel~=nofollow]`.
 */
final readonly class SpeculationRules
{
    /** @var list<string> */
    private const array DEFAULT_EXCLUDED_PATHS = [
        '/logout',
        '/logout/*',
        '/admin',
        '/admin/*',
        '/livewire-*',
    ];

    /** @var list<string> */
    private const array DEFAULT_EXCLUDED_SELECTORS = [
        '[wire\\:navigate]',
        '[data-no-speculate]',
        '[rel~=nofollow]',
    ];

    /**
     * @param  list<string>  $excludePaths
     * @param  list<string>  $excludeSelectors
     */
    public static function render(
        string $mode = 'prefetch',
        string $eagerness = 'moderate',
        array $excludePaths = [],
        array $excludeSelectors = [],
        string $tag = 'page-performance',
    ): string {
        $safeMode = $mode === 'prerender' ? 'prerender' : 'prefetch';
        $safeEagerness = in_array($eagerness, ['conservative', 'moderate', 'eager'], true)
            ? $eagerness
            : 'moderate';

        $conditions = [
            ['href_matches' => '/*'],
        ];

        $paths = array_values(array_unique([...self::DEFAULT_EXCLUDED_PATHS, ...$excludePaths]));

        foreach ($paths as $path) {
            $conditions[] = ['not' => ['href_matches' => $path]];
        }

        $selectors = array_values(array_unique([...self::DEFAULT_EXCLUDED_SELECTORS, ...$excludeSelectors]));

        foreach ($selectors as $selector) {
            $conditions[] = ['not' => ['selector_matches' => $selector]];
        }

        $payload = [
            'tag' => $tag,
            $safeMode => [
                [
                    'where' => ['and' => $conditions],
                    'eagerness' => $safeEagerness,
                ],
            ],
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return '<script type="speculationrules">'.$json.'</script>';
    }
}

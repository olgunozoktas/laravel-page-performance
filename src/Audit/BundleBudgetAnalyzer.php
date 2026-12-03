<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

/**
 * Measures external JavaScript and CSS bundle sizes (raw + gzip bytes) referenced
 * by a rendered HTML page against local public assets / Vite `build/manifest.json`,
 * flagging heavy bundles (INP/TBT/LCP risk) and exposed production sourcemaps.
 *
 * SAFETY INVARIANT: every resolved filesystem path is canonicalized with `realpath()`
 * and verified to stay inside `$publicPath` (blocks `../` directory traversal).
 */
final readonly class BundleBudgetAnalyzer
{
    public const int DEFAULT_MAX_JS_GZIP_BYTES = 153_600; // 150 KB gzip

    public const int DEFAULT_MAX_JS_RAW_BYTES = 409_600; // 400 KB raw

    public const int DEFAULT_MAX_CSS_GZIP_BYTES = 51_200; // 50 KB gzip

    /**
     * @return array{
     *   js_files: int,
     *   js_raw_bytes: int,
     *   js_gzip_bytes: int,
     *   css_files: int,
     *   css_raw_bytes: int,
     *   css_gzip_bytes: int,
     *   exposed_sourcemaps: list<string>,
     *   assets: list<array{path: string, type: 'js'|'css', raw_bytes: int, gzip_bytes: int}>,
     *   flags: list<string>,
     * }
     */
    public static function analyzeHtml(
        string $html,
        ?string $publicPath = null,
        ?int $maxJsGzipBytes = null,
        ?int $maxJsRawBytes = null,
        ?int $maxCssGzipBytes = null,
    ): array {
        $root = $publicPath ?? (function_exists('public_path') ? public_path() : '');
        $realRoot = $root !== '' ? realpath($root) : false;

        if ($realRoot === false || ! is_dir($realRoot)) {
            return self::emptyResult();
        }

        $maxJsGz = $maxJsGzipBytes ?? self::configuredBytes('max_js_gzip_kb', 150);
        $maxJsRaw = $maxJsRawBytes ?? self::configuredBytes('max_js_raw_kb', 400);
        $maxCssGz = $maxCssGzipBytes ?? self::configuredBytes('max_css_gzip_kb', 50);

        $urls = self::extractLocalAssetUrls($html);
        $assets = [];
        $sourcemaps = [];
        $jsFiles = 0;
        $jsRaw = 0;
        $jsGz = 0;
        $cssFiles = 0;
        $cssRaw = 0;
        $cssGz = 0;

        foreach ($urls as $item) {
            $resolved = self::safeResolve($realRoot, $item['path']);

            if ($resolved === null) {
                continue;
            }

            $contents = @file_get_contents($resolved);

            if (! is_string($contents)) {
                continue;
            }

            $raw = strlen($contents);
            $encoded = gzencode($contents, 6);
            $gz = $encoded === false ? $raw : strlen($encoded);

            $assets[] = [
                'path' => $item['path'],
                'type' => $item['type'],
                'raw_bytes' => $raw,
                'gzip_bytes' => $gz,
            ];

            if ($item['type'] === 'js') {
                $jsFiles++;
                $jsRaw += $raw;
                $jsGz += $gz;
            } else {
                $cssFiles++;
                $cssRaw += $raw;
                $cssGz += $gz;
            }

            if (is_file($resolved.'.map')) {
                $sourcemaps[] = $item['path'].'.map';
            }
        }

        $flags = [];

        if ($jsGz > $maxJsGz || $jsRaw > $maxJsRaw) {
            $flags[] = 'js-bundle-heavy';
        }

        if ($cssGz > $maxCssGz) {
            $flags[] = 'css-bundle-heavy';
        }

        if ($sourcemaps !== []) {
            $flags[] = 'sourcemap-exposed';
        }

        usort($assets, static fn (array $a, array $b): int => $b['gzip_bytes'] <=> $a['gzip_bytes']);

        return [
            'js_files' => $jsFiles,
            'js_raw_bytes' => $jsRaw,
            'js_gzip_bytes' => $jsGz,
            'css_files' => $cssFiles,
            'css_raw_bytes' => $cssRaw,
            'css_gzip_bytes' => $cssGz,
            'exposed_sourcemaps' => array_values(array_unique($sourcemaps)),
            'assets' => $assets,
            'flags' => $flags,
        ];
    }

    /**
     * Audit Vite's `public/build/manifest.json` directly when present.
     *
     * @return array{
     *   manifest_found: bool,
     *   entry_count: int,
     *   js_raw_bytes: int,
     *   js_gzip_bytes: int,
     *   css_raw_bytes: int,
     *   css_gzip_bytes: int,
     *   exposed_sourcemaps: list<string>,
     * }
     */
    public static function analyzeViteManifest(?string $publicPath = null): array
    {
        $root = $publicPath ?? (function_exists('public_path') ? public_path() : '');
        $manifestPath = rtrim($root, DIRECTORY_SEPARATOR).'/build/manifest.json';

        if ($root === '' || ! is_file($manifestPath)) {
            return [
                'manifest_found' => false,
                'entry_count' => 0,
                'js_raw_bytes' => 0,
                'js_gzip_bytes' => 0,
                'css_raw_bytes' => 0,
                'css_gzip_bytes' => 0,
                'exposed_sourcemaps' => [],
            ];
        }

        $decoded = json_decode((string) file_get_contents($manifestPath), true);

        if (! is_array($decoded)) {
            return [
                'manifest_found' => false,
                'entry_count' => 0,
                'js_raw_bytes' => 0,
                'js_gzip_bytes' => 0,
                'css_raw_bytes' => 0,
                'css_gzip_bytes' => 0,
                'exposed_sourcemaps' => [],
            ];
        }

        $htmlParts = [];
        $seen = [];

        foreach ($decoded as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $file = is_string($entry['file'] ?? null) ? '/build/'.ltrim($entry['file'], '/') : '';

            if ($file !== '' && ! isset($seen[$file])) {
                $seen[$file] = true;
                $htmlParts[] = str_ends_with($file, '.css')
                    ? '<link rel="stylesheet" href="'.$file.'">'
                    : '<script src="'.$file.'"></script>';
            }

            if (is_array($entry['css'] ?? null)) {
                foreach ($entry['css'] as $cssFile) {
                    if (is_string($cssFile)) {
                        $href = '/build/'.ltrim($cssFile, '/');

                        if (! isset($seen[$href])) {
                            $seen[$href] = true;
                            $htmlParts[] = '<link rel="stylesheet" href="'.$href.'">';
                        }
                    }
                }
            }
        }

        $res = self::analyzeHtml(implode("\n", $htmlParts), $root);

        return [
            'manifest_found' => true,
            'entry_count' => count($decoded),
            'js_raw_bytes' => $res['js_raw_bytes'],
            'js_gzip_bytes' => $res['js_gzip_bytes'],
            'css_raw_bytes' => $res['css_raw_bytes'],
            'css_gzip_bytes' => $res['css_gzip_bytes'],
            'exposed_sourcemaps' => $res['exposed_sourcemaps'],
        ];
    }

    /**
     * @return list<array{path: string, type: 'js'|'css'}>
     */
    private static function extractLocalAssetUrls(string $html): array
    {
        $found = [];
        $seen = [];

        if (stripos($html, '<script') !== false && preg_match_all('/<script\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $sm) > 0) {
            foreach ($sm[1] as $src) {
                $path = self::toLocalPath($src);

                if ($path !== null && ! isset($seen['js:'.$path])) {
                    $seen['js:'.$path] = true;
                    $found[] = ['path' => $path, 'type' => 'js'];
                }
            }
        }

        if (stripos($html, 'stylesheet') !== false && preg_match_all('/<link\b([^>]*)>/i', $html, $lm) > 0) {
            foreach ($lm[1] as $attrs) {
                if (preg_match('/\brel\s*=\s*["\']stylesheet["\']/i', $attrs) !== 1) {
                    continue;
                }

                if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $attrs, $hm) !== 1) {
                    continue;
                }

                $path = self::toLocalPath($hm[1]);

                if ($path !== null && ! isset($seen['css:'.$path])) {
                    $seen['css:'.$path] = true;
                    $found[] = ['path' => $path, 'type' => 'css'];
                }
            }
        }

        return $found;
    }

    private static function toLocalPath(string $url): ?string
    {
        $parsedPath = parse_url(trim($url), PHP_URL_PATH);

        if (! is_string($parsedPath) || $parsedPath === '' || ! str_starts_with($parsedPath, '/')) {
            return null;
        }

        // Ignore protocol-relative external URLs like //cdn.example.com/a.js
        if (str_starts_with(trim($url), '//')) {
            return null;
        }

        return $parsedPath;
    }

    private static function safeResolve(string $realRoot, string $relativePath): ?string
    {
        if (str_contains($relativePath, "\0") || str_contains($relativePath, '..')) {
            return null;
        }

        $candidate = $realRoot.DIRECTORY_SEPARATOR.ltrim($relativePath, '/');
        $resolved = realpath($candidate);

        if ($resolved === false || ! is_file($resolved)) {
            return null;
        }

        $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($resolved, $prefix) ? $resolved : null;
    }

    private static function configuredBytes(string $key, int $defaultKb): int
    {
        if (function_exists('app') && app()->bound('config')) {
            $kb = config('page-performance.bundles.'.$key, $defaultKb);

            if (is_numeric($kb)) {
                return max(1, (int) $kb) * 1_024;
            }
        }

        return $defaultKb * 1_024;
    }

    /**
     * @return array{
     *   js_files: int,
     *   js_raw_bytes: int,
     *   js_gzip_bytes: int,
     *   css_files: int,
     *   css_raw_bytes: int,
     *   css_gzip_bytes: int,
     *   exposed_sourcemaps: list<string>,
     *   assets: list<array{path: string, type: 'js'|'css', raw_bytes: int, gzip_bytes: int}>,
     *   flags: list<string>,
     * }
     */
    private static function emptyResult(): array
    {
        return [
            'js_files' => 0,
            'js_raw_bytes' => 0,
            'js_gzip_bytes' => 0,
            'css_files' => 0,
            'css_raw_bytes' => 0,
            'css_gzip_bytes' => 0,
            'exposed_sourcemaps' => [],
            'assets' => [],
            'flags' => [],
        ];
    }
}

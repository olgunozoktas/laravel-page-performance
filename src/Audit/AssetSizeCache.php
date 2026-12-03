<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

/**
 * Per-process memo of raw and gzip sizes for local JS and CSS files.
 *
 * A `perf:pages` sweep audits each page's HTML, and most pages link the same Vite bundles. Without this memo, each
 * page reads and gzips each shared bundle again. The key holds the real path, the size and the modification time, so
 * a rebuilt file is measured again.
 */
final class AssetSizeCache
{
    private const int MAX_ENTRIES = 512;

    /** @var array<string, array{raw: int, gzip: int, sourcemap: bool}> */
    private static array $entries = [];

    /**
     * @param  string  $resolved  a real path that the caller already checked against the public root
     * @return array{raw: int, gzip: int, sourcemap: bool}|null null when the file cannot be read
     */
    public static function measure(string $resolved): ?array
    {
        $size = @filesize($resolved);
        $mtime = @filemtime($resolved);

        if ($size === false || $mtime === false) {
            return null;
        }

        $key = $resolved.'|'.$size.'|'.$mtime;

        if (isset(self::$entries[$key])) {
            return self::$entries[$key];
        }

        $contents = @file_get_contents($resolved);

        if (! is_string($contents)) {
            return null;
        }

        $raw = strlen($contents);
        $encoded = gzencode($contents, 6);

        if (count(self::$entries) >= self::MAX_ENTRIES) {
            self::$entries = [];
        }

        return self::$entries[$key] = [
            'raw' => $raw,
            'gzip' => $encoded === false ? $raw : strlen($encoded),
            'sourcemap' => is_file($resolved.'.map'),
        ];
    }

    public static function flush(): void
    {
        self::$entries = [];
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Tracks folded component dependencies in compiled view front-matter so editing
 * a folded child component automatically invalidates and recompiles parent views
 * in debug/local mode without manual `php artisan view:clear`.
 *
 * Unlike upstream Blaze (which attaches a wildcard `View::composer('*')` and
 * reads full compiled view files in production), this watcher only activates in
 * debug/local mode (zero production overhead) and reads at most the first 4 KB
 * front-matter header.
 */
final class FoldManifest
{
    public const int COMPILED_VERSION = 2;

    private const int HEADER_BYTES = 4096;

    /** @var array<string, array{name: string, path: string, mtime: int}> */
    private array $recorded = [];

    /** @var array<string, bool> */
    private array $checkedPaths = [];

    public function resetRecorded(): void
    {
        $this->recorded = [];
    }

    public function recordFolded(string $name, string $path): void
    {
        $real = realpath($path);
        $resolved = $real !== false ? $real : $path;
        $mtime = is_file($resolved) ? (int) filemtime($resolved) : 0;

        $this->recorded[$resolved] = [
            'name' => $name,
            'path' => $resolved,
            'mtime' => $mtime,
        ];
    }

    /**
     * @return list<array{name: string, path: string, mtime: int}>
     */
    public function flushRecorded(): array
    {
        $items = array_values($this->recorded);
        $this->recorded = [];

        return $items;
    }

    /**
     * Build PHP comment front-matter for recorded folded components.
     *
     * Emits nothing when no components were folded into the template, avoiding
     * unnecessary bytes in compiled views that contain no folded components.
     *
     * @param  list<array{name: string, path: string, mtime: int}>  $folded
     */
    public static function compileHeader(array $folded): string
    {
        if ($folded === []) {
            return '';
        }

        $lines = [
            sprintf('<?php /* [PerfFoldVersion]:%d */ ?>', self::COMPILED_VERSION),
        ];

        foreach ($folded as $item) {
            $safeName = str_replace(['*/', "\n", "\r"], '', $item['name']);
            $safePath = str_replace(['*/', "\n", "\r"], '', $item['path']);
            $lines[] = sprintf(
                '<?php /* [PerfFolded]:%s|%s|%d */ ?>',
                $safeName,
                $safePath,
                $item['mtime'],
            );
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Check whether a compiled parent view references any folded component whose
     * source file was modified, deleted, or compiled under an older fold format.
     */
    public function isCompiledViewExpired(string $compiledPath): bool
    {
        if (isset($this->checkedPaths[$compiledPath])) {
            return false;
        }

        $this->checkedPaths[$compiledPath] = true;

        if (! is_file($compiledPath)) {
            return false;
        }

        $header = self::readHeader($compiledPath);

        if ($header === '' || ! str_contains($header, '[PerfFolded]:')) {
            return false;
        }

        $expectedVersion = sprintf('[PerfFoldVersion]:%d', self::COMPILED_VERSION);

        if (! str_contains($header, $expectedVersion)) {
            return true;
        }

        foreach (self::parseDependencies($header) as $dep) {
            if (! is_file($dep['path'])) {
                return true;
            }

            if ((int) filemtime($dep['path']) > $dep['mtime']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{name: string, path: string, mtime: int}>
     */
    public static function parseDependencies(string $header): array
    {
        if (preg_match_all('/\[PerfFolded\]:([^|]+)\|([^|]+)\|(\d+)/', $header, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $deps = [];

        foreach ($matches as $match) {
            $deps[] = [
                'name' => trim($match[1]),
                'path' => trim($match[2]),
                'mtime' => (int) $match[3],
            ];
        }

        return $deps;
    }

    public function flushCheckedPaths(): void
    {
        $this->checkedPaths = [];
    }

    private static function readHeader(string $path): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        try {
            $chunk = fread($handle, self::HEADER_BYTES);

            return is_string($chunk) ? $chunk : '';
        } finally {
            fclose($handle);
        }
    }
}

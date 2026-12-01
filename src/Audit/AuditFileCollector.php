<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Discovers PHP and Blade source files for static performance auditing while
 * skipping vendor, node_modules, VCS, storage, and bootstrap directories.
 */
final readonly class AuditFileCollector
{
    /** @var list<string> */
    private const array SKIP_DIRS = ['vendor', 'node_modules', '.git', 'storage', 'bootstrap'];

    /**
     * @return list<string>
     */
    public static function collect(string $root): array
    {
        if (is_file($root)) {
            return [$root];
        }

        $roots = [];

        if (is_dir($root.'/app') || is_dir($root.'/resources/views')) {
            foreach ([$root.'/app', $root.'/resources/views'] as $dir) {
                if (is_dir($dir)) {
                    $roots[] = $dir;
                }
            }
        } elseif (is_dir($root)) {
            $roots[] = $root;
        }

        $files = [];

        foreach ($roots as $dir) {
            $filter = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $entry): bool => ! $entry->isDir()
                    || ! in_array($entry->getFilename(), self::SKIP_DIRS, true),
            );

            foreach (new RecursiveIteratorIterator($filter) as $file) {
                if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }
}

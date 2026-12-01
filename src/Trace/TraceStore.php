<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Trace;

use Illuminate\Support\Str;

/**
 * File-backed ULID trace store for local/debug profiler captures.
 *
 * Strictly validates trace IDs to prevent path traversal and bounds total
 * disk footprint via automatic count + age pruning.
 */
final readonly class TraceStore
{
    private const int DEFAULT_MAX_FILES = 100;

    private const int DEFAULT_TTL_HOURS = 24;

    public function __construct(
        private string $directory,
        private int $maxFiles = self::DEFAULT_MAX_FILES,
        private int $ttlHours = self::DEFAULT_TTL_HOURS,
    ) {}

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Persist one finalized trace payload and return its ULID identifier.
     *
     * @param  array<string, mixed>  $data
     */
    public function store(array $data): string
    {
        $this->ensureDirectory();

        $id = (string) Str::ulid();
        $data['id'] = $id;

        $path = $this->filePath($id);
        $tmp = $path.'.'.getmypid().'.tmp';
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        file_put_contents($tmp, $encoded);
        @rename($tmp, $path);

        $this->prune();

        return $id;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(): ?array
    {
        $files = $this->sortedTraceFiles();

        if ($files === []) {
            return null;
        }

        return $this->readJsonFile($files[count($files) - 1]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $id): ?array
    {
        if (! self::isValidId($id)) {
            return null;
        }

        $path = $this->filePath($id);

        if (! is_file($path)) {
            return null;
        }

        return $this->readJsonFile($path);
    }

    /**
     * Return summary metadata for the most recent traces (newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $limit = 30): array
    {
        $files = $this->sortedTraceFiles();

        if ($files === []) {
            return [];
        }

        $selected = array_reverse(array_slice($files, -max(1, $limit)));
        $summaries = [];

        foreach ($selected as $file) {
            $data = $this->readJsonFile($file);

            if ($data === null) {
                continue;
            }

            $summaries[] = [
                'id' => pathinfo($file, PATHINFO_FILENAME),
                'url' => is_string($data['url'] ?? null) ? $data['url'] : '/',
                'method' => is_string($data['method'] ?? null) ? $data['method'] : 'GET',
                'mode' => is_string($data['mode'] ?? null) ? $data['mode'] : 'optimized',
                'timestamp' => is_string($data['timestamp'] ?? null) ? $data['timestamp'] : null,
                'request_ms' => is_numeric($data['request_ms'] ?? null) ? (float) $data['request_ms'] : 0.0,
                'render_ms' => is_numeric($data['render_ms'] ?? null) ? (float) $data['render_ms'] : 0.0,
                'sql_count' => is_numeric($data['sql_count'] ?? null) ? (int) $data['sql_count'] : 0,
                'sql_duplicates' => is_numeric($data['sql_duplicates'] ?? null) ? (int) $data['sql_duplicates'] : 0,
                'sql_ms' => is_numeric($data['sql_ms'] ?? null) ? (float) $data['sql_ms'] : 0.0,
                'peak_memory_mb' => is_numeric($data['peak_memory_mb'] ?? null) ? (float) $data['peak_memory_mb'] : 0.0,
                'response_bytes' => is_numeric($data['response_bytes'] ?? null) ? (int) $data['response_bytes'] : 0,
                'total_components' => is_numeric($data['total_components'] ?? null) ? (int) $data['total_components'] : 0,
            ];
        }

        return $summaries;
    }

    public function clear(): int
    {
        $files = $this->sortedTraceFiles();
        $removed = 0;

        foreach ($files as $file) {
            if (@unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    public function prune(): void
    {
        $files = $this->sortedTraceFiles();

        if ($files === []) {
            return;
        }

        $cutoff = time() - ($this->ttlHours * 3600);
        $kept = [];

        foreach ($files as $file) {
            if ((int) @filemtime($file) < $cutoff) {
                @unlink($file);

                continue;
            }

            $kept[] = $file;
        }

        if (count($kept) > $this->maxFiles) {
            $excess = array_slice($kept, 0, count($kept) - $this->maxFiles);

            foreach ($excess as $oldFile) {
                @unlink($oldFile);
            }
        }
    }

    public static function isValidId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1;
    }

    private function filePath(string $id): string
    {
        return rtrim($this->directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$id.'.json';
    }

    /**
     * @return list<string>
     */
    private function sortedTraceFiles(): array
    {
        if (! is_dir($this->directory)) {
            return [];
        }

        $matches = glob(rtrim($this->directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*.json');

        if (! is_array($matches) || $matches === []) {
            return [];
        }

        sort($matches);

        return $matches;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJsonFile(string $path): ?array
    {
        $raw = @file_get_contents($path);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function ensureDirectory(): void
    {
        if (! is_dir($this->directory)) {
            @mkdir($this->directory, 0755, true);
        }

        $gitignore = rtrim($this->directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'.gitignore';

        if (! is_file($gitignore)) {
            @file_put_contents($gitignore, "*.json\n");
        }
    }
}

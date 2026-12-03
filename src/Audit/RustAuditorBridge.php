<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

use JsonException;
use Olgun\PagePerformance\Blade\BladePlanAnalyzer;

/**
 * Runs the optional compiled Rust static auditor & planner binary when present,
 * and falls back transparently to pure PHP ({@see CodeAuditor} / {@see BladePlanAnalyzer})
 * when absent. perf-audit >= 0.3.0 runs all rules, the 7 {@see PhpCodeRules} included,
 * in one native pass; for an older binary the PHP rules run here as a second pass.
 */
final readonly class RustAuditorBridge
{
    public function __construct(
        private ?string $binaryPath = null,
    ) {}

    public static function fromConfig(): self
    {
        $configured = config('page-performance.rust_auditor_bin');

        if (is_string($configured) && $configured !== '') {
            return new self($configured);
        }

        $localBinary = dirname(__DIR__, 2).'/rust/perf-audit/target/release/perf-audit';

        return new self(is_file($localBinary) && is_executable($localBinary) ? $localBinary : null);
    }

    public function available(): bool
    {
        return $this->binaryPath !== null
            && is_file($this->binaryPath)
            && is_executable($this->binaryPath);
    }

    public function binaryPath(): ?string
    {
        return $this->binaryPath;
    }

    /**
     * @param  'auto'|'rust'|'php'  $engine
     * @param  list<string>|null  $explicitFiles
     * @return array{engine: string, files: int, elapsed_ms: float, findings: list<AuditFinding>}
     */
    public function scan(string $root, ?string $category = null, string $engine = 'auto', ?array $explicitFiles = null): array
    {
        if ($engine === 'php' || ! $this->available()) {
            return $explicitFiles !== null
                ? (new CodeAuditor)->scanFiles($root, $explicitFiles, $category)
                : (new CodeAuditor)->scan($root, $category);
        }

        $rustResult = $this->runRustScan($root, $category, $explicitFiles);

        if ($rustResult !== null) {
            $nativePhpRules = $rustResult['php_rules'];
            unset($rustResult['php_rules']);

            if ($nativePhpRules) {
                return $rustResult;
            }

            $files = $explicitFiles ?? AuditFileCollector::collect($root);
            $base = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            $merged = $rustResult['findings'];

            foreach ($files as $path) {
                if (! is_file($path) || str_ends_with($path, '.blade.php')) {
                    continue;
                }

                $relative = str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;

                foreach (PhpCodeRules::scan($relative, (string) file_get_contents($path)) as $finding) {
                    if ($category !== null && $category !== '' && $finding->category !== $category) {
                        continue;
                    }

                    $merged[] = $finding;
                }
            }

            usort($merged, static fn (AuditFinding $a, AuditFinding $b): int => [$a->file, $a->line, $a->rule] <=> [$b->file, $b->line, $b->rule]);
            $rustResult['findings'] = $merged;

            return $rustResult;
        }

        return $explicitFiles !== null
            ? (new CodeAuditor)->scanFiles($root, $explicitFiles, $category)
            : (new CodeAuditor)->scan($root, $category);
    }

    /**
     * Run `perf:blade-plan` via multi-core Rust (`--plan`) when available,
     * falling back transparently to pure PHP {@see BladePlanAnalyzer}.
     *
     * @param  list<string>  $directories
     * @param  'auto'|'rust'|'php'  $engine
     * @return array{
     *   engine: string,
     *   elapsed_ms: float,
     *   summary: array{total: int, fold: int, memo: int, compile: int, exclude: int},
     *   directories: array<string, array{fold: int, memo: int, compile: int, exclude: int, recommended: string}>,
     *   components: list<array{name: string, path: string, directory: string, strategy: string, safe_props: list<string>, unsafe_props: list<string>, reasons: list<string>, is_leaf: bool}>,
     *   snippet: string,
     * }
     */
    public function plan(array $directories, ?string $basePath = null, string $engine = 'auto'): array
    {
        if ($engine !== 'php' && $this->available()) {
            $rustPlan = $this->runRustPlan($directories, $basePath);

            if ($rustPlan !== null) {
                return $rustPlan;
            }
        }

        $started = hrtime(true);
        $phpPlan = BladePlanAnalyzer::analyze($directories, $basePath);

        return [
            'engine' => 'php',
            'elapsed_ms' => round((hrtime(true) - $started) / 1e6, 2),
            ...$phpPlan,
        ];
    }

    /**
     * `php_rules` is true when the binary (perf-audit >= 0.3.0) ran the 7
     * {@see PhpCodeRules} rules itself; an older binary needs the PHP pass.
     *
     * @param  list<string>|null  $explicitFiles
     * @return array{engine: string, files: int, elapsed_ms: float, findings: list<AuditFinding>, php_rules: bool}|null
     */
    private function runRustScan(string $root, ?string $category, ?array $explicitFiles): ?array
    {
        if ($this->binaryPath === null) {
            return null;
        }

        $args = [$this->binaryPath, $root];

        if ($category !== null && $category !== '') {
            $args[] = '--category';
            $args[] = $category;
        }

        $tempListFile = null;

        if ($explicitFiles !== null) {
            $tempListFile = tempnam(sys_get_temp_dir(), 'perf-files-');

            if ($tempListFile === false) {
                return null;
            }

            file_put_contents($tempListFile, implode("\n", $explicitFiles));
            $args[] = '--files-from';
            $args[] = $tempListFile;
        }

        try {
            $raw = $this->execProcess($args, [0, 1]);
        } finally {
            if ($tempListFile !== null && is_file($tempListFile)) {
                @unlink($tempListFile);
            }
        }

        if ($raw === null) {
            return null;
        }

        $decoded = self::decodeJson($raw);

        if ($decoded === null || ! is_array($decoded['findings'] ?? null)) {
            return null;
        }

        $findings = [];

        foreach ($decoded['findings'] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $findings[] = new AuditFinding(
                file: is_string($row['file'] ?? null) ? $row['file'] : '',
                line: is_int($row['line'] ?? null) ? $row['line'] : 1,
                rule: is_string($row['rule'] ?? null) ? $row['rule'] : '',
                category: is_string($row['category'] ?? null) ? $row['category'] : '',
                severity: is_string($row['severity'] ?? null) ? $row['severity'] : 'warn',
                message: is_string($row['message'] ?? null) ? $row['message'] : '',
                snippet: is_string($row['snippet'] ?? null) ? $row['snippet'] : '',
            );
        }

        return [
            'engine' => 'rust',
            'files' => is_int($decoded['files'] ?? null) ? $decoded['files'] : 0,
            'elapsed_ms' => is_numeric($decoded['elapsed_ms'] ?? null) ? (float) $decoded['elapsed_ms'] : 0.0,
            'findings' => $findings,
            'php_rules' => ($decoded['php_rules'] ?? false) === true,
        ];
    }

    /**
     * @param  list<string>  $directories
     * @return array{
     *   engine: string,
     *   elapsed_ms: float,
     *   summary: array{total: int, fold: int, memo: int, compile: int, exclude: int},
     *   directories: array<string, array{fold: int, memo: int, compile: int, exclude: int, recommended: string}>,
     *   components: list<array{name: string, path: string, directory: string, strategy: string, safe_props: list<string>, unsafe_props: list<string>, reasons: list<string>, is_leaf: bool}>,
     *   snippet: string,
     * }|null
     */
    private function runRustPlan(array $directories, ?string $basePath): ?array
    {
        if ($this->binaryPath === null || $directories === []) {
            return null;
        }

        $args = array_merge([$this->binaryPath, '--plan'], $directories);

        if ($basePath !== null && $basePath !== '') {
            $args[] = '--base';
            $args[] = $basePath;
        }

        $raw = $this->execProcess($args, [0]);

        if ($raw === null) {
            return null;
        }

        $decoded = self::decodeJson($raw);

        if ($decoded === null || ! is_array($decoded['summary'] ?? null) || ! is_array($decoded['directories'] ?? null) || ! is_array($decoded['components'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $sumRaw */
        $sumRaw = $decoded['summary'];
        $summary = [
            'total' => is_numeric($sumRaw['total'] ?? null) ? (int) $sumRaw['total'] : 0,
            'fold' => is_numeric($sumRaw['fold'] ?? null) ? (int) $sumRaw['fold'] : 0,
            'memo' => is_numeric($sumRaw['memo'] ?? null) ? (int) $sumRaw['memo'] : 0,
            'compile' => is_numeric($sumRaw['compile'] ?? null) ? (int) $sumRaw['compile'] : 0,
            'exclude' => is_numeric($sumRaw['exclude'] ?? null) ? (int) $sumRaw['exclude'] : 0,
        ];

        /** @var array<string, array{fold: int, memo: int, compile: int, exclude: int, recommended: string}> $byDir */
        $byDir = [];

        foreach ($decoded['directories'] as $dirKey => $row) {
            if (! is_string($dirKey) || ! is_array($row)) {
                continue;
            }

            $byDir[$dirKey] = [
                'fold' => is_numeric($row['fold'] ?? null) ? (int) $row['fold'] : 0,
                'memo' => is_numeric($row['memo'] ?? null) ? (int) $row['memo'] : 0,
                'compile' => is_numeric($row['compile'] ?? null) ? (int) $row['compile'] : 0,
                'exclude' => is_numeric($row['exclude'] ?? null) ? (int) $row['exclude'] : 0,
                'recommended' => is_string($row['recommended'] ?? null) ? $row['recommended'] : 'compile',
            ];
        }

        /** @var list<array{name: string, path: string, directory: string, strategy: string, safe_props: list<string>, unsafe_props: list<string>, reasons: list<string>, is_leaf: bool}> $components */
        $components = [];

        foreach ($decoded['components'] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $components[] = [
                'name' => is_string($row['name'] ?? null) ? $row['name'] : '',
                'path' => is_string($row['path'] ?? null) ? $row['path'] : '',
                'directory' => is_string($row['directory'] ?? null) ? $row['directory'] : '',
                'strategy' => is_string($row['strategy'] ?? null) ? $row['strategy'] : 'compile',
                'safe_props' => self::stringList($row['safe_props'] ?? null),
                'unsafe_props' => self::stringList($row['unsafe_props'] ?? null),
                'reasons' => self::stringList($row['reasons'] ?? null),
                'is_leaf' => (bool) ($row['is_leaf'] ?? false),
            ];
        }

        return [
            'engine' => 'rust',
            'elapsed_ms' => is_numeric($decoded['elapsed_ms'] ?? null) ? (float) $decoded['elapsed_ms'] : 0.0,
            'summary' => $summary,
            'directories' => $byDir,
            'components' => $components,
            'snippet' => BladePlanAnalyzer::buildSnippet($directories, $byDir, $components, $basePath),
        ];
    }

    /**
     * @param  list<string>  $args
     * @param  list<int>  $allowedExits
     */
    private function execProcess(array $args, array $allowedExits): ?string
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($args, $descriptors, $pipes);

        if (! is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return is_string($stdout) && in_array($exitCode, $allowedExits, true) ? $stdout : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeJson(string $raw): ?array
    {
        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(...)));
    }
}

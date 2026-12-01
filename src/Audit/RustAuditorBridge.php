<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

use JsonException;

/**
 * Runs the optional compiled Rust static auditor binary when present, and
 * falls back transparently to pure PHP {@see CodeAuditor} when absent.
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
     * @return array{engine: string, files: int, elapsed_ms: float, findings: list<AuditFinding>}
     */
    public function scan(string $root, ?string $category = null, string $engine = 'auto'): array
    {
        if ($engine === 'php' || ($engine === 'auto' && ! $this->available())) {
            return (new CodeAuditor)->scan($root, $category);
        }

        if (! $this->available()) {
            return (new CodeAuditor)->scan($root, $category);
        }

        $rustResult = $this->runRust($root, $category);

        if ($rustResult !== null) {
            return $rustResult;
        }

        return (new CodeAuditor)->scan($root, $category);
    }

    /**
     * @return array{engine: string, files: int, elapsed_ms: float, findings: list<AuditFinding>}|null
     */
    private function runRust(string $root, ?string $category): ?array
    {
        if ($this->binaryPath === null) {
            return null;
        }

        $args = [$this->binaryPath, $root];

        if ($category !== null && $category !== '') {
            $args[] = '--category';
            $args[] = $category;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($args, $descriptors, $pipes);

        if (! is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if (! is_string($stdout) || ($exitCode !== 0 && $exitCode !== 1)) {
            return null;
        }

        try {
            $decoded = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ! is_array($decoded['findings'] ?? null)) {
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
            'elapsed_ms' => is_float($decoded['elapsed_ms'] ?? null) || is_int($decoded['elapsed_ms'] ?? null)
                ? (float) $decoded['elapsed_ms']
                : 0.0,
            'findings' => $findings,
        ];
    }
}

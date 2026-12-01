<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Olgun\PagePerformance\Audit\AuditFinding;
use Olgun\PagePerformance\Audit\RustAuditorBridge;
use Olgun\PagePerformance\Support\EditorLink;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * Static performance auditor for Blade, Livewire, Alpine, and CWV/SEO templates.
 *
 * Uses the optional Rust binary when built, and falls back seamlessly to pure PHP.
 */
final class AuditPerformance extends Command
{
    protected $signature = 'perf:audit
        {path? : Directory or file to audit (defaults to base_path())}
        {--category= : Filter findings by category (blade, livewire, alpine, cwv)}
        {--changed : Audit only git-modified and untracked PHP/Blade files}
        {--engine=auto : Scanner engine to use (auto, php, rust)}
        {--json : Machine-readable JSON output}';

    protected $description = 'Audit Blade, Livewire, Alpine, and SEO/Core Web Vitals templates statically';

    public function handle(): int
    {
        $pathArg = $this->argument('path');
        $target = is_string($pathArg) && $pathArg !== '' ? $pathArg : base_path();

        if (! is_dir($target) && ! is_file($target)) {
            $this->components->error(sprintf('Path does not exist: %s', $target));

            return self::INVALID;
        }

        $categoryArg = $this->option('category');
        $category = is_string($categoryArg) && $categoryArg !== '' ? $categoryArg : null;

        $engineArg = $this->option('engine');
        $engine = is_string($engineArg) && in_array($engineArg, ['auto', 'php', 'rust'], true)
            ? $engineArg
            : 'auto';

        $bridge = RustAuditorBridge::fromConfig();

        if ($engine === 'rust' && ! $bridge->available()) {
            $this->components->error('Rust auditor binary not found. Run bin/build-rust.sh or use --engine=php.');

            return self::FAILURE;
        }

        $explicitFiles = $this->option('changed') === true ? $this->collectChangedFiles($target) : null;

        if ($explicitFiles === []) {
            if ($this->option('json') === true) {
                $this->line(json_encode(['engine' => $engine === 'rust' ? 'rust' : 'php', 'files' => 0, 'elapsed_ms' => 0.0, 'count' => 0, 'findings' => []], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            } else {
                $this->components->info('No modified PHP/Blade files to audit.');
            }

            return self::SUCCESS;
        }

        $result = $bridge->scan($target, $category, $engine, $explicitFiles);

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'engine' => $result['engine'],
                'files' => $result['files'],
                'elapsed_ms' => $result['elapsed_ms'],
                'count' => count($result['findings']),
                'findings' => array_map(static fn (AuditFinding $f): array => $f->toArray(), $result['findings']),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $this->exitCode($result['findings']);
        }

        $this->components->twoColumnDetail('<options=bold>Engine</>', sprintf('%s · %d files in %.2f ms', $result['engine'], $result['files'], $result['elapsed_ms']));

        if ($result['findings'] === []) {
            $this->components->info('No static performance findings.');

            return self::SUCCESS;
        }

        $links = EditorLink::fromConfig($this->supportsHyperlinks());
        $rows = [];

        foreach ($result['findings'] as $idx => $finding) {
            $rows[] = [
                (string) ($idx + 1),
                $finding->severity,
                $finding->category,
                $finding->rule,
                $finding->message,
                $links->render($finding->location()),
            ];
        }

        $this->newLine();
        $this->table(['#', 'sev', 'cat', 'rule', 'finding', 'where'], $rows);

        return $this->exitCode($result['findings']);
    }

    /**
     * @param  list<AuditFinding>  $findings
     */
    private function exitCode(array $findings): int
    {
        foreach ($findings as $finding) {
            if ($finding->severity === 'error') {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function supportsHyperlinks(): bool
    {
        $output = $this->output->getOutput();

        if (! $output instanceof StreamOutput) {
            return false;
        }

        return stream_isatty($output->getStream());
    }

    /**
     * @return list<string>
     */
    private function collectChangedFiles(string $target): array
    {
        $root = is_dir($target) ? $target : dirname($target);
        $cmd = sprintf('git -C %s status --porcelain 2>/dev/null', escapeshellarg($root));
        $output = [];
        $code = 0;
        exec($cmd, $output, $code);

        if ($code !== 0) {
            return [];
        }

        $files = [];

        foreach ($output as $line) {
            if (strlen($line) < 4) {
                continue;
            }

            $rel = trim(substr($line, 3));

            if (str_contains($rel, ' -> ')) {
                $parts = explode(' -> ', $rel);
                $rel = end($parts);
            }

            if (! str_ends_with($rel, '.php')) {
                continue;
            }

            $abs = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.ltrim($rel, DIRECTORY_SEPARATOR);

            if (is_file($abs)) {
                $files[] = $abs;
            }
        }

        return array_values(array_unique($files));
    }
}

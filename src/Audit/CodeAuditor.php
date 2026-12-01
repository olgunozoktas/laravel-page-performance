<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

use Olgun\PagePerformance\Blade\DirectiveParser;
use Olgun\PagePerformance\Blade\FoldSafetyChecker;

/**
 * Pure-PHP static performance auditor for Blade, Livewire, Alpine, and CWV/SEO templates.
 *
 * Reads source text only — needs no database, no HTTP kernel, and no external
 * binary. Always available out of the box on Packagist; optionally accelerated
 * by the compiled Rust scanner via {@see RustAuditorBridge}.
 */
final readonly class CodeAuditor
{
    /**
     * @return array{engine: string, files: int, elapsed_ms: float, findings: list<AuditFinding>}
     */
    public function scan(string $root, ?string $category = null): array
    {
        return $this->scanFiles($root, AuditFileCollector::collect($root), $category);
    }

    /**
     * Scan an explicit list of file paths (e.g. git-changed files for `--changed`).
     *
     * @param  list<string>  $files
     * @return array{engine: string, files: int, elapsed_ms: float, findings: list<AuditFinding>}
     */
    public function scanFiles(string $root, array $files, ?string $category = null): array
    {
        $started = hrtime(true);
        $findings = [];
        $base = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $scanned = 0;

        foreach ($files as $path) {
            if (! is_file($path)) {
                continue;
            }

            $scanned++;
            $relative = str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
            $source = (string) file_get_contents($path);

            foreach ($this->scanSource($relative, $source) as $finding) {
                if ($category !== null && $category !== '' && $finding->category !== $category) {
                    continue;
                }

                $findings[] = $finding;
            }
        }

        usort($findings, static fn (AuditFinding $a, AuditFinding $b): int => [$a->file, $a->line, $a->rule] <=> [$b->file, $b->line, $b->rule]);

        return [
            'engine' => 'php',
            'files' => $scanned,
            'elapsed_ms' => round((hrtime(true) - $started) / 1e6, 2),
            'findings' => $findings,
        ];
    }

    /**
     * @return list<AuditFinding>
     */
    public function scanSource(string $relativePath, string $source): array
    {
        $isBlade = str_ends_with($relativePath, '.blade.php');
        $inPhpClass = str_contains($source, 'extends Component') || str_contains($source, 'new class extends Component');

        // Fast O(1) skip for plain PHP classes (controllers, models, jobs, migrations).
        if (! $isBlade && ! $inPhpClass) {
            return [];
        }

        $findings = [];
        $isComponentFile = $isBlade && (str_contains($relativePath, 'views/components/') || str_starts_with($relativePath, 'components/'));
        $isLivewire = $inPhpClass || str_contains($source, 'wire:');
        $lines = explode("\n", $source);

        // Whole-file checks for Blade components.
        if ($isBlade) {
            $hasMeta = str_contains($source, '@perf') || str_contains($source, '@blaze') || str_contains($source, '@props');

            if ($hasMeta) {
                $parsed = DirectiveParser::parse($source);

                if ($parsed->optimization['fold'] === true) {
                    $reasons = FoldSafetyChecker::unsafeFoldReasons($source);

                    if ($reasons !== []) {
                        $foldLine = self::findLine($lines, '/@(?:blaze|perf)\b/');
                        $findings[] = new AuditFinding(
                            file: $relativePath,
                            line: $foldLine,
                            rule: 'blade-unsafe-fold',
                            category: 'blade',
                            severity: 'error',
                            message: 'fold: true component uses unsafe runtime state: '.$reasons[0],
                            snippet: trim($lines[max(0, $foldLine - 1)] ?? ''),
                        );
                    }
                }

                if ($isComponentFile && array_key_exists('app', $parsed->props)) {
                    $line = self::findLine($lines, '/@props\b/');
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $line,
                        rule: 'blade-app-prop',
                        category: 'blade',
                        severity: 'warn',
                        message: 'Component declares an `app` prop (safe in laravel-page-performance; crashes upstream livewire/blaze).',
                        snippet: trim($lines[max(0, $line - 1)] ?? ''),
                    );
                }
            }

            if ($isComponentFile && str_contains($source, '@aware') && preg_match('/\/\/[^\n]*@aware\b|\/\*[^*]*@aware\b/', $source) === 1) {
                $line = self::findLine($lines, '/@aware\b/');
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $line,
                    rule: 'blade-aware-in-comment',
                    category: 'blade',
                    severity: 'warn',
                    message: '@aware appears inside a PHP comment (safe in laravel-page-performance; fails upstream livewire/blaze view:cache).',
                    snippet: trim($lines[max(0, $line - 1)] ?? ''),
                );
            }
        }

        // Line-oriented checks with cheap str_contains() pre-guards before PCRE2 regexes.
        $loopDepth = 0;
        $inHead = false;
        $hasHeadTag = $isBlade && stripos($source, '<head') !== false;

        foreach ($lines as $i => $line) {
            $n = $i + 1;

            if ($hasHeadTag && str_contains($line, '<')) {
                if (stripos($line, '<head') !== false) {
                    $inHead = true;
                }
                if (stripos($line, '</head>') !== false) {
                    $inHead = false;
                }
            }

            // Track Blade loops for component-in-loop and missing wire:key checks.
            if ($isBlade && str_contains($line, '@for') && preg_match('/@(?:foreach|forelse|for)\s*\(/', $line) === 1) {
                $loopDepth++;

                if ($isLivewire && ! self::blockContains($lines, $i, 6, 'wire:key')) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'lw-foreach-no-key',
                        category: 'livewire',
                        severity: 'error',
                        message: 'Loop in a Livewire view has no wire:key on its child element (causes morph bugs and wrong rows).',
                        snippet: trim($line),
                    );
                }
            }

            if ($isBlade && str_contains($line, '@endfor') && preg_match('/@(?:endforeach|endforelse|endfor)\b/', $line) === 1) {
                $loopDepth = max(0, $loopDepth - 1);
            }

            if ($isBlade && $loopDepth > 0 && str_contains($line, '<x-') && preg_match('/<x-(?!slot\b)([a-zA-Z0-9_.\-:]+)/', $line, $tagMatch) === 1) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'blade-component-in-loop',
                    category: 'blade',
                    severity: 'info',
                    message: sprintf('<x-%s> renders inside a loop — prime candidate for PagePerformance::optimize() compile, memo, or fold.', $tagMatch[1]),
                    snippet: trim($line),
                );
            }

            // Livewire PHP property and attribute rules.
            if ($inPhpClass && str_contains($line, 'public') && preg_match('/^\s*public\s+(\??[\w\\\\|]+)?\s*\$(\w+)/', $line, $m) === 1) {
                $type = trim($m[1], '?');
                $short = $type === '' ? '' : substr((string) strrchr('\\'.$type, '\\'), 1);
                $above = ($i > 0 ? $lines[$i - 1] : '')."\n".($i > 1 ? $lines[$i - 2] : '');
                $locked = str_contains($above, '#[Locked]');

                if (in_array($short, ['Model', 'Collection', 'EloquentCollection'], true)
                    || ($short !== '' && preg_match('/use\s+App\\\\Models\\\\'.preg_quote($short, '/').'\b/', $source) === 1)) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'lw-model-property',
                        category: 'livewire',
                        severity: 'warn',
                        message: 'Public Eloquent model or collection property re-queries via the WRITE connection on hydrate. Prefer an ID + #[Computed].',
                        snippet: trim($line),
                    );
                }

                if (! $locked && stripos($type, 'array') !== false && preg_match('/\barray\b/i', $type) === 1) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'lw-unbounded-array',
                        category: 'livewire',
                        severity: 'warn',
                        message: 'Unlocked public array travels both ways in wire:snapshot on every interaction.',
                        snippet: trim($line),
                    );
                }
            }

            if ($inPhpClass && str_contains($line, '#[Computed') && preg_match('/#\[Computed\s*\([^\]]*\bcache\s*:\s*true\b[^\]]*\)\]/', $line) === 1
                && ! str_contains($line, 'key:')) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'lw-cached-computed-no-key',
                    category: 'livewire',
                    severity: 'error',
                    message: '#[Computed(cache: true)] without key: shares one cached value across all users and tenants.',
                    snippet: trim($line),
                );
            }

            // Livewire Blade directives.
            if ($isBlade && str_contains($line, 'wire:model.live') && preg_match('/wire:model\.live(?!\.debounce)(?![\w.])/', $line) === 1) {
                $above = ($i > 0 ? $lines[$i - 1] : '')."\n".($i > 1 ? $lines[$i - 2] : '');

                if (preg_match('/<(input|textarea)\b/i', $line."\n".$above) === 1) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'lw-live-text-input',
                        category: 'livewire',
                        severity: 'warn',
                        message: 'wire:model.live on a text input fires one request per keystroke. Use .blur, .change, or .live.debounce.300ms.',
                        snippet: trim($line),
                    );
                }
            }

            if ($isBlade && str_contains($line, 'wire:poll') && preg_match('/wire:poll(?![.\w])/', $line) === 1) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'lw-poll-no-interval',
                    category: 'livewire',
                    severity: 'warn',
                    message: 'wire:poll without an interval polls every 2.5s continuously. Add an explicit interval (e.g. .30s) and .visible.',
                    snippet: trim($line),
                );
            }

            // Alpine rules.
            if ($isBlade && str_contains($line, '{{')
                && ! str_contains($line, '@js(') && ! str_contains($line, 'Js::from(')
                && preg_match('/\b(?:x-data|x-init|x-on:[a-z0-9_.\-]+|@[a-z0-9_.\-]+)\s*=\s*"[^"]*\{\{[^}]*\}\}[^"]*"/i', $line) === 1) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'alpine-blade-interpolation',
                    category: 'alpine',
                    severity: 'error',
                    message: 'Blade {{ }} inside an Alpine expression attribute is HTML-escaped, not JS-escaped. Use @js() or data-* with $el.dataset.',
                    snippet: trim($line),
                );
            }

            if ($isBlade && str_contains($line, 'x-for') && preg_match('/\bx-for\s*=/', $line) === 1 && ! str_contains($line, ':key') && ! str_contains($line, 'x-bind:key')) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'alpine-x-for-no-key',
                    category: 'alpine',
                    severity: 'warn',
                    message: 'x-for without :key loses DOM identity on reorder or filter updates.',
                    snippet: trim($line),
                );
            }

            // CWV & SEO template checks.
            if ($isBlade && $inHead && stripos($line, '<script') !== false && preg_match('/<script\b[^>]*\bsrc\s*=/i', $line) === 1
                && preg_match('/\b(?:defer|async)\b|\btype\s*=\s*["\']module["\']/i', $line) !== 1) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'cwv-render-blocking-script',
                    category: 'cwv',
                    severity: 'error',
                    message: 'Render-blocking <script src> in <head> without defer, async, or type="module".',
                    snippet: trim($line),
                );
            }

            if ($isBlade && stripos($line, '<img') !== false && stripos($line, 'fetchpriority') !== false
                && preg_match('/<img\b[^>]*>/i', $line, $imgMatch) === 1
                && preg_match('/\bfetchpriority\s*=\s*["\']high["\']/i', $imgMatch[0]) === 1
                && preg_match('/\bloading\s*=\s*["\']lazy["\']/i', $imgMatch[0]) === 1) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'cwv-lcp-lazy-conflict',
                    category: 'cwv',
                    severity: 'error',
                    message: '<img> combines fetchpriority="high" with loading="lazy", which delays LCP.',
                    snippet: trim($line),
                );
            }

            if ($isBlade && stripos($line, '<link') !== false && stripos($line, 'preload') !== false
                && preg_match('/<link\b[^>]*\brel\s*=\s*["\']preload["\'][^>]*\bas\s*=\s*["\']font["\'][^>]*>/i', $line, $linkMatch) === 1
                && preg_match('/\bcrossorigin\b/i', $linkMatch[0]) !== 1) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'cwv-font-preload-no-crossorigin',
                    category: 'cwv',
                    severity: 'error',
                    message: 'Font preload lacks crossorigin attribute and will trigger a duplicate font download.',
                    snippet: trim($line),
                );
            }
        }

        // Class-based Blade component detection.
        if (! $isBlade && str_contains($source, 'Illuminate\\View\\Component')
            && preg_match('/extends\s+(?:\\\\Illuminate\\\\View\\\\)?Component\b/', $source) === 1) {
            $classLine = self::findLine($lines, '/class\s+\w+/');
            $findings[] = new AuditFinding(
                file: $relativePath,
                line: $classLine,
                rule: 'blade-class-component',
                category: 'blade',
                severity: 'info',
                message: 'Class-based Blade component cannot be compiled to a fast anonymous function. Convert to an anonymous component if hot.',
                snippet: trim($lines[max(0, $classLine - 1)] ?? ''),
            );
        }

        foreach (ExtendedCodeRules::scan($relativePath, $source, $lines, $isBlade, $inPhpClass) as $extra) {
            $findings[] = $extra;
        }

        return $findings;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function findLine(array $lines, string $pattern): int
    {
        foreach ($lines as $i => $line) {
            if (preg_match($pattern, $line) === 1) {
                return $i + 1;
            }
        }

        return 1;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function blockContains(array $lines, int $startIdx, int $window, string $needle): bool
    {
        $end = min(count($lines) - 1, $startIdx + $window);

        for ($i = $startIdx; $i <= $end; $i++) {
            if (str_contains($lines[$i], $needle)) {
                return true;
            }
        }

        return false;
    }
}

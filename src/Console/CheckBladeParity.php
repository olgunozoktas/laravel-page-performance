<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Component;
use Illuminate\View\Factory as ViewFactory;
use Olgun\PagePerformance\PagePerformance;
use Olgun\PagePerformance\SessionGuardHelper;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders one or more URLs with the Blade optimizer OFF (standard Blade) and ON,
 * normalizes volatile per-request tokens (CSRF, Livewire snapshot/id, nonces,
 * plus the app's `parity_ignore_patterns`), and reports the exact first byte
 * difference of every page.
 */
final class CheckBladeParity extends Command
{
    protected $signature = 'perf:blade-parity
        {urls* : One or more URLs or paths to compare (e.g. / /dashboard)}
        {--as= : Sign in as this local user (id or email) through the configured session guard}
        {--host= : Request host (for multi-tenant apps)}
        {--ignore-whitespace : Collapse inter-tag whitespace differences (default is strict byte-for-byte)}
        {--ignore-comments : Remove plain HTML comments; keep Livewire <!--[if ...]--> and <!--[endif]--> markers}
        {--json : Machine-readable JSON output}';

    protected $description = 'Compare rendered HTML byte-for-byte between standard Blade and the Blade optimizer';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->components->error('perf:blade-parity clears compiled views and makes requests. It will not run in production.');

            return self::FAILURE;
        }

        $rawUrls = $this->argument('urls');
        $urls = is_array($rawUrls) ? array_values(array_filter($rawUrls, is_string(...))) : [];

        if ($urls === []) {
            $this->components->error('Pass at least one URL or path to compare.');

            return self::INVALID;
        }

        $actor = $this->actor();
        $hostOption = $this->option('host');
        $configuredHost = config('page-performance.host');
        $defaultHost = is_string($hostOption) && $hostOption !== ''
            ? $hostOption
            : (is_string($configuredHost) && $configuredHost !== '' ? $configuredHost : null);
        $ignoreWhitespace = $this->option('ignore-whitespace') === true;
        $ignoreComments = $this->option('ignore-comments') === true;
        $minifyWhitespace = PagePerformance::optimize()->shouldMinifyWhitespace();
        $ignorePatterns = ParityIgnorePatterns::fromConfig(config('page-performance.parity_ignore_patterns', []));

        $wasEnabled = PagePerformance::isEnabled();
        $defaultGuard = Auth::getDefaultDriver();
        $resetter = ParityRequestResetter::captureBaseline($this->laravel);
        $results = [];

        try {
            foreach ($urls as $url) {
                [$path, $host] = $this->parseTarget($url, $defaultHost);

                PagePerformance::disable();
                PagePerformance::flushState();
                $this->clearViewCaches();
                [$bladeStatus, $bladeRaw] = $this->renderUrl($path, $host, $actor, $defaultGuard, $resetter);

                PagePerformance::enable();
                PagePerformance::flushState();
                $this->clearViewCaches();
                [$optStatus, $optRaw] = $this->renderUrl($path, $host, $actor, $defaultGuard, $resetter);

                $bladeNorm = self::normalizeHtml($bladeRaw, $ignoreWhitespace, $ignoreComments, $ignorePatterns->valid);
                $optNorm = self::normalizeHtml($optRaw, $ignoreWhitespace, $ignoreComments, $ignorePatterns->valid);

                $equal = $bladeStatus === $optStatus && $bladeNorm === $optNorm;
                $diff = $equal ? null : self::firstDiff($bladeNorm, $optNorm);

                $results[] = [
                    'url' => $url,
                    'equal' => $equal,
                    'blade_status' => $bladeStatus,
                    'optimized_status' => $optStatus,
                    'blade_bytes' => strlen($bladeNorm),
                    'optimized_bytes' => strlen($optNorm),
                    'first_diff_offset' => $diff['offset'] ?? null,
                    'first_diff_line' => $diff['line'] ?? null,
                    'blade_excerpt' => $diff['expected'] ?? null,
                    'optimized_excerpt' => $diff['actual'] ?? null,
                ];
            }
        } finally {
            SessionGuardHelper::reset($defaultGuard);

            if ($wasEnabled) {
                PagePerformance::enable();
            } else {
                PagePerformance::disable();
            }

            PagePerformance::flushState();
        }

        $passed = ! in_array(false, array_column($results, 'equal'), true);

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'passed' => $passed,
                'ignore_whitespace' => $ignoreWhitespace,
                'ignore_comments' => $ignoreComments,
                'minify_whitespace' => $minifyWhitespace,
                'ignore_patterns' => count($ignorePatterns->valid),
                'invalid_ignore_patterns' => $ignorePatterns->invalid,
                'results' => $results,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $passed ? self::SUCCESS : self::FAILURE;
        }

        foreach ($ignorePatterns->invalid as $invalidPattern) {
            $this->components->warn(sprintf('Skipped parity_ignore_patterns entry %s: it is not a valid regex => replacement string pair.', json_encode($invalidPattern, JSON_UNESCAPED_SLASHES)));
        }

        $this->renderTable($results, $passed, $ignoreWhitespace, $ignoreComments, count($ignorePatterns->valid));

        if (! $passed && $minifyWhitespace && (! $ignoreComments || ! $ignoreWhitespace)) {
            $this->components->warn('minifyWhitespace(true) removes plain HTML comments and inter-tag whitespace. Run again with --ignore-whitespace --ignore-comments to compare the markup only.');
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Normalize volatile per-request tokens so strict byte comparisons focus on real markup diffs.
     *
     * `$ignoreComments` removes plain `<!-- ... -->` comments with the same rule as
     * `BladeWhitespaceCompactor` (Livewire `<!--[if ...` and `<!--[endif]-->` markers stay).
     * `$extraPatterns` are validated `regex => replacement` pairs (see `ParityIgnorePatterns`).
     *
     * @param  array<string, string>  $extraPatterns
     */
    public static function normalizeHtml(
        string $html,
        bool $ignoreWhitespace = false,
        bool $ignoreComments = false,
        array $extraPatterns = [],
    ): string {
        $patterns = [
            '/(<input\b[^>]*\bname=["\']_token["\'][^>]*\bvalue=["\'])[^"\']*(["\'])/i' => '$1__CSRF__$2',
            '/(<input\b[^>]*\bvalue=["\'])[^"\']*(["\'][^>]*\bname=["\']_token["\'])/i' => '$1__CSRF__$2',
            '/(<meta\b[^>]*\bname=["\']csrf-token["\'][^>]*\bcontent=["\'])[^"\']*(["\'])/i' => '$1__CSRF__$2',
            '/(<meta\b[^>]*\bcontent=["\'])[^"\']*(["\'][^>]*\bname=["\']csrf-token["\'])/i' => '$1__CSRF__$2',
            '/\bwire:snapshot=(["\'])[^"\']*\1/' => 'wire:snapshot="__WIRE_SNAPSHOT__"',
            '/\bwire:id=(["\'])[^"\']*\1/' => 'wire:id="__WIRE_ID__"',
            '/\bnonce=(["\'])[^"\']*\1/i' => 'nonce="__NONCE__"',
        ];

        $normalized = $html;

        foreach ($patterns as $pattern => $replacement) {
            $normalized = preg_replace($pattern, $replacement, $normalized) ?? $normalized;
        }

        if ($ignoreComments && str_contains($normalized, '<!--')) {
            $normalized = preg_replace('/<!--(?!\[if\b)(?!\[endif\]).*?-->/s', '', $normalized) ?? $normalized;
        }

        foreach ($extraPatterns as $pattern => $replacement) {
            set_error_handler(static fn (): bool => true);

            try {
                $normalized = preg_replace($pattern, $replacement, $normalized) ?? $normalized;
            } finally {
                restore_error_handler();
            }
        }

        if ($ignoreWhitespace) {
            $normalized = str_replace("\r\n", "\n", $normalized);
            $normalized = preg_replace('/>\s+</', '><', $normalized) ?? $normalized;
            $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
            $normalized = trim($normalized);
        }

        return $normalized;
    }

    /**
     * Locate the exact byte offset, 1-based line number, and surrounding excerpts of the first difference.
     *
     * @return array{offset: int, line: int, expected: string, actual: string}|null
     */
    public static function firstDiff(string $expected, string $actual): ?array
    {
        if ($expected === $actual) {
            return null;
        }

        $minLen = min(strlen($expected), strlen($actual));
        $offset = strspn($expected ^ $actual, "\0");

        if ($offset > $minLen) {
            $offset = $minLen;
        }

        $line = substr_count($expected, "\n", 0, $offset) + 1;
        $start = max(0, $offset - 40);

        return [
            'offset' => $offset,
            'line' => $line,
            'expected' => substr($expected, $start, 100),
            'actual' => substr($actual, $start, 100),
        ];
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function parseTarget(string $url, ?string $defaultHost): array
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            $parsedPath = parse_url($url, PHP_URL_PATH);
            $parsedQuery = parse_url($url, PHP_URL_QUERY);
            $parsedHost = parse_url($url, PHP_URL_HOST);

            $path = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';

            if (is_string($parsedQuery) && $parsedQuery !== '') {
                $path .= '?'.$parsedQuery;
            }

            return [$path, $defaultHost ?? (is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : null)];
        }

        return [str_starts_with($url, '/') ? $url : '/'.$url, $defaultHost];
    }

    private function clearViewCaches(): void
    {
        $this->callSilent('view:clear');
        Component::flushCache();

        /** @var ViewFactory $view */
        $view = app('view');
        $view->flushFinderCache();
        $view->flushState();
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function renderUrl(
        string $path,
        ?string $host,
        ?Authenticatable $actor,
        string $defaultGuard,
        ParityRequestResetter $resetter,
    ): array {
        $resetter->prepareRender($this->laravel, $defaultGuard);

        $server = $host !== null ? ['HTTP_HOST' => $host] : [];
        $request = Request::create($path, 'GET', server: $server);

        if ($actor instanceof Authenticatable) {
            SessionGuardHelper::authenticate($request, $actor);
        }

        /** @var Kernel $kernel */
        $kernel = resolve(Kernel::class);
        $response = null;

        try {
            /** @var Response $response */
            $response = $kernel->handle($request);
            $status = $response->getStatusCode();
            $content = $response->getContent();
        } finally {
            $resetter->afterRender($this->laravel, $kernel, $request, $response, $defaultGuard);
        }

        return [$status, is_string($content) ? $content : ''];
    }

    private function actor(): ?Authenticatable
    {
        $as = $this->option('as');

        if (! is_string($as) || $as === '') {
            return null;
        }

        $user = SessionGuardHelper::resolveActor($as);

        if (! $user instanceof Authenticatable) {
            $this->components->warn(sprintf('No user matched "%s" through the configured provider. Comparing as guest.', $as));
        }

        return $user;
    }

    /**
     * @param  list<array{url: string, equal: bool, blade_status: int, optimized_status: int, blade_bytes: int, optimized_bytes: int, first_diff_offset: ?int, first_diff_line: ?int, blade_excerpt: ?string, optimized_excerpt: ?string}>  $results
     */
    private function renderTable(array $results, bool $passed, bool $ignoreWhitespace, bool $ignoreComments, int $patternCount): void
    {
        $rows = [];

        foreach ($results as $row) {
            $status = $row['equal']
                ? '<fg=green>PASS</>'
                : sprintf('<fg=red>DIFF</> (offset %s, line %s)', (string) ($row['first_diff_offset'] ?? '-'), (string) ($row['first_diff_line'] ?? '-'));

            $rows[] = [
                $row['url'],
                $status,
                sprintf('%d / %d', $row['blade_status'], $row['optimized_status']),
                sprintf('%d / %d B', $row['blade_bytes'], $row['optimized_bytes']),
            ];
        }

        $this->table(['url', 'parity', 'status (blade/opt)', 'size (blade/opt)'], $rows);

        foreach ($results as $row) {
            if ($row['equal']) {
                continue;
            }

            $this->components->error(sprintf(
                'First diff on %s (byte %d, line %d):',
                $row['url'],
                $row['first_diff_offset'] ?? 0,
                $row['first_diff_line'] ?? 0,
            ));
            $this->line('  blade:     '.json_encode($row['blade_excerpt'] ?? '', JSON_UNESCAPED_SLASHES));
            $this->line('  optimized: '.json_encode($row['optimized_excerpt'] ?? '', JSON_UNESCAPED_SLASHES));
        }

        if ($passed) {
            $modes = [$ignoreWhitespace ? 'whitespace-insensitive' : 'strict byte-for-byte'];

            if ($ignoreComments) {
                $modes[] = 'HTML comments ignored';
            }

            if ($patternCount > 0) {
                $modes[] = sprintf('%d custom ignore pattern(s)', $patternCount);
            }

            $this->components->info(sprintf('All %d URL(s) matched (%s parity).', count($results), implode(', ', $modes)));
        }
    }
}

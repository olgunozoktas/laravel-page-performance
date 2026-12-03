<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

use PhpToken;

/**
 * Token-verified static performance rules for plain PHP application classes
 * (Controllers, Models, Jobs, Actions, Services, Repositories).
 *
 * Pattern: **Strategy / Rule Module** plugged into {@see CodeAuditor}.
 *
 * Rules:
 * 1. `php-query-in-loop`: DB/Eloquent read or write inside a loop (bulk `whereIn`/`upsert`/`insert` or eager load).
 * 2. `php-cache-in-loop`: Cache read/write inside a loop (`Cache::many()` / `Cache::memo()`).
 * 3. `php-http-in-loop`: Outbound `Http::` request inside a loop (`Http::pool()`).
 * 4. `php-unbounded-get`: Unbounded `::all()` in controllers/services/actions.
 * 5. `php-collection-count`: `->get()->count()` / `::all()->count()` instead of SQL `->count()`.
 * 6. `php-env-outside-config`: `env()` called outside `config/` (returns null under `config:cache`).
 * 7. `php-job-missing-without-relations`: `ShouldQueue` job using `SerializesModels` without `#[WithoutRelations]`.
 */
final readonly class PhpCodeRules
{
    /** @var array<string, true> */
    private const array LOOP_DB_STATIC_METHODS = [
        'find' => true,
        'findOrFail' => true,
        'findMany' => true,
        'where' => true,
        'whereIn' => true,
        'first' => true,
        'firstOrCreate' => true,
        'firstOrFail' => true,
        'updateOrCreate' => true,
        'create' => true,
        'insert' => true,
        'table' => true,
        'select' => true,
        'statement' => true,
    ];

    /** @var array<string, true> */
    private const array LOOP_DB_INSTANCE_METHODS = [
        'save' => true,
        'update' => true,
        'delete' => true,
        'forceDelete' => true,
        'fresh' => true,
        'refresh' => true,
    ];

    /** @var array<string, true> */
    private const array CACHE_METHODS = [
        'get' => true,
        'put' => true,
        'remember' => true,
        'rememberForever' => true,
        'has' => true,
        'forget' => true,
        'add' => true,
    ];

    /** @var array<string, true> */
    private const array HTTP_METHODS = [
        'get' => true,
        'post' => true,
        'put' => true,
        'patch' => true,
        'delete' => true,
        'head' => true,
        'send' => true,
    ];

    /**
     * @return list<AuditFinding>
     */
    public static function scan(string $relativePath, string $source): array
    {
        if (str_ends_with($relativePath, '.blade.php') || ! str_contains($source, '<?php')) {
            return [];
        }

        $findings = [];
        $lines = explode("\n", $source);
        $tokens = array_values(PhpToken::tokenize($source));
        $count = count($tokens);
        $isConfigFile = str_starts_with($relativePath, 'config/') || str_contains($relativePath, '/config/');
        $isMigrationOrSeeder = str_contains($relativePath, 'migrations/') || str_contains($relativePath, 'seeders/');

        self::scanJobRelations($relativePath, $source, $lines, $findings);

        // Track brace-scoped loop nesting via a lightweight brace stack.
        $braceDepth = 0;
        /** @var list<int> $loopEndDepths */
        $loopEndDepths = [];
        $pendingLoopHeader = false;
        $parenDepth = 0;
        $headerParenBase = 0;

        /** @var array<string, true> $reported */
        $reported = [];

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];

            if ($tok->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            if ($tok->is([T_FOREACH, T_FOR, T_WHILE, T_DO])) {
                if ($tok->is(T_DO)) {
                    $pendingLoopHeader = true;
                    $headerParenBase = -1;
                } else {
                    $pendingLoopHeader = true;
                    $headerParenBase = $parenDepth;
                }

                continue;
            }

            if ($tok->text === '(') {
                $parenDepth++;

                continue;
            }

            if ($tok->text === ')') {
                $parenDepth = max(0, $parenDepth - 1);

                continue;
            }

            if ($tok->text === '{' || $tok->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braceDepth++;

                if ($pendingLoopHeader && ($headerParenBase === -1 || $parenDepth === $headerParenBase)) {
                    $loopEndDepths[] = $braceDepth;
                    $pendingLoopHeader = false;
                }

                continue;
            }

            if ($tok->text === '}') {
                if ($loopEndDepths !== [] && end($loopEndDepths) === $braceDepth) {
                    array_pop($loopEndDepths);
                }

                $braceDepth = max(0, $braceDepth - 1);

                continue;
            }

            $inLoop = $loopEndDepths !== [];
            $line = $tok->line;

            // 6. php-env-outside-config
            if (! $isConfigFile && $tok->is(T_STRING) && strtolower($tok->text) === 'env') {
                $prev = self::prevSig($tokens, $i - 1);
                $next = self::nextSig($tokens, $i + 1);

                if (
                    $next !== null
                    && $tokens[$next]->text === '('
                    && ($prev === null || ! $tokens[$prev]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION]))
                ) {
                    self::addUnique($findings, $reported, new AuditFinding(
                        file: $relativePath,
                        line: $line,
                        rule: 'php-env-outside-config',
                        category: 'config',
                        severity: 'error',
                        message: 'env() called outside config/ returns null once `php artisan config:cache` is active. Read via config() instead.',
                        snippet: trim($lines[$line - 1] ?? ''),
                    ));
                }
            }

            // Static calls: Class::method(
            if ($tok->is(T_DOUBLE_COLON)) {
                $classIdx = self::prevSig($tokens, $i - 1);
                $methodIdx = self::nextSig($tokens, $i + 1);
                $openIdx = $methodIdx !== null ? self::nextSig($tokens, $methodIdx + 1) : null;

                if ($classIdx !== null && $methodIdx !== null && $openIdx !== null && $tokens[$methodIdx]->is(T_STRING) && $tokens[$openIdx]->text === '(') {
                    $className = $tokens[$classIdx]->text;
                    $method = $tokens[$methodIdx]->text;

                    // 5. php-collection-count: Model::all()->count()
                    if ($method === 'all') {
                        $lineText = $lines[$line - 1] ?? '';

                        if (preg_match('/::all\s*\(\s*\)\s*->\s*count\s*\(\s*\)/', $lineText) === 1) {
                            self::addUnique($findings, $reported, new AuditFinding(
                                file: $relativePath,
                                line: $line,
                                rule: 'php-collection-count',
                                category: 'database',
                                severity: 'warn',
                                message: '::all()->count() hydrates every row into PHP memory just to count. Use ::count() in SQL instead.',
                                snippet: trim($lineText),
                            ));
                        } elseif (! $isMigrationOrSeeder && ! in_array($className, ['Arr', 'Config', 'Session', 'Request', 'Cookie', 'Cache', 'Route', 'Schema', 'Gate'], true)) {
                            // 4. php-unbounded-get
                            self::addUnique($findings, $reported, new AuditFinding(
                                file: $relativePath,
                                line: $line,
                                rule: 'php-unbounded-get',
                                category: 'database',
                                severity: 'warn',
                                message: sprintf('%s::all() loads the entire table into memory without limit/select. Prefer select(), paginate(), or cursor()/chunkById().', $className),
                                snippet: trim($lineText),
                            ));
                        }
                    }

                    // 2. php-cache-in-loop
                    if ($inLoop && $className === 'Cache' && isset(self::CACHE_METHODS[$method])) {
                        self::addUnique($findings, $reported, new AuditFinding(
                            file: $relativePath,
                            line: $line,
                            rule: 'php-cache-in-loop',
                            category: 'cache',
                            severity: 'warn',
                            message: sprintf('Cache::%s() inside a loop causes per-item cache round-trips. Batch with Cache::many() or memoize with Cache::memo().', $method),
                            snippet: trim($lines[$line - 1] ?? ''),
                        ));
                    }

                    // 3. php-http-in-loop
                    if ($inLoop && $className === 'Http' && isset(self::HTTP_METHODS[$method])) {
                        self::addUnique($findings, $reported, new AuditFinding(
                            file: $relativePath,
                            line: $line,
                            rule: 'php-http-in-loop',
                            category: 'network',
                            severity: 'error',
                            message: sprintf('Http::%s() inside a loop runs sequential network round-trips. Batch concurrently with Http::pool().', $method),
                            snippet: trim($lines[$line - 1] ?? ''),
                        ));
                    }

                    // 1. php-query-in-loop (static DB/Model calls)
                    if (
                        $inLoop
                        && ! $isMigrationOrSeeder
                        && isset(self::LOOP_DB_STATIC_METHODS[$method])
                        && ! in_array($className, ['Arr', 'Str', 'Collection', 'Cache', 'Http', 'Carbon', 'Route', 'View', 'Config', 'Session', 'File', 'Storage', 'Log', 'Event'], true)
                    ) {
                        self::addUnique($findings, $reported, new AuditFinding(
                            file: $relativePath,
                            line: $line,
                            rule: 'php-query-in-loop',
                            category: 'database',
                            severity: 'error',
                            message: sprintf('%s::%s() inside a loop triggers N+1 queries or per-row writes. Batch with whereIn(), upsert(), insert(), or eager-load with().', $className, $method),
                            snippet: trim($lines[$line - 1] ?? ''),
                        ));
                    }
                }
            }

            // Instance method calls: ->method(
            if ($tok->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                $methodIdx = self::nextSig($tokens, $i + 1);
                $openIdx = $methodIdx !== null ? self::nextSig($tokens, $methodIdx + 1) : null;

                if ($methodIdx !== null && $openIdx !== null && $tokens[$methodIdx]->is(T_STRING) && $tokens[$openIdx]->text === '(') {
                    $method = $tokens[$methodIdx]->text;
                    $lineText = $lines[$line - 1] ?? '';

                    // 5. php-collection-count: ->get()->count()
                    if ($method === 'get' && preg_match('/->\s*get\s*\([^)]*\)\s*->\s*count\s*\(\s*\)/', $lineText) === 1) {
                        self::addUnique($findings, $reported, new AuditFinding(
                            file: $relativePath,
                            line: $line,
                            rule: 'php-collection-count',
                            category: 'database',
                            severity: 'warn',
                            message: '->get()->count() hydrates all matching rows into PHP before counting. Replace with ->count() or withCount().',
                            snippet: trim($lineText),
                        ));
                    }

                    // 1. php-query-in-loop (instance writes inside loop)
                    if ($inLoop && ! $isMigrationOrSeeder && isset(self::LOOP_DB_INSTANCE_METHODS[$method])) {
                        self::addUnique($findings, $reported, new AuditFinding(
                            file: $relativePath,
                            line: $line,
                            rule: 'php-query-in-loop',
                            category: 'database',
                            severity: 'error',
                            message: sprintf('->%s() inside a loop issues one SQL write/query per iteration. Batch with bulk update/upsert/delete.', $method),
                            snippet: trim($lineText),
                        ));
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<AuditFinding>  $findings
     */
    private static function scanJobRelations(string $relativePath, string $source, array $lines, array &$findings): void
    {
        if (! str_contains($source, 'ShouldQueue') || ! str_contains($source, 'SerializesModels')) {
            return;
        }

        if (str_contains($source, 'WithoutRelations') || str_contains($source, 'withoutRelations(')) {
            return;
        }

        foreach ($lines as $idx => $line) {
            if (str_contains($line, 'SerializesModels') && str_contains($line, 'use ')) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $idx + 1,
                    rule: 'php-job-missing-without-relations',
                    category: 'queue',
                    severity: 'warn',
                    message: 'Queued job uses SerializesModels without #[WithoutRelations] (loaded Eloquent relations bloat queue payloads and re-query on unserialize).',
                    snippet: trim($line),
                );

                return;
            }
        }
    }

    /**
     * @param  list<AuditFinding>  $findings
     * @param  array<string, true>  $reported
     */
    private static function addUnique(array &$findings, array &$reported, AuditFinding $finding): void
    {
        $key = $finding->rule.':'.$finding->line;

        if (isset($reported[$key])) {
            return;
        }

        $reported[$key] = true;
        $findings[] = $finding;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function nextSig(array $tokens, int $start): ?int
    {
        $count = count($tokens);

        for ($i = $start; $i < $count; $i++) {
            if (! $tokens[$i]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function prevSig(array $tokens, int $start): ?int
    {
        for ($i = $start; $i >= 0; $i--) {
            if (! $tokens[$i]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                return $i;
            }
        }

        return null;
    }
}

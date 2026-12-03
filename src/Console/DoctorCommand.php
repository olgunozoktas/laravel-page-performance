<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * Inspects Laravel runtime caches, OPcache/JIT settings, cache/session/queue
 * drivers, and Eloquent safeguards in a single actionable readiness report.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'perf:doctor
        {--strict : Exit non-zero if any check reports fail or warn}
        {--json : Output checks as machine-readable JSON}';

    protected $description = 'Audit Laravel caches, OPcache, queue/session/cache drivers, and Eloquent safeguards';

    public function handle(): int
    {
        $checks = $this->runChecks();

        $fails = 0;
        $warns = 0;

        foreach ($checks as $check) {
            if ($check['status'] === 'fail') {
                $fails++;
            } elseif ($check['status'] === 'warn') {
                $warns++;
            }
        }

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'environment' => app()->environment(),
                'php_version' => PHP_VERSION,
                'summary' => [
                    'total' => count($checks),
                    'pass' => count($checks) - $fails - $warns,
                    'warn' => $warns,
                    'fail' => $fails,
                ],
                'checks' => $checks,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $this->exitCode($fails, $warns);
        }

        $this->components->twoColumnDetail('<options=bold>Environment</>', sprintf('%s · PHP %s', app()->environment(), PHP_VERSION));
        $this->newLine();

        $rows = [];

        foreach ($checks as $check) {
            $badge = match ($check['status']) {
                'pass' => '<fg=green>PASS</>',
                'warn' => '<fg=yellow>WARN</>',
                default => '<fg=red>FAIL</>',
            };
            $rows[] = [$badge, $check['name'], $check['value'], $check['advice']];
        }

        $this->table(['status', 'check', 'current', 'advice'], $rows);

        if ($fails === 0 && $warns === 0) {
            $this->components->info('All runtime performance checks passed.');
        } else {
            $this->components->warn(sprintf('%d fail(s), %d warning(s) found.', $fails, $warns));
        }

        return $this->exitCode($fails, $warns);
    }

    /**
     * @return list<array{name: string, status: 'pass'|'warn'|'fail', value: string, advice: string}>
     */
    public function runChecks(): array
    {
        $isProd = app()->isProduction();
        $debug = config()->boolean('app.debug', false);
        $cacheDriver = config()->string('cache.default', 'file');
        $sessionDriver = config()->string('session.driver', 'file');
        $queueDriver = config()->string('queue.default', 'sync');

        $checks = [
            [
                'name' => 'app.debug',
                'status' => $isProd && $debug ? 'fail' : 'pass',
                'value' => $debug ? 'true' : 'false',
                'advice' => $isProd && $debug ? 'Set APP_DEBUG=false in production (leaks traces & disables optimizations).' : 'OK',
            ],
            [
                'name' => 'config:cache',
                'status' => app()->configurationIsCached() ? 'pass' : ($isProd ? 'fail' : 'warn'),
                'value' => app()->configurationIsCached() ? 'cached' : 'not cached',
                'advice' => app()->configurationIsCached() ? 'OK' : 'Run `php artisan config:cache` in production builds.',
            ],
            [
                'name' => 'route:cache',
                'status' => app()->routesAreCached() ? 'pass' : ($isProd ? 'fail' : 'warn'),
                'value' => app()->routesAreCached() ? 'cached' : 'not cached',
                'advice' => app()->routesAreCached() ? 'OK' : 'Run `php artisan route:cache` in production builds.',
            ],
            [
                'name' => 'event:cache',
                'status' => app()->eventsAreCached() ? 'pass' : ($isProd ? 'warn' : 'pass'),
                'value' => app()->eventsAreCached() ? 'cached' : 'not cached',
                'advice' => app()->eventsAreCached() ? 'OK' : 'Run `php artisan event:cache` to skip listener discovery on boot.',
            ],
            $this->checkOpcache($isProd),
            [
                'name' => 'cache.default',
                'status' => in_array($cacheDriver, ['file', 'array', 'null'], true) ? ($isProd ? 'warn' : 'pass') : 'pass',
                'value' => $cacheDriver,
                'advice' => in_array($cacheDriver, ['file', 'array', 'null'], true)
                    ? 'Prefer redis/memcached/valkey (plus Cache::memo() for repeated per-request reads).'
                    : 'OK',
            ],
            [
                'name' => 'session.driver',
                'status' => $sessionDriver === 'file' && $isProd ? 'warn' : 'pass',
                'value' => $sessionDriver,
                'advice' => $sessionDriver === 'file' ? 'Prefer redis/cookie/database over file sessions under concurrency.' : 'OK',
            ],
            [
                'name' => 'queue.default',
                'status' => $queueDriver === 'sync' ? ($isProd ? 'fail' : 'warn') : 'pass',
                'value' => $queueDriver,
                'advice' => $queueDriver === 'sync' ? 'Sync queue blocks HTTP responses. Use redis/database/sqs workers.' : 'OK',
            ],
            [
                'name' => 'Model::preventLazyLoading',
                'status' => (! $isProd && ! Model::preventsLazyLoading()) ? 'warn' : 'pass',
                'value' => Model::preventsLazyLoading() ? 'enabled' : 'disabled',
                'advice' => (! $isProd && ! Model::preventsLazyLoading())
                    ? 'Enable Model::preventLazyLoading(! app()->isProduction()) in AppServiceProvider to catch N+1 relations early.'
                    : 'OK',
            ],
        ];

        return $checks;
    }

    /**
     * @return array{name: string, status: 'pass'|'warn'|'fail', value: string, advice: string}
     */
    private function checkOpcache(bool $isProd): array
    {
        $enabled = function_exists('opcache_get_status') && is_array(@opcache_get_status(false));
        $validate = (string) ini_get('opcache.validate_timestamps');
        $interned = (int) ini_get('opcache.interned_strings_buffer');

        if (! $enabled) {
            return [
                'name' => 'opcache',
                'status' => $isProd ? 'fail' : 'warn',
                'value' => 'disabled',
                'advice' => 'Enable Zend OPcache (opcache.enable=1) for 2-4x faster PHP execution.',
            ];
        }

        if ($isProd && $validate !== '0' && $validate !== '') {
            return [
                'name' => 'opcache',
                'status' => 'warn',
                'value' => sprintf('enabled (validate_timestamps=%s, interned=%dMB)', $validate, $interned),
                'advice' => 'Set opcache.validate_timestamps=0 in immutable production deployments.',
            ];
        }

        return [
            'name' => 'opcache',
            'status' => 'pass',
            'value' => sprintf('enabled (validate_timestamps=%s, interned=%dMB)', $validate === '' ? '0' : $validate, $interned),
            'advice' => 'OK',
        ];
    }

    private function exitCode(int $fails, int $warns): int
    {
        if ($fails > 0) {
            return self::FAILURE;
        }

        if ($this->option('strict') === true && $warns > 0) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

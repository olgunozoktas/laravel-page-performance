<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Verifies whether an anonymous Blade component is safe to compile or fold.
 *
 * Shared by the compile-time folder AND `perf:audit` so static findings and
 * runtime safety decisions can never drift apart.
 */
final readonly class FoldSafetyChecker
{
    /**
     * Patterns that depend on request, user, session, locale, time, randomness,
     * database, or side-effect stacks — folding any of these would bake stale
     * or cross-user HTML into the compiled template.
     *
     * @var array<string, string> pattern => human-readable reason
     */
    private const array UNSAFE_FOLD_PATTERNS = [
        '/@(?:auth|guest|can|cannot|canany)\b/' => 'authorization/auth directive depends on the current user',
        '/\bauth\s*\(|\bAuth::/' => 'auth() or Auth:: depends on the current user',
        '/\bsession\s*\(|\bSession::/' => 'session() or Session:: depends on the active session',
        '/\brequest\s*\(|\bRequest::/' => 'request() or Request:: depends on the incoming HTTP request',
        '/@csrf\b|\bcsrf_token\s*\(|\bcsrf_field\s*\(/' => 'CSRF token is per-session and must never be folded',
        '/\$errors\b|@error\s*\(/' => 'validation $errors bag is per-request',
        '/\bold\s*\(/' => 'old() reads flashed session input',
        '/@(?:once|push|pushOnce|pushIf|prepend|prependOnce)\b/' => 'stack/once directive has per-request side effects',
        '/<livewire:|@livewire\b/' => 'Livewire component mounts carry per-request snapshots',
        '/\b(?:now|today|time|date)\s*\(|\bCarbon::/' => 'time-dependent call produces stale output if folded',
        '/\b(?:rand|mt_rand|random_int|random_bytes|uniqid)\s*\(|\bStr::(?:random|uuid|ulid)\s*\(/' => 'random or unique id call would freeze one value forever',
        '/\b(?:route|url|action|asset)\s*\(/' => 'URL helper depends on runtime host/scheme or current request',
        '/\b(?:__|trans|trans_choice)\s*\(|@lang\s*\(|->getLocale\s*\(/' => 'translation/locale helper depends on the active locale',
        '/\bDB::/' => 'database query must not run at view compile time',
        '/\$component\b/' => '$component is not available in compiled anonymous components',
    ];

    /**
     * Patterns that prevent even standard compiled-function optimization.
     *
     * @var array<string, string>
     */
    private const array UNSAFE_COMPILE_PATTERNS = [
        '/\$component\b/' => 'reads $component, which only exists in standard Blade component rendering',
    ];

    public static function isSafeToCompile(string $source): bool
    {
        return self::compileBlockers($source) === [];
    }

    /**
     * @return list<string>
     */
    public static function compileBlockers(string $source): array
    {
        $stripped = self::stripComments($source);
        $reasons = [];

        foreach (self::UNSAFE_COMPILE_PATTERNS as $pattern => $reason) {
            if (preg_match($pattern, $stripped) === 1) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }

    /** Directives owned by this optimizer that are safe/meta during folding. */
    private const array SAFE_OWN_DIRECTIVES = [
        'perf' => true,
        'blaze' => true,
        'unblaze' => true,
        'endunblaze' => true,
        'perfSpeculationRules' => true,
        'bladeSpeculationRules' => true,
    ];

    /**
     * @param  list<string>  $customDirectives
     */
    public static function isSafeToFold(string $source, array $customDirectives = []): bool
    {
        return self::unsafeFoldReasons($source, $customDirectives) === [];
    }

    /**
     * @param  list<string>  $customDirectives  optional third-party `Blade::directive()` names registered on the compiler
     * @return list<string>
     */
    public static function unsafeFoldReasons(string $source, array $customDirectives = []): array
    {
        $stripped = self::stripComments($source);

        // @unblaze blocks execute at runtime and are excluded from fold checks.
        $withoutUnblaze = str_contains($stripped, '@unblaze')
            ? (preg_replace('/@unblaze\b.*?@endunblaze\b/s', '', $stripped) ?? $stripped)
            : $stripped;
        $reasons = [];

        foreach (self::UNSAFE_FOLD_PATTERNS as $pattern => $reason) {
            if (preg_match($pattern, $withoutUnblaze) === 1) {
                $reasons[] = $reason;
            }
        }

        if ($customDirectives !== [] && str_contains($withoutUnblaze, '@')) {
            foreach ($customDirectives as $directive) {
                if ($directive === '' || isset(self::SAFE_OWN_DIRECTIVES[$directive])) {
                    continue;
                }

                if (str_contains($withoutUnblaze, '@'.$directive)
                    && preg_match('/@'.preg_quote($directive, '/').'\b/', $withoutUnblaze) === 1) {
                    $reasons[] = sprintf('custom Blade directive @%s may emit per-request runtime state (wrap in @unblaze to fold surrounding HTML)', $directive);
                }
            }
        }

        return $reasons;
    }

    private static function stripComments(string $source): string
    {
        // Strip Blade comments first.
        $clean = str_contains($source, '{{--')
            ? (preg_replace('/\{\{--.*?--\}\}/s', '', $source) ?? $source)
            : $source;

        if (! str_contains($clean, '//') && ! str_contains($clean, '/*')) {
            return $clean;
        }

        // Strip PHP line and block comments without touching string literals.
        return preg_replace('/(?<=[\s;])\/\/[^\n]*|\/\*.*?\*\//s', '', $clean) ?? $clean;
    }
}

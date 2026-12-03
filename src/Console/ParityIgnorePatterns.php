<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Console;

/**
 * Reads `page-performance.parity_ignore_patterns` (`regex => replacement`) for
 * `perf:blade-parity`. A pattern that does not compile, or an entry that is
 * not a string pair, goes to `$invalid` and is never applied.
 */
final readonly class ParityIgnorePatterns
{
    /**
     * @param  array<string, string>  $valid
     * @param  list<string>  $invalid
     */
    private function __construct(
        public array $valid,
        public array $invalid,
    ) {}

    public static function fromConfig(mixed $config): self
    {
        if (! is_array($config)) {
            return new self([], $config === null ? [] : [get_debug_type($config)]);
        }

        $valid = [];
        $invalid = [];

        foreach ($config as $pattern => $replacement) {
            if (! is_string($pattern) || ! is_string($replacement) || ! self::compiles($pattern)) {
                $invalid[] = (string) $pattern;

                continue;
            }

            $valid[$pattern] = $replacement;
        }

        return new self($valid, $invalid);
    }

    private static function compiles(string $pattern): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            return preg_match($pattern, '') !== false;
        } finally {
            restore_error_handler();
        }
    }
}

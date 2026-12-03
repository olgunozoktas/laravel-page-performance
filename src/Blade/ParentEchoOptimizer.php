<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use ReflectionProperty;

/**
 * Configures Laravel's native `BladeCompiler::$echoFormat` so regular `{{ ... }}`
 * echoes in EVERY compiled `.blade.php` view (parent pages, layouts, loops,
 * includes, and slots) invoke {@see BladeEscaper::callablePhp()} directly,
 * bypassing Laravel 13's per-echo `new EncodedHtmlString` + closure allocation.
 *
 * Pattern: **Strategy / Guard** — leverages Laravel's native `setEchoFormat()`
 * hook (zero extra regex or tokenization pass), NEVER overrides a user-configured
 * custom echo format, and cleanly restores `DEFAULT_ECHO_FORMAT` when disabled.
 */
final class ParentEchoOptimizer
{
    private static ?ReflectionProperty $echoFormatProperty = null;

    /**
     * Target Blade echo format string for fast scalar HTML escaping.
     */
    public static function fastFormat(): string
    {
        return BladeEscaper::callablePhp().'(%s)';
    }

    /**
     * Read the active `$echoFormat` directly from Laravel's BladeCompiler
     * without compiling a probe template.
     */
    public static function currentFormat(LaravelBladeCompiler $blade): string
    {
        $prop = self::$echoFormatProperty ??= new ReflectionProperty(LaravelBladeCompiler::class, 'echoFormat');
        $value = $prop->getValue($blade);

        return is_string($value) ? $value : LaravelBladeCompiler::DEFAULT_ECHO_FORMAT;
    }

    /**
     * Activate the fast escaper on `$blade` ONLY when the compiler is using
     * Laravel's stock `e(%s)` default. Custom user echo formats are preserved.
     *
     * Returns true when the fast format is active after the call.
     */
    public static function enable(LaravelBladeCompiler $blade): bool
    {
        $current = self::currentFormat($blade);
        $fast = self::fastFormat();

        if ($current === $fast) {
            return true;
        }

        if ($current !== LaravelBladeCompiler::DEFAULT_ECHO_FORMAT) {
            return false;
        }

        $blade->setEchoFormat($fast);

        return true;
    }

    /**
     * Restore Laravel's stock `e(%s)` echo format ONLY when it is currently
     * set to our fast format (never clobbers custom user formats).
     */
    public static function disable(LaravelBladeCompiler $blade): void
    {
        if (self::currentFormat($blade) === self::fastFormat()) {
            $blade->setEchoFormat(LaravelBladeCompiler::DEFAULT_ECHO_FORMAT);
        }
    }

    /**
     * Return true iff `$blade` uses either Laravel's default `e(%s)` or our
     * semantically identical fast escaper format.
     */
    public static function isStandardEcho(LaravelBladeCompiler $blade): bool
    {
        $current = self::currentFormat($blade);

        return $current === LaravelBladeCompiler::DEFAULT_ECHO_FORMAT
            || $current === self::fastFormat();
    }
}

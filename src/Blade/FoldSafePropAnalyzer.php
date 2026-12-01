<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Statically infers which `@props` variables in an anonymous Blade component
 * are provably pass-through safe for compile-time folding.
 *
 * A prop `$foo` is provably pass-through safe when EVERY occurrence of `$foo`
 * outside comments and `@props(...)` appears strictly as a standalone Blade
 * echo `{{ $foo }}` — never inside `@if`, `@switch`, `@php`, `<?php`, `{!!`,
 * ternary expressions, method/property/array access, function calls, or nested
 * `<x-...>` component attribute bindings.
 */
final readonly class FoldSafePropAnalyzer
{
    /**
     * Return the list of prop names from `$props` that are provably safe to
     * fold dynamically via placeholder substitution.
     *
     * @param  array<string, array{hasDefault: bool, defaultPhp: string}>  $props
     * @return list<string>
     */
    public static function safeProps(string $source, array $props): array
    {
        if ($props === []) {
            return [];
        }

        // Strip comments and @props/@aware/@perf/@blaze declarations.
        $withoutComments = preg_replace('/\{\{--.*?--\}\}/s', '', $source) ?? $source;
        $body = DirectiveParser::stripMetaDirectives($withoutComments);

        // Extract @php / <?php / <?=/@verbatim blocks separately so we can reject
        // any prop referenced inside raw PHP code.
        $phpBlocks = self::extractRawPhpBlocks($body);
        $templateOnly = self::stripRawPhpBlocks($body);

        $safe = [];

        foreach (array_keys($props) as $propName) {
            if (self::isPropPassThroughSafe($propName, $templateOnly, $phpBlocks)) {
                $safe[] = $propName;
            }
        }

        return $safe;
    }

    private static function isPropPassThroughSafe(string $propName, string $templateOnly, string $phpBlocks): bool
    {
        $varPattern = '/\$'.preg_quote($propName, '/').'(?![a-zA-Z0-9_])/';

        // Any reference inside raw PHP (`@php`, `<?php`, `<?=`) could branch, transform,
        // or inspect the placeholder string — never auto-mark safe.
        if ($phpBlocks !== '' && preg_match($varPattern, $phpBlocks) === 1) {
            return false;
        }

        // Find all occurrences in the Blade template body.
        if (preg_match_all($varPattern, $templateOnly, $matches, PREG_OFFSET_CAPTURE) === 0) {
            // Unused prop: safe by default because folding does not depend on its value.
            return true;
        }

        // Also check whether the prop appears inside a `<x-...>` opening tag attribute.
        // Forwarding a prop to a child component could trigger branching inside that child.
        if (self::appearsInsideComponentTag($templateOnly, $varPattern)) {
            return false;
        }

        // Replace every standalone `{{ $propName }}` echo with a benign token.
        // If ANY occurrence of `$propName` remains anywhere else (directives, `{!!`,
        // ternaries, concatenation, method calls, array indexing, etc.), it is NOT safe.
        $standaloneEcho = '/\{\{\s*\$'.preg_quote($propName, '/').'\s*\}\}/';
        $stripped = preg_replace($standaloneEcho, '', $templateOnly) ?? $templateOnly;

        return preg_match($varPattern, $stripped) !== 1;
    }

    private static function appearsInsideComponentTag(string $template, string $varPattern): bool
    {
        if (! str_contains($template, '<x-')) {
            return false;
        }

        if (preg_match_all('/<x-[a-zA-Z0-9_.\-:]+(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', $template, $tags) === 0) {
            return false;
        }

        foreach ($tags[0] as $tagHeader) {
            if (preg_match($varPattern, $tagHeader) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function extractRawPhpBlocks(string $source): string
    {
        $pattern = '/@php(?!\s*\()\b.*?@endphp|@php\s*\([^)]*\)|<\?(?:php|=).*?\?>/s';

        if (preg_match_all($pattern, $source, $matches) === 0) {
            return '';
        }

        return implode("\n", $matches[0]);
    }

    private static function stripRawPhpBlocks(string $source): string
    {
        return preg_replace('/@php(?!\s*\()\b.*?@endphp|@php\s*\([^)]*\)|<\?(?:php|=).*?\?>/s', '', $source) ?? $source;
    }
}

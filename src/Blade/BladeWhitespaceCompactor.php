<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Compile-time HTML whitespace compactor for Blade and compiled PHP templates.
 *
 * Strictly preserves `<pre>`, `<code>`, `<textarea>`, `<script>`, `<style>`,
 * PHP tags (`<?php ... ?>`, `<?= ... ?>`), Livewire morph comment markers
 * (`<!--[if ...`), and spacing between inline phrasing elements (`<a>`, `<span>`,
 * `<strong>`, etc.). Runs once at view compile time so runtime CPU overhead is zero.
 */
final readonly class BladeWhitespaceCompactor
{
    /**
     * Block/structural/SVG tags whose adjacent inter-tag whitespace is never
     * semantically visible in HTML layout.
     */
    private const string STRUCTURAL_TAGS = 'html|head|body|meta|link|title|base|header|footer|main|nav|aside|section|article|div|ul|ol|li|dl|dt|dd|table|thead|tbody|tfoot|tr|td|th|colgroup|col|figure|figcaption|form|fieldset|legend|hr|h[1-6]|p|blockquote|details|summary|dialog|template|svg|g|path|rect|circle|ellipse|line|polygon|polyline|defs|symbol|use';

    private const string PROTECTED_PATTERN = '/(<(?:pre|code|textarea|script|style)\b[^>]*>.*?<\/(?:pre|code|textarea|script|style)>|<\?(?:php|=).*?\?>|<!--\[if\b.*?\]-->|<!--\[endif\]-->)/is';

    public static function compact(string $source): string
    {
        if ($source === '' || (! str_contains($source, "\n") && ! str_contains($source, '  ') && ! str_contains($source, '<!--'))) {
            return $source;
        }

        $parts = preg_split(self::PROTECTED_PATTERN, $source, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return $source;
        }

        $out = '';

        foreach ($parts as $idx => $part) {
            if ($part === '') {
                continue;
            }

            // Without PREG_SPLIT_NO_EMPTY, odd indices are ALWAYS captured protected blocks.
            if ($idx % 2 === 1) {
                $out .= $part;

                continue;
            }

            $out .= self::compactHtmlChunk($part);
        }

        return $out;
    }

    private static function compactHtmlChunk(string $html): string
    {
        // Strip standard HTML comments (Livewire <!--[if ...] markers were protected above).
        if (str_contains($html, '<!--')) {
            $html = preg_replace('/<!--(?!\[if\b)(?!\[endif\]).*?-->/s', '', $html) ?? $html;
        }

        // Collapse whitespace between closing tag and structural opening/closing tag.
        $html = preg_replace(
            '/>\s+(<\/?(?:'.self::STRUCTURAL_TAGS.')(?=[\s>\/]))/i',
            '>$1',
            $html,
        ) ?? $html;

        // Collapse whitespace after a structural tag before any following tag or protected boundary.
        $html = preg_replace(
            '/(<\/?(?:'.self::STRUCTURAL_TAGS.')\b[^>]*>)\s+(?=<|$)/i',
            '$1',
            $html,
        ) ?? $html;

        // Collapse leading whitespace at a chunk boundary before a structural tag.
        $html = preg_replace(
            '/^\s+(<\/?(?:'.self::STRUCTURAL_TAGS.')(?=[\s>\/]))/i',
            '$1',
            $html,
        ) ?? $html;

        // Collapse leading indentation on newline-indented HTML lines to a single newline.
        $html = preg_replace('/\r?\n[ \t]+(?=<)/', "\n", $html) ?? $html;

        return $html;
    }
}

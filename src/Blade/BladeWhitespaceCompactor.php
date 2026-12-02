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
     * First-letter PCRE2 trie of block/structural/SVG tags whose adjacent
     * inter-tag whitespace is never semantically visible in HTML layout.
     */
    private const string STRUCTURAL_TRIE = '(?>a(?:rticle|side)|b(?:ase|lockquote|ody)|c(?:ircle|ol(?:group)?)|d(?:[dtl]|efs|etails|ialog|iv)|ellipse|f(?:ieldset|ig(?:caption|ure)|ooter|orm)|g|h(?:[1-6r]|ead(?:er)?|tml)|l(?:egend|i(?:ne|nk)?)|m(?:ain|eta)|nav|ol|p(?:ath|olygon|olyline)?|rect|s(?:ection|ummary|vg|ymbol)|t(?:able|body|d|emplate|foot|h(?:ead)?|itle|r)|u(?:l|se))';

    private const string PROTECTED_PATTERN = '/(<(?:pre|code|textarea|script|style)\b[^>]*+>.*?<\/(?:pre|code|textarea|script|style)>|<\?(?:php|=).*?\?>|<!--\[if\b.*?\]-->|<!--\[endif\]-->)/is';

    private const string INTER_TAG_SENSITIVE = '/(<\/?'.self::STRUCTURAL_TRIE.'\b[^>]*+>)[ \t\r\n]++(?=<|$)|(>)[ \t\r\n]++(?=<\/?'.self::STRUCTURAL_TRIE.'(?=[ \t\r\n>\/]))|^[ \t\r\n]++(?=<\/?'.self::STRUCTURAL_TRIE.'(?=[ \t\r\n>\/]))/';

    private const string INTER_TAG_INSENSITIVE = self::INTER_TAG_SENSITIVE.'i';

    public static function compact(string $source): string
    {
        if ($source === '' || (! str_contains($source, "\n") && ! str_contains($source, '  ') && ! str_contains($source, '<!--'))) {
            return $source;
        }

        $interTagPattern = preg_match('/<\/?[A-Z]/', $source) === 1
            ? self::INTER_TAG_INSENSITIVE
            : self::INTER_TAG_SENSITIVE;

        if (! self::hasProtectedContent($source)) {
            return self::compactHtmlChunk($source, $interTagPattern);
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
            if (($idx & 1) === 1) {
                $out .= $part;

                continue;
            }

            $out .= self::compactHtmlChunk($part, $interTagPattern);
        }

        return $out;
    }

    private static function hasProtectedContent(string $source): bool
    {
        return str_contains($source, '<?')
            || str_contains($source, '<!--[')
            || stripos($source, '<pre') !== false
            || stripos($source, '<code') !== false
            || stripos($source, '<textarea') !== false
            || stripos($source, '<script') !== false
            || stripos($source, '<style') !== false;
    }

    private static function compactHtmlChunk(string $html, string $interTagPattern): string
    {
        if (! str_contains($html, '<')) {
            return $html;
        }

        if (str_contains($html, '<!--')) {
            $html = preg_replace('/<!--(?!\[if\b)(?!\[endif\]).*?-->/s', '', $html) ?? $html;
        }

        $html = preg_replace($interTagPattern, '$1$2', $html) ?? $html;

        if (str_contains($html, "\n")) {
            $html = preg_replace('/\r?\n[ \t]++(?=<)/', "\n", $html) ?? $html;
        }

        return $html;
    }
}

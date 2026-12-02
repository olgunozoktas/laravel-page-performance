<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit\Html;

/**
 * Shared per-document parse context passed to every {@see HtmlCheck} strategy.
 *
 * Pattern: **Flyweight / Shared Context** — extracts `<head>`, DOM node count,
 * and Alpine `x-data` byte size at most once per HTML document so individual
 * check strategies never repeat expensive full-document scans.
 */
final class HtmlAuditContext
{
    private ?string $head = null;

    private ?int $domNodes = null;

    private ?int $alpineDataBytes = null;

    /**
     * @param  array<string, bool>  $enabledChecks
     */
    public function __construct(
        public readonly string $html,
        private readonly array $enabledChecks = [],
    ) {}

    public function isEnabled(string $label): bool
    {
        return $this->enabledChecks[$label] ?? true;
    }

    public function head(): string
    {
        if ($this->head !== null) {
            return $this->head;
        }

        $open = stripos($this->html, '<head');

        if ($open === false) {
            return $this->head = '';
        }

        $afterTag = $this->html[$open + 5] ?? '';

        if ($afterTag !== '>' && ! ctype_space($afterTag)) {
            return $this->head = preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $this->html, $m) === 1 ? $m[1] : '';
        }

        $gt = strpos($this->html, '>', $open + 5);
        $close = $gt !== false ? stripos($this->html, '</head>', $gt + 1) : false;

        return $this->head = ($gt !== false && $close !== false)
            ? substr($this->html, $gt + 1, $close - $gt - 1)
            : '';
    }

    public function headOrHtml(): string
    {
        $head = $this->head();

        return $head !== '' ? $head : $this->html;
    }

    public function domNodes(): int
    {
        if ($this->domNodes !== null) {
            return $this->domNodes;
        }

        // Strip script/style bodies so JS template strings do not inflate element counts.
        $cleaned = (stripos($this->html, '<script') !== false || stripos($this->html, '<style') !== false)
            ? (preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $this->html) ?? $this->html)
            : $this->html;

        return $this->domNodes = (int) preg_match_all('/<[a-zA-Z][a-zA-Z0-9:-]*\b/', $cleaned);
    }

    public function alpineDataBytes(): int
    {
        if ($this->alpineDataBytes !== null) {
            return $this->alpineDataBytes;
        }

        if (stripos($this->html, 'x-data') === false) {
            return $this->alpineDataBytes = 0;
        }

        if (preg_match_all('/\bx-data\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/s', $this->html, $matches) === 0) {
            return $this->alpineDataBytes = 0;
        }

        $max = 0;

        foreach ($matches[1] as $i => $doubleQuoted) {
            $raw = $doubleQuoted !== '' ? $doubleQuoted : ($matches[2][$i] ?? '');
            $len = strlen($raw);

            if ($len > $max) {
                $max = $len;
            }
        }

        return $this->alpineDataBytes = $max;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

/**
 * Six additional static performance rules (v0.6.0) kept in exact parity with
 * `rust/perf-audit/src/extra_rules.rs`:
 *
 * 1. `livewire-unkeyed-loop`: `<livewire:...>` / `@livewire(...)` in a Blade loop without `:key` / `wire:key`.
 * 2. `eloquent-select-star-livewire`: `::all()` or unfiltered `->get()` assigned to `$this->...` in a Livewire class.
 * 3. `livewire-render-queries`: direct DB/Eloquent queries inside a Livewire `render()` method.
 * 4. `alpine-unthrottled-scroll-resize`: `@scroll` / `@resize` (`x-on:scroll` / `x-on:resize`) without `.throttle` or `.debounce`.
 * 5. `blade-inline-svg-in-loop`: inline `<svg` rendered inside a Blade loop without `<use`.
 * 6. `blade-fold-conditional-slot`: `@if` / `@unless` directly wrapping `<x-slot` in a Blade template.
 */
final readonly class ExtendedCodeRules
{
    /**
     * @param  list<string>|null  $lines
     * @return list<AuditFinding>
     */
    public static function scan(string $relativePath, string $source, ?array $lines, bool $isBlade, bool $inPhpClass): array
    {
        $findings = [];

        if ($isBlade) {
            $hasLivewireTag = str_contains($source, '<livewire:') || str_contains($source, '@livewire(');
            $hasScrollOrResize = stripos($source, 'scroll') !== false || stripos($source, 'resize') !== false;
            $hasSvg = stripos($source, '<svg') !== false;
            $hasXSlot = str_contains($source, '<x-slot');

            if ($hasLivewireTag || $hasScrollOrResize || $hasSvg || $hasXSlot) {
                $lines ??= explode("\n", $source);
                self::scanBlade($relativePath, $lines, $findings, $hasLivewireTag, $hasScrollOrResize, $hasSvg, $hasXSlot);
            }
        }

        if ($inPhpClass && (str_contains($source, 'function render') || str_contains($source, '::all(') || str_contains($source, '->get()'))) {
            $lines ??= explode("\n", $source);
            self::scanLivewirePhp($relativePath, $lines, $findings);
        }

        return $findings;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<AuditFinding>  $findings
     */
    private static function scanBlade(
        string $relativePath,
        array $lines,
        array &$findings,
        bool $hasLivewireTag,
        bool $hasScrollOrResize,
        bool $hasSvg,
        bool $hasXSlot,
    ): void {
        $trackLoops = $hasLivewireTag || $hasSvg;
        $loopDepth = 0;
        $condDepth = 0;
        $lineCount = count($lines);

        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];
            $n = $i + 1;

            if ($trackLoops) {
                if (str_contains($line, '@for') && preg_match('/@(?:foreach|forelse|for)\s*\(/', $line) === 1) {
                    $loopDepth++;
                }

                if (str_contains($line, '@endfor') && preg_match('/@(?:endforeach|endforelse|endfor)\b/', $line) === 1) {
                    $loopDepth = max(0, $loopDepth - 1);
                }
            }

            if ($hasXSlot) {
                if ((str_contains($line, '@if') || str_contains($line, '@unless')) && preg_match('/@(?:if|unless)\s*\(/', $line) === 1) {
                    $condDepth++;
                }

                if ((str_contains($line, '@endif') || str_contains($line, '@endunless')) && preg_match('/@(?:endif|endunless)\b/', $line) === 1) {
                    $condDepth = max(0, $condDepth - 1);
                }
            }

            // 1. livewire-unkeyed-loop
            if ($hasLivewireTag && $loopDepth > 0 && (str_contains($line, '<livewire:') || str_contains($line, '@livewire('))) {
                $window = self::joinWindow($lines, $i, 2);

                if (! str_contains($window, ':key') && ! str_contains($window, 'wire:key') && ! str_contains($window, 'key(')) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'livewire-unkeyed-loop',
                        category: 'livewire',
                        severity: 'error',
                        message: 'Nested Livewire component inside a loop lacks :key or wire:key (causes morph collisions and full re-renders).',
                        snippet: trim($line),
                    );
                }
            }

            // 4. alpine-unthrottled-scroll-resize
            if ($hasScrollOrResize && (stripos($line, 'scroll') !== false || stripos($line, 'resize') !== false)
                && preg_match('/(?:@|x-on:)(?:scroll|resize)\b([^=\s]*)\s*=/i', $line, $m) === 1) {
                $modifiers = strtolower($m[1]);

                if (! str_contains($modifiers, '.throttle') && ! str_contains($modifiers, '.debounce')) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'alpine-unthrottled-scroll-resize',
                        category: 'alpine',
                        severity: 'warn',
                        message: 'Unthrottled Alpine scroll/resize handler fires on every frame and hurts INP. Add .throttle or .debounce.',
                        snippet: trim($line),
                    );
                }
            }

            // 5. blade-inline-svg-in-loop
            if ($hasSvg && $loopDepth > 0 && stripos($line, '<svg') !== false) {
                $window = self::joinWindow($lines, $i, 3);

                if (stripos($window, '<use') === false && stripos($line, 'data-no-sprite') === false) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'blade-inline-svg-in-loop',
                        category: 'blade',
                        severity: 'warn',
                        message: 'Inline <svg> rendered inside a loop duplicates SVG markup per row. Hoist to a <symbol>/<use> sprite or enable DeduplicateSvgIcons.',
                        snippet: trim($line),
                    );
                }
            }

            // 6. blade-fold-conditional-slot
            if ($hasXSlot && $condDepth > 0 && str_contains($line, '<x-slot')) {
                $findings[] = new AuditFinding(
                    file: $relativePath,
                    line: $n,
                    rule: 'blade-fold-conditional-slot',
                    category: 'blade',
                    severity: 'warn',
                    message: 'Conditional <x-slot> inside @if/@unless prevents compile-time folding on the parent component.',
                    snippet: trim($line),
                );
            }
        }
    }

    /**
     * @param  list<string>  $lines
     * @param  list<AuditFinding>  $findings
     */
    private static function scanLivewirePhp(string $relativePath, array $lines, array &$findings): void
    {
        $inRender = false;
        $renderBraceDepth = 0;

        foreach ($lines as $i => $line) {
            $n = $i + 1;

            // 2. eloquent-select-star-livewire
            if (str_contains($line, '$this->') && (str_contains($line, '::all(') || str_contains($line, '->get()'))) {
                if (preg_match('/\$this->\w+\s*=\s*[^;]*(?:::all\s*\(\s*\)|->get\s*\(\s*\))/', $line) === 1
                    && ! str_contains($line, '->select(')) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'eloquent-select-star-livewire',
                        category: 'livewire',
                        severity: 'warn',
                        message: 'Assigning ::all() or unfiltered ->get() to a public Livewire property bloats wire:snapshot. Select specific columns or use #[Computed].',
                        snippet: trim($line),
                    );
                }
            }

            // Track render() method boundaries for livewire-render-queries.
            if (! $inRender && str_contains($line, 'function render') && preg_match('/function\s+render\s*\(/', $line) === 1) {
                $inRender = true;
                $renderBraceDepth = substr_count($line, '{') - substr_count($line, '}');

                continue;
            }

            if ($inRender) {
                $renderBraceDepth += substr_count($line, '{') - substr_count($line, '}');

                // 3. livewire-render-queries
                if ((str_contains($line, 'DB::') || str_contains($line, '::where(') || str_contains($line, '::query(') || str_contains($line, '::all(') || str_contains($line, '::count('))
                    && ! str_starts_with(ltrim($line), '//')) {
                    $findings[] = new AuditFinding(
                        file: $relativePath,
                        line: $n,
                        rule: 'livewire-render-queries',
                        category: 'livewire',
                        severity: 'warn',
                        message: 'Direct DB/Eloquent query inside Livewire render() runs on every interaction. Move to a #[Computed] property or Cache::remember().',
                        snippet: trim($line),
                    );
                }

                if ($renderBraceDepth <= 0) {
                    $inRender = false;
                }
            }
        }
    }

    /**
     * @param  list<string>  $lines
     */
    private static function joinWindow(array $lines, int $startIdx, int $ahead): string
    {
        $end = min(count($lines) - 1, $startIdx + $ahead);
        $parts = [];

        for ($i = $startIdx; $i <= $end; $i++) {
            $parts[] = $lines[$i];
        }

        return implode("\n", $parts);
    }
}

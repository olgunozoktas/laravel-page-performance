<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Tracks open Blade control-flow directives inside a component body to detect
 * conditional slots (`@if (...) <x-slot:header> ... @endif`), which cannot be
 * safely folded at compile time.
 */
final readonly class DirectiveStackGuard
{
    /**
     * Map of opening Blade/Livewire directive => list of closing directives.
     *
     * @var array<string, list<string>>
     */
    private const array STRUCTURES = [
        'if' => ['endif'],
        'unless' => ['endunless', 'endif'],
        'isset' => ['endisset', 'endif'],
        'empty' => ['endempty', 'endif'],
        'auth' => ['endauth', 'endif'],
        'guest' => ['endguest', 'endif'],
        'env' => ['endenv', 'endif'],
        'production' => ['endproduction', 'endif'],
        'once' => ['endonce', 'endif'],
        'can' => ['endcan', 'endif'],
        'cannot' => ['endcannot', 'endif'],
        'canany' => ['endcanany', 'endif'],
        'hassection' => ['endif'],
        'hasstack' => ['endif'],
        'sectionmissing' => ['endif'],
        'switch' => ['endswitch'],
        'pushif' => ['endpushif'],
        'for' => ['endfor'],
        'foreach' => ['endforeach'],
        'forelse' => ['endforelse'],
        'while' => ['endwhile'],
        'error' => ['enderror'],
        'session' => ['endsession'],
        'context' => ['endcontext'],
        'fragment' => ['endfragment'],
        'section' => ['endsection', 'show', 'append', 'overwrite', 'stop'],
        'push' => ['endpush'],
        'pushonce' => ['endpushonce'],
        'prepend' => ['endprepend'],
        'prependonce' => ['endprependonce'],
        'lang' => ['endlang'],
        'component' => ['endcomponent', 'endcomponentclass'],
        'componentfirst' => ['endcomponentfirst'],
        'slot' => ['endslot'],
        'script' => ['endscript'],
        'assets' => ['endassets'],
        'island' => ['endisland'],
        'teleport' => ['endteleport'],
        'persist' => ['endpersist'],
        'placeholder' => ['endplaceholder'],
    ];

    /**
     * Determine whether any top-level `<x-slot...>` in `$innerBody` is wrapped
     * inside an open Blade control-flow directive.
     *
     * @param  list<string>  $customConditions
     */
    public static function hasConditionalSlots(string $innerBody, array $customConditions = []): bool
    {
        if (! str_contains($innerBody, '<x-slot') || ! str_contains($innerBody, '@')) {
            return false;
        }

        // Remove comments, @verbatim, and PHP blocks so directives in prose do not confuse the stack.
        $clean = DirectiveParser::stripNonDirectiveRegions($innerBody);

        if (! str_contains($clean, '<x-slot')) {
            return false;
        }

        $structures = self::STRUCTURES;

        foreach ($customConditions as $condition) {
            $lower = strtolower($condition);
            $structures[$lower] = ['end'.$lower, 'endif'];
            $structures['unless'.$lower] = ['endunless'.$lower, 'end'.$lower, 'endif'];
        }

        /** @var list<list<string>> $stack */
        $stack = [];
        $componentDepth = 0;

        $pattern = '/<(\/)?x-(?!slot(?=[\s:>\/]))([a-zA-Z0-9_.\-:]+)(?:[^>"\']|"[^"]*"|\'[^\']*\')*>|<x-slot(?=[\s:>\/])|(?<![\w@])@([a-zA-Z_]\w*)/';

        if (preg_match_all($pattern, $clean, $matches, PREG_SET_ORDER) === 0) {
            return false;
        }

        foreach ($matches as $match) {
            $token = $match[0];

            if (str_starts_with($token, '<x-slot')) {
                if ($componentDepth === 0 && $stack !== []) {
                    return true;
                }

                continue;
            }

            if (str_starts_with($token, '<')) {
                if (($match[1] ?? '') === '/') {
                    $componentDepth = max(0, $componentDepth - 1);
                } elseif (! str_ends_with(rtrim($token), '/>')) {
                    $componentDepth++;
                }

                continue;
            }

            if ($componentDepth > 0) {
                continue;
            }

            $directive = strtolower($match[3] ?? '');

            if ($directive === '') {
                continue;
            }

            $closed = false;

            for ($i = count($stack) - 1; $i >= 0; $i--) {
                if (in_array($directive, $stack[$i], true)) {
                    $stack = array_slice($stack, 0, $i);
                    $closed = true;

                    break;
                }
            }

            if (! $closed && isset($structures[$directive])) {
                $stack[] = $structures[$directive];
            }
        }

        return false;
    }
}

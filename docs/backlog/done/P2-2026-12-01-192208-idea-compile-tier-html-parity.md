# The compile tier must give the same HTML as standard Blade

Created: 2026-12-01 (UTC)
Approved: 2026-12-02 (UTC)
Done: 2026-12-02 (UTC) — fixed all 4 compile-tier HTML parity cases (incremental nested slot extraction, conditional slot fallback, `@props` `??` null fallback, non-`@props` attribute variables, `$__boundKeys` escaping, exact `BladeAttributeBag` spacing/order and whitespace), added `php artisan perf:blade-parity`, and proved with byte-for-byte Pest tests and isolated mutation checks.
Priority: **P2**
Tags: idea, back-end, blade-optimizer
Group: Blade optimizer
Need: with v0.6.0 and only `PagePerformance::optimize()->in(resource_path('views/components'))` (no memo, no fold,
no whitespace compaction), a Laravel 13 + Livewire 4 application rendered 9 signed-in pages before and after. After
CSRF tokens, `wire:snapshot`, Livewire ids, nonces and random element ids were made equal, 5 pages were byte-equal and
4 pages were different. The README says that the compile tier keeps exact HTML parity, so an application cannot turn
it on safely today.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

The differences that were seen, each in a neutral form:

1. **Slot content that uses `@include` loses the parent's variables.** Shape:
   ```blade
   @foreach ($members as $member)
       @php($initials = mb_substr($member['name'], 0, 1))
       <x-side-sheet>
           <x-slot:trigger>
               @include('partials.member', ['member' => $member, 'initials' => $initials])
           </x-slot:trigger>
       </x-side-sheet>
   @endforeach
   ```
   Expected: the partial gets `$member` and `$initials`. Got: "Undefined variable $member" and "$initials"
   warnings, and empty output in the slot.
2. **Conditional markup inside a component changes.** A component that shows a block only when a named slot or
   prop is set (for example `@if (isset($actions))`, `@if ($slot->isNotEmpty())`) showed a block that standard Blade
   did not show (an extra menu and an extra button), and hid buttons that standard Blade showed (a drag handle and a
   style button inside a board card).
3. **An attribute lost its escaping.** A `class` value that holds `[&_.x]:min-h-11` and `[&_button:has(>.x)]:w-full`
   was `&amp;` and `&gt;` with standard Blade and raw `&` and `>` with the compile tier.
4. Smaller: a doubled space in a merged `class` attribute became one space, and some whitespace around
   `<!--[if ENDBLOCK]>` markers moved. These are harmless, but they break a byte parity check.

## Items

- [x] A parity test fixture for each case above: render with standard Blade and with the compile tier, and compare
      the HTML byte for byte.
- [x] Fix slot closures so that they see the variables of the scope that defines the slot (case 1).
- [x] Fix the slot and prop presence checks in compiled components (case 2).
- [x] Keep attribute escaping the same as `ComponentAttributeBag` (case 3).
- [x] Optionally a `perf:blade-parity <url>…` command that renders pages with the optimizer off and on and prints
      the first difference of each page, so an application can check before it turns the optimizer on.

## Acceptance

- Tests in this package (`vendor/bin/pest`): each fixture gives the same HTML in both modes. Break each fix; name the
  failing test.
- An application with these shapes turns on the compile tier and gets byte-equal pages.

## Tradeoffs

- A byte parity check is strict: some whitespace differences are harmless. The command can offer a
  `--ignore-whitespace` option, but the default stays strict.

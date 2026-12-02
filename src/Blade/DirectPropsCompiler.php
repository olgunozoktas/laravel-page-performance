<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Str;
use PhpToken;

/**
 * Emits direct PHP compiled-variable (CV) assignments for `@props` anonymous
 * components so Zend VM skips dynamic symbol-table allocation (`extract()`) and
 * OPcache/JIT can optimize every prop as a native stack slot.
 *
 * Strictly falls back to `extract()` whenever a component omits `@props`, uses
 * named slot variables not declared in `@props`, inspects the dynamic symbol
 * table (`@include`, `get_defined_vars`, `compact`, `extract`, `$$`, `eval`),
 * or declares reserved/global-shadowing prop names.
 */
final readonly class DirectPropsCompiler
{
    /** @var array<string, true> */
    private const array RESERVED_NAMES = [
        '__perfBlade' => true,
        '__data' => true,
        '__attributes' => true,
        '__slots' => true,
        '__this' => true,
        '__boundKeys' => true,
        '__env' => true,
        'attributes' => true,
        'slot' => true,
        'this' => true,
    ];

    /** @var array<string, true> */
    private const array SAFE_BUILTIN_VARS = [
        'slot' => true, 'attributes' => true, '__env' => true, '__perfBlade' => true,
        '__perfRt' => true, '__perfT0' => true, '__perfAttrs' => true,
        '__perfMemoAttrs' => true, '__perfMemoKey' => true, '__perfMemoHit' => true,
        '__perfMemoHtml' => true, '__perfScopeStack' => true, '__currentLoopData' => true,
        '__key' => true, '__value' => true, 'loop' => true, 'scope' => true,
        'app' => true, 'errors' => true, '__livewire' => true, '_instance' => true,
        '__blaze' => true, '_GET' => true, '_POST' => true, '_SERVER' => true,
        '_COOKIE' => true, '_FILES' => true, '_ENV' => true, '_REQUEST' => true,
        'GLOBALS' => true,
    ];

    public static function canUse(
        DirectiveParser $parsed,
        string $source,
        string $compiledBody,
        bool $folding,
        bool $usesThis,
        bool $needsPropKeys,
        bool $needsLaravelSlots,
    ): bool {
        if ($folding || $usesThis || $needsPropKeys || $needsLaravelSlots || $parsed->props === []) {
            return false;
        }

        if (array_intersect_key($parsed->props, $parsed->aware) !== []) {
            return false;
        }

        if (
            str_contains($source, '@include')
            || str_contains($compiledBody, 'get_defined_vars')
            || str_contains($compiledBody, 'compact(')
            || str_contains($compiledBody, 'extract(')
            || str_contains($compiledBody, 'eval(')
            || str_contains($compiledBody, '$$')
            || str_contains($compiledBody, '$__env->make(')
            || str_contains($compiledBody, '$__env->include')
        ) {
            return false;
        }

        $allowed = self::SAFE_BUILTIN_VARS;

        foreach (array_keys($parsed->props) as $prop) {
            if (isset(self::RESERVED_NAMES[$prop]) || preg_match('/^[a-zA-Z_]\w*$/', $prop) !== 1) {
                return false;
            }

            $allowed[$prop] = true;
        }

        foreach (array_keys($parsed->aware) as $aware) {
            if (isset(self::RESERVED_NAMES[$aware]) || preg_match('/^[a-zA-Z_]\w*$/', $aware) !== 1) {
                return false;
            }

            $allowed[$aware] = true;
        }

        // Reject any component that reads an undeclared PHP variable (such as a named slot like `$header`),
        // allowing only explicit `foreach` loop variables (within their loop scope) and unconditional
        // top-level assignments committed after their RHS (`$x = ...;` fails if `$x` is read on the RHS).
        $sig = array_values(array_filter(
            PhpToken::tokenize($compiledBody),
            static fn (PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));

        return self::hasOnlySafeVariables($sig, $allowed);
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @param  array<string, true>  $allowed
     */
    private static function hasOnlySafeVariables(array $tokens, array $allowed): bool
    {
        $count = count($tokens);
        $assignedLocals = [];
        /** @var list<string> $pendingAssigns */
        $pendingAssigns = [];
        /** @var list<array{kind: string, depth: int, vars: list<string>}> $foreachScopes */
        $foreachScopes = [];
        $braceDepth = 0;
        $altDepth = 0;
        $inForeachHeader = false;
        $foreachParenDepth = 0;
        $seenForeachAs = false;
        /** @var list<string> $currentForeachVars */
        $currentForeachVars = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL])) {
                return false;
            }

            if ($token->is(T_FOREACH)) {
                $inForeachHeader = true;
                $foreachParenDepth = 0;
                $seenForeachAs = false;
                $currentForeachVars = [];

                continue;
            }

            if ($inForeachHeader) {
                if ($token->text === '(') {
                    $foreachParenDepth++;

                    continue;
                }

                if ($token->text === ')') {
                    $foreachParenDepth--;

                    if ($foreachParenDepth <= 0) {
                        $inForeachHeader = false;
                        $next = $tokens[$i + 1] ?? null;

                        if ($next?->text === ':') {
                            $altDepth++;
                            $foreachScopes[] = ['kind' => 'colon', 'depth' => $altDepth, 'vars' => $currentForeachVars];
                            $i++;
                        } elseif ($next?->text === '{') {
                            $braceDepth++;
                            $foreachScopes[] = ['kind' => 'brace', 'depth' => $braceDepth, 'vars' => $currentForeachVars];
                            $i++;
                        } else {
                            return false;
                        }
                    }

                    continue;
                }

                if ($foreachParenDepth === 1 && $token->is(T_AS)) {
                    $seenForeachAs = true;

                    continue;
                }

                if ($seenForeachAs && $token->is(T_VARIABLE)) {
                    $currentForeachVars[] = substr($token->text, 1);

                    continue;
                }
            }

            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braceDepth++;

                continue;
            }

            if ($token->text === '}') {
                while ($foreachScopes !== [] && $foreachScopes[array_key_last($foreachScopes)]['kind'] === 'brace' && $foreachScopes[array_key_last($foreachScopes)]['depth'] === $braceDepth) {
                    array_pop($foreachScopes);
                }

                $braceDepth = max(0, $braceDepth - 1);

                continue;
            }

            if ($token->is([T_IF, T_ELSEIF, T_FOR, T_WHILE, T_SWITCH])) {
                $closeParen = ($tokens[$i + 1] ?? null)?->text === '(' ? self::findMatchingParen($tokens, $i + 1) : null;
                $after = $closeParen !== null ? ($tokens[$closeParen + 1] ?? null) : null;

                if ($after?->text === ':') {
                    if (! $token->is(T_ELSEIF)) {
                        $altDepth++;
                    }
                } elseif ($after?->text !== '{' && ! ($token->is(T_WHILE) && $after?->text === ';')) {
                    return false;
                }

                continue;
            }

            if ($token->is(T_ELSE)) {
                $next = $tokens[$i + 1] ?? null;

                if ($next?->text !== '{' && $next?->text !== ':' && ! $next?->is(T_IF)) {
                    return false;
                }

                continue;
            }

            if ($token->is([T_ENDIF, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH])) {
                $altDepth = max(0, $altDepth - 1);

                continue;
            }

            if ($token->is(T_ENDFOREACH)) {
                if ($foreachScopes !== [] && $foreachScopes[array_key_last($foreachScopes)]['kind'] === 'colon' && $foreachScopes[array_key_last($foreachScopes)]['depth'] === $altDepth) {
                    array_pop($foreachScopes);
                }

                $altDepth = max(0, $altDepth - 1);

                continue;
            }

            if ($token->text === ';' && $braceDepth === 0 && $altDepth === 0 && $pendingAssigns !== []) {
                foreach ($pendingAssigns as $name) {
                    $assignedLocals[$name] = true;
                }

                $pendingAssigns = [];

                continue;
            }

            if (! $token->is(T_VARIABLE) || (($tokens[$i - 1] ?? null)?->is(T_DOUBLE_COLON) ?? false)) {
                continue;
            }

            $varName = substr($token->text, 1);

            if (isset($allowed[$varName]) || isset($assignedLocals[$varName]) || str_starts_with($varName, '__perf') || self::isInForeachScope($foreachScopes, $varName)) {
                continue;
            }

            if ($braceDepth === 0 && $altDepth === 0 && ($tokens[$i + 1] ?? null)?->text === '=') {
                $pendingAssigns[] = $varName;

                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * @param  list<array{kind: string, depth: int, vars: list<string>}>  $scopes
     */
    private static function isInForeachScope(array $scopes, string $varName): bool
    {
        foreach ($scopes as $scope) {
            if (in_array($varName, $scope['vars'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function findMatchingParen(array $tokens, int $openIndex): ?int
    {
        $depth = 0;
        $count = count($tokens);

        for ($i = $openIndex; $i < $count; $i++) {
            if ($tokens[$i]->text === '(') {
                $depth++;
            } elseif ($tokens[$i]->text === ')' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Emit direct compiled-variable assignments for `@props`, `@aware`, and `$slot`
     * with zero `extract()` calls and zero `$__data` array mutations.
     */
    public static function emit(
        DirectiveParser $parsed,
        bool $needsAttributes,
        bool $needsSlot,
        bool $slotIsRawString = false,
    ): string {
        $lines = [];

        if ($slotIsRawString) {
            $lines[] = 'if (is_string($__slots)) { $slot = $__slots; $__slots = []; } else { $slot = ($__slots[\'slot\'] ?? null) instanceof \\Illuminate\\Contracts\\Support\\Htmlable ? $__slots[\'slot\']->toHtml() : (string) ($__slots[\'slot\'] ?? \'\'); }';
        } elseif ($needsSlot) {
            $lines[] = 'if (is_string($__slots)) { $__slots = [\'slot\' => new \\Olgun\\PagePerformance\\Blade\\BladeSlot($__slots)]; }';
        } else {
            $lines[] = 'if (is_string($__slots)) { $__slots = []; }';
        }

        $unsetKeys = [];

        foreach ($parsed->props as $name => $meta) {
            $kebab = Str::kebab($name);
            $varKey = var_export($name, true);
            $unsetKeys[] = sprintf('$__attributes[%s]', $varKey);
            $kebabKey = $kebab !== $name ? var_export($kebab, true) : null;

            if ($kebabKey !== null) {
                $unsetKeys[] = sprintf('$__attributes[%s]', $kebabKey);
            }

            if ($meta['hasDefault']) {
                $attrFallback = $kebabKey !== null
                    ? sprintf('$__attributes[%s] ?? ($__attributes[%s] ?? null)', $varKey, $kebabKey)
                    : sprintf('$__attributes[%s] ?? null', $varKey);
                $lines[] = sprintf(
                    '$%1$s = ($__slots[%2$s] ?? ($__data[%2$s] ?? (%3$s))) ?? %4$s;',
                    $name,
                    $varKey,
                    $attrFallback,
                    $meta['defaultPhp'],
                );
            } else {
                $kebabBranch = $kebabKey !== null
                    ? sprintf(' elseif (array_key_exists(%2$s, $__attributes)) { $%1$s = $__attributes[%2$s]; }', $name, $kebabKey)
                    : '';
                $lines[] = sprintf(
                    'if (array_key_exists(%2$s, $__slots)) { $%1$s = $__slots[%2$s]; } elseif (array_key_exists(%2$s, $__data)) { $%1$s = $__data[%2$s]; } elseif (array_key_exists(%2$s, $__attributes)) { $%1$s = $__attributes[%2$s]; }%3$s',
                    $name,
                    $varKey,
                    $kebabBranch,
                );
            }
        }

        if ($needsAttributes && $unsetKeys !== []) {
            $lines[] = 'unset('.implode(', ', $unsetKeys).');';
        }

        foreach ($parsed->aware as $name => $meta) {
            $varKey = var_export($name, true);
            $default = $meta['hasDefault'] ? $meta['defaultPhp'] : 'null';
            $lines[] = sprintf(
                '$%1$s = array_key_exists(%2$s, $__slots) ? $__slots[%2$s] : (array_key_exists(%2$s, $__data) ? $__data[%2$s] : $__perfBlade->aware(%2$s, %3$s));',
                $name,
                $varKey,
                $default,
            );
        }

        if ($needsSlot && ! $slotIsRawString) {
            $lines[] = "\$slot = \$__slots['slot'] ?? new \\Olgun\\PagePerformance\\Blade\\BladeSlot('');";
        }

        return implode("\n", $lines)."\n";
    }
}

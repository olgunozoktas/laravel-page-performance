<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

use PhpToken;

/**
 * Token-accurate loop-nesting and chunked-batch loop tracker for {@see PhpCodeRules}.
 *
 * Handles PHP semi-reserved keyword method names (`function for(...)`, `->for(...)`,
 * `::while(...)`), `do { ... } while (...);` terminators, braceless single-statement
 * loops, and batched chunk loops (`foreach (array_chunk(...) as $chunk)` / `->chunk(`).
 */
final class PhpLoopTracker
{
    private int $braceDepth = 0;

    private int $parenDepth = 0;

    private bool $pendingHeader = false;

    private int $headerParenBase = 0;

    private bool $pendingHeaderIsChunk = false;

    /** @var list<array{depth: int, isChunk: bool}> */
    private array $loopStack = [];

    /**
     * Advance state for token `$tokens[$index]`. Returns true when the token
     * was a purely structural delimiter/loop-keyword token already consumed.
     *
     * @param  list<PhpToken>  $tokens
     */
    public function advance(array $tokens, int $index, ?int $prevSigIndex): bool
    {
        $tok = $tokens[$index];

        if ($tok->is([T_FOREACH, T_FOR, T_WHILE, T_DO])) {
            // Semi-reserved keyword used as method/member/constant name: NOT a loop!
            if (
                $prevSigIndex !== null
                && $tokens[$prevSigIndex]->is([T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST])
            ) {
                return false;
            }

            $this->pendingHeader = true;
            $this->pendingHeaderIsChunk = false;
            $this->headerParenBase = $tok->is(T_DO) ? -1 : $this->parenDepth;

            return true;
        }

        if ($this->pendingHeader && $tok->is(T_STRING)) {
            $lower = strtolower($tok->text);

            if ($lower === 'array_chunk' || $lower === 'chunk' || $lower === 'chunkbyid' || $lower === 'chunkmap') {
                $this->pendingHeaderIsChunk = true;
            }
        }

        if ($tok->text === '(') {
            $this->parenDepth++;

            return true;
        }

        if ($tok->text === ')') {
            $this->parenDepth = max(0, $this->parenDepth - 1);

            return true;
        }

        if ($tok->text === ';' && $this->pendingHeader && ($this->headerParenBase === -1 || $this->parenDepth === $this->headerParenBase)) {
            // Terminates `do { ... } while ($cond);` or braceless single-statement loops cleanly.
            $this->pendingHeader = false;
            $this->pendingHeaderIsChunk = false;

            return true;
        }

        if ($tok->text === '{' || $tok->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $this->braceDepth++;

            if ($this->pendingHeader && ($this->headerParenBase === -1 || $this->parenDepth === $this->headerParenBase)) {
                $this->loopStack[] = [
                    'depth' => $this->braceDepth,
                    'isChunk' => $this->pendingHeaderIsChunk,
                ];
                $this->pendingHeader = false;
                $this->pendingHeaderIsChunk = false;
            }

            return true;
        }

        if ($tok->text === '}') {
            if ($this->loopStack !== [] && end($this->loopStack)['depth'] === $this->braceDepth) {
                array_pop($this->loopStack);
            }

            $this->braceDepth = max(0, $this->braceDepth - 1);

            return true;
        }

        return false;
    }

    public function inLoop(): bool
    {
        return $this->loopStack !== [];
    }

    /**
     * Return true when the innermost active loop iterates over chunks
     * (`array_chunk()`, `->chunk()`, `->chunkById()`).
     */
    public function inChunkLoop(): bool
    {
        if ($this->loopStack === []) {
            return false;
        }

        return end($this->loopStack)['isChunk'];
    }
}

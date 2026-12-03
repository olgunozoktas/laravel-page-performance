//! Loop nesting and chunked-batch loop tracker: a port of `PhpLoopTracker`.
//!
//! It handles semi-reserved method names (`function for(…)`, `->for(…)`,
//! `::while(…)`), `do { … } while (…);`, braceless one-statement loops and
//! chunk loops (`foreach (array_chunk(…) as $chunk)`, `->chunk(`).

use crate::php_lexer::{Kind, Token};

#[derive(Default)]
pub struct LoopTracker {
    brace_depth: i64,
    paren_depth: i64,
    pending_header: bool,
    header_paren_base: i64,
    pending_header_is_chunk: bool,
    /// (brace depth of the loop body, is a chunk loop)
    loop_stack: Vec<(i64, bool)>,
}

fn ident_is(tok: &Token, src: &[u8], words: &[&[u8]]) -> bool {
    tok.kind == Kind::Ident && words.iter().any(|w| tok.text(src).eq_ignore_ascii_case(w))
}

impl LoopTracker {
    /// Advance the state for `toks[index]`. Returns true when the token was a
    /// structural delimiter or a loop keyword that the tracker consumed.
    pub fn advance(
        &mut self,
        toks: &[Token],
        src: &[u8],
        index: usize,
        prev_sig: Option<usize>,
    ) -> bool {
        let tok = &toks[index];
        let text = tok.text(src);

        if ident_is(tok, src, &[b"foreach", b"for", b"while", b"do"]) {
            // A semi-reserved keyword used as a method, member or constant name is not a loop.
            if let Some(prev) = prev_sig {
                let p = &toks[prev];
                if matches!(
                    p.kind,
                    Kind::ObjectOp | Kind::NullsafeOp | Kind::DoubleColon
                ) || ident_is(p, src, &[b"function", b"const"])
                {
                    return false;
                }
            }

            self.pending_header = true;
            self.pending_header_is_chunk = false;
            self.header_paren_base = if text.eq_ignore_ascii_case(b"do") {
                -1
            } else {
                self.paren_depth
            };

            return true;
        }

        if self.pending_header
            && ident_is(
                tok,
                src,
                &[b"array_chunk", b"chunk", b"chunkbyid", b"chunkmap"],
            )
        {
            self.pending_header_is_chunk = true;
        }

        let at_header_base =
            self.header_paren_base == -1 || self.paren_depth == self.header_paren_base;

        match text {
            b"(" => {
                self.paren_depth += 1;
                true
            }
            b")" => {
                self.paren_depth = (self.paren_depth - 1).max(0);
                true
            }
            b";" if self.pending_header && at_header_base => {
                // Ends `do { … } while ($cond);` and braceless one-statement loops.
                self.pending_header = false;
                self.pending_header_is_chunk = false;
                true
            }
            _ if text == b"{" || matches!(tok.kind, Kind::CurlyOpen | Kind::DollarCurly) => {
                self.brace_depth += 1;

                if self.pending_header && at_header_base {
                    self.loop_stack
                        .push((self.brace_depth, self.pending_header_is_chunk));
                    self.pending_header = false;
                    self.pending_header_is_chunk = false;
                }

                true
            }
            b"}" => {
                if self
                    .loop_stack
                    .last()
                    .is_some_and(|(depth, _)| *depth == self.brace_depth)
                {
                    self.loop_stack.pop();
                }
                self.brace_depth = (self.brace_depth - 1).max(0);
                true
            }
            _ => false,
        }
    }

    pub fn in_loop(&self) -> bool {
        !self.loop_stack.is_empty()
    }

    /// True when the innermost active loop iterates over chunks.
    pub fn in_chunk_loop(&self) -> bool {
        self.loop_stack
            .last()
            .is_some_and(|(_, is_chunk)| *is_chunk)
    }
}

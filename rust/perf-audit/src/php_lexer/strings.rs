//! String scanning for the PHP lexer: single and double quotes, backticks,
//! heredoc, nowdoc, and the tokens inside an interpolation (`{$…}`, `${…}`,
//! `$var`, `$var[…]`, `$var->prop`), with the chunk boundaries of
//! `PhpToken::tokenize()`.

use super::{is_label_char, is_label_start, Kind, Lexer, Mode};

impl Lexer<'_> {
    pub(super) fn single_quoted(&mut self, start: usize, quote: usize) {
        let mut i = quote + 1;
        while i < self.s.len() {
            match self.s[i] {
                b'\\' => i += 2,
                b'\'' => {
                    i += 1;
                    break;
                }
                _ => i += 1,
            }
        }
        self.push(Kind::ConstString, start, i.min(self.s.len()));
    }

    fn starts_interpolation(&self, i: usize) -> bool {
        match self.s[i] {
            b'$' => is_label_start(self.at(i + 1)) || self.at(i + 1) == b'{',
            b'{' => self.at(i + 1) == b'$',
            _ => false,
        }
    }

    pub(super) fn double_quoted(&mut self, start: usize, quote: usize) {
        let mut i = quote + 1;
        while i < self.s.len() {
            match self.s[i] {
                b'\\' => i += 2,
                b'"' => return self.push(Kind::ConstString, start, i + 1),
                _ if self.starts_interpolation(i) => {
                    self.push(Kind::Quote, start, quote + 1);
                    self.modes.push(Mode::Double);
                    return;
                }
                _ => i += 1,
            }
        }
        self.push(Kind::ConstString, start, self.s.len());
    }

    /// One step inside `"..."` or `` `...` ``: a text chunk, then an interpolation or the end quote.
    pub(super) fn interpolated(&mut self, quote: u8) {
        let start = self.p;
        let mut i = start;

        while i < self.s.len() {
            let c = self.s[i];
            if c == b'\\' {
                i += 2;
            } else if c == quote {
                self.push(Kind::Chunk, start, i);
                self.push(Kind::Quote, i, i + 1);
                self.modes.pop();
                return;
            } else if self.starts_interpolation(i) {
                self.push(Kind::Chunk, start, i);
                self.interpolation(i);
                return;
            } else {
                i += 1;
            }
        }

        self.push(Kind::Chunk, start, self.s.len());
        self.p = self.s.len();
    }

    fn interpolation(&mut self, i: usize) {
        if self.s[i] == b'{' {
            self.push(Kind::CurlyOpen, i, i + 1);
            self.modes.push(Mode::Script {
                interp: true,
                depth: 0,
            });
            return;
        }

        if self.at(i + 1) == b'{' {
            self.push(Kind::DollarCurly, i, i + 2);
            if is_label_start(self.at(i + 2)) {
                let e = self.label_end(i + 2);
                if matches!(self.at(e), b'[' | b'}') {
                    self.push(Kind::StringVarname, i + 2, e);
                }
            }
            self.modes.push(Mode::Script {
                interp: true,
                depth: 0,
            });
            return;
        }

        let e = self.label_end(i + 1);
        self.push(Kind::Variable, i, e);

        if self.at(e) == b'[' {
            self.var_offset(e);
        } else if self.starts(e, b"->") && is_label_start(self.at(e + 2)) {
            self.push(Kind::ObjectOp, e, e + 2);
            let le = self.label_end(e + 2);
            self.push(Kind::Ident, e + 2, le);
        } else if self.starts(e, b"?->") && is_label_start(self.at(e + 3)) {
            self.push(Kind::NullsafeOp, e, e + 3);
            let le = self.label_end(e + 3);
            self.push(Kind::Ident, e + 3, le);
        }
    }

    /// `"$a[0]"`, `"$a[-1]"`, `"$a[key]"`, `"$a[$k]"`.
    fn var_offset(&mut self, open: usize) {
        self.push(Kind::Punct, open, open + 1);
        let mut i = open + 1;

        if self.at(i) == b'-' && self.at(i + 1).is_ascii_digit() {
            self.push(Kind::Punct, i, i + 1);
            i += 1;
        }

        let c = self.at(i);
        if c.is_ascii_digit() {
            let mut e = i;
            while e < self.s.len() && self.s[e].is_ascii_alphanumeric() {
                e += 1;
            }
            self.push(Kind::NumString, i, e);
            i = e;
        } else if is_label_start(c) {
            let e = self.label_end(i);
            self.push(Kind::Ident, i, e);
            i = e;
        } else if c == b'$' && is_label_start(self.at(i + 1)) {
            let e = self.label_end(i + 1);
            self.push(Kind::Variable, i, e);
            i = e;
        } else {
            return;
        }

        if self.at(i) == b']' {
            self.push(Kind::Punct, i, i + 1);
        }
    }

    pub(super) fn heredoc_start(&mut self, p: usize) -> bool {
        let mut i = p + 3;
        while matches!(self.at(i), b' ' | b'\t') {
            i += 1;
        }

        let quote = match self.at(i) {
            q @ (b'\'' | b'"') => {
                i += 1;
                Some(q)
            }
            _ => None,
        };

        if !is_label_start(self.at(i)) {
            return false;
        }
        let label = (i, self.label_end(i));
        i = label.1;

        if let Some(q) = quote {
            if self.at(i) != q {
                return false;
            }
            i += 1;
        }

        let end = match self.at(i) {
            b'\n' => i + 1,
            b'\r' if self.at(i + 1) == b'\n' => i + 2,
            b'\r' => i + 1,
            _ => return false,
        };

        self.push(Kind::StartHeredoc, p, end);
        self.modes.push(Mode::Heredoc {
            label,
            nowdoc: quote == Some(b'\''),
        });
        true
    }

    /// One step inside a heredoc or nowdoc body.
    pub(super) fn heredoc(&mut self) {
        let (label, nowdoc) = match self.modes.last() {
            Some(Mode::Heredoc { label, nowdoc }) => (*label, *nowdoc),
            _ => return,
        };
        let name = &self.s[label.0..label.1];
        let start = self.p;
        let mut i = start;

        loop {
            if i > 0 && matches!(self.s[i - 1], b'\n' | b'\r') {
                let mut j = i;
                while matches!(self.at(j), b' ' | b'\t') {
                    j += 1;
                }
                if self.starts(j, name) && !is_label_char(self.at(j + name.len())) {
                    self.push(Kind::Chunk, start, i);
                    self.push(Kind::EndHeredoc, i, j + name.len());
                    self.modes.pop();
                    return;
                }
            }

            if i >= self.s.len() {
                self.push(Kind::Chunk, start, self.s.len());
                self.p = self.s.len();
                return;
            }

            if !nowdoc {
                if self.s[i] == b'\\' {
                    i = (i + 2).min(self.s.len());
                    continue;
                }
                if self.starts_interpolation(i) {
                    self.push(Kind::Chunk, start, i);
                    self.interpolation(i);
                    return;
                }
            }

            i += 1;
        }
    }
}

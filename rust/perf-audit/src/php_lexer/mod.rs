//! PHP tokenizer that reproduces the token boundaries, texts and line numbers of
//! PHP's `PhpToken::tokenize()` for every token that `php_rules` and
//! `php_loop_tracker` read: open/close tags, inline HTML, comments, names,
//! variables, strings with interpolation (double quotes, backticks, heredoc,
//! nowdoc), `::`, `->`, `?->`, `#[` and `__halt_compiler`.
//!
//! Other operators are emitted one byte at a time. The rules compare only the
//! texts `(`, `)`, `;`, `{`, `}` and `[`, so a split `===` changes no result.
//! Short open tags (`<?`) are on, as in PHP's default `short_open_tag=1`.

mod strings;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Kind {
    Whitespace,
    Comment,
    DocComment,
    OpenTag,
    CloseTag,
    InlineHtml,
    Variable,
    /// A plain label: `T_STRING` or a keyword (the caller tests the text).
    Ident,
    /// `Foo\Bar`, `\Foo`, `namespace\Foo`: never `T_STRING`.
    Name,
    NsSeparator,
    Number,
    ConstString,
    /// `"` or `` ` `` around an interpolated string.
    Quote,
    /// `T_ENCAPSED_AND_WHITESPACE`.
    Chunk,
    CurlyOpen,
    DollarCurly,
    StringVarname,
    NumString,
    StartHeredoc,
    EndHeredoc,
    DoubleColon,
    ObjectOp,
    NullsafeOp,
    Attribute,
    Punct,
}

#[derive(Clone, Copy, Debug)]
pub struct Token {
    pub kind: Kind,
    pub start: usize,
    pub end: usize,
    pub line: usize,
}

impl Token {
    pub fn text<'a>(&self, src: &'a [u8]) -> &'a [u8] {
        &src[self.start..self.end]
    }

    /// `T_WHITESPACE`, `T_COMMENT` or `T_DOC_COMMENT`: the tokens the rules skip.
    pub fn is_trivia(&self) -> bool {
        matches!(
            self.kind,
            Kind::Whitespace | Kind::Comment | Kind::DocComment
        )
    }
}

enum Mode {
    Html,
    Script { interp: bool, depth: usize },
    Double,
    Backtick,
    Heredoc { label: (usize, usize), nowdoc: bool },
}

struct Lexer<'a> {
    s: &'a [u8],
    p: usize,
    out: Vec<Token>,
    line: usize,
    counted_to: usize,
    modes: Vec<Mode>,
    halt: Option<u8>,
}

pub fn tokenize(src: &[u8]) -> Vec<Token> {
    let mut lx = Lexer {
        s: src,
        p: 0,
        out: Vec::with_capacity(src.len() / 4),
        line: 1,
        counted_to: 0,
        modes: vec![Mode::Html],
        halt: None,
    };

    while lx.p < src.len() {
        match lx.modes.last() {
            Some(Mode::Html) | None => lx.html(),
            Some(Mode::Script { .. }) => lx.script(),
            Some(Mode::Double) => lx.interpolated(b'"'),
            Some(Mode::Backtick) => lx.interpolated(b'`'),
            Some(Mode::Heredoc { .. }) => lx.heredoc(),
        }
    }

    lx.out
}

fn is_label_start(c: u8) -> bool {
    c.is_ascii_alphabetic() || c == b'_' || c >= 0x80
}

fn is_label_char(c: u8) -> bool {
    c.is_ascii_alphanumeric() || c == b'_' || c >= 0x80
}

impl Lexer<'_> {
    fn at(&self, i: usize) -> u8 {
        self.s.get(i).copied().unwrap_or(0)
    }

    fn starts(&self, i: usize, lit: &[u8]) -> bool {
        self.s.get(i..i + lit.len()) == Some(lit)
    }

    fn label_end(&self, mut i: usize) -> usize {
        while i < self.s.len() && is_label_char(self.s[i]) {
            i += 1;
        }
        i
    }

    /// Zend counts `\n`, `\r\n` and a lone `\r` as one new line each.
    fn line_at(&mut self, pos: usize) -> usize {
        for i in self.counted_to..pos {
            let c = self.s[i];
            if c == b'\n' || (c == b'\r' && self.at(i + 1) != b'\n') {
                self.line += 1;
            }
        }
        self.counted_to = self.counted_to.max(pos);
        self.line
    }

    fn push(&mut self, kind: Kind, start: usize, end: usize) {
        if end <= start {
            return;
        }
        let line = self.line_at(start);
        self.out.push(Token {
            kind,
            start,
            end,
            line,
        });
        self.p = end;

        // `__halt_compiler ( ) ;`: after three significant tokens the rest is inline HTML.
        if let Some(left) = self.halt {
            if !matches!(
                kind,
                Kind::Whitespace | Kind::Comment | Kind::DocComment | Kind::OpenTag
            ) {
                if left <= 1 {
                    self.halt = None;
                    let len = self.s.len();
                    self.modes = vec![Mode::Html];
                    if end < len {
                        let line = self.line_at(end);
                        self.out.push(Token {
                            kind: Kind::InlineHtml,
                            start: end,
                            end: len,
                            line,
                        });
                    }
                    self.p = len;
                } else {
                    self.halt = Some(left - 1);
                }
            }
        }
    }

    fn html(&mut self) {
        let start = self.p;
        let len = self.s.len();
        let mut q = start;

        while q + 1 < len && !(self.s[q] == b'<' && self.s[q + 1] == b'?') {
            q += 1;
        }

        if q + 1 >= len {
            self.push(Kind::InlineHtml, start, len);
            self.p = len;
            return;
        }

        let tag_end = if self
            .s
            .get(q + 2..q + 5)
            .is_some_and(|t| t.eq_ignore_ascii_case(b"php"))
        {
            let after = q + 5;
            match self.at(after) {
                _ if after >= len => Some(after),
                b' ' | b'\t' | b'\n' => Some(after + 1),
                b'\r' => Some(if self.at(after + 1) == b'\n' {
                    after + 2
                } else {
                    after + 1
                }),
                _ => None,
            }
        } else {
            None
        };
        let tag_end = tag_end.unwrap_or(if self.at(q + 2) == b'=' { q + 3 } else { q + 2 });

        self.push(Kind::InlineHtml, start, q);
        self.push(Kind::OpenTag, q, tag_end);
        self.modes = vec![Mode::Script {
            interp: false,
            depth: 0,
        }];
    }

    fn script(&mut self) {
        let p = self.p;
        let c = self.s[p];

        match c {
            b' ' | b'\t' | b'\n' | b'\r' => {
                let mut e = p;
                while matches!(self.at(e), b' ' | b'\t' | b'\n' | b'\r') && e < self.s.len() {
                    e += 1;
                }
                self.push(Kind::Whitespace, p, e);
            }
            b'$' if is_label_start(self.at(p + 1)) => {
                let e = self.label_end(p + 1);
                self.push(Kind::Variable, p, e);
            }
            b'\\' if is_label_start(self.at(p + 1)) => {
                let e = self.qualified_end(p);
                self.push(Kind::Name, p, e);
            }
            b'\\' => self.push(Kind::NsSeparator, p, p + 1),
            _ if is_label_start(c) => self.ident(),
            b'0'..=b'9' => self.number(p),
            b'.' if self.at(p + 1).is_ascii_digit() => self.number(p),
            b'.' if self.starts(p, b"...") => self.push(Kind::Punct, p, p + 3),
            b'\'' => self.single_quoted(p, p),
            b'"' => self.double_quoted(p, p),
            b'`' => {
                self.push(Kind::Quote, p, p + 1);
                self.modes.push(Mode::Backtick);
            }
            b'#' if self.at(p + 1) == b'[' => self.push(Kind::Attribute, p, p + 2),
            b'#' => self.line_comment(p),
            b'/' if self.at(p + 1) == b'/' => self.line_comment(p),
            b'/' if self.at(p + 1) == b'*' => self.block_comment(p),
            b'?' if self.starts(p, b"?->") => self.push(Kind::NullsafeOp, p, p + 3),
            b'?' if self.at(p + 1) == b'>' => self.close_tag(p),
            b'-' if self.at(p + 1) == b'-' => self.push(Kind::Punct, p, p + 2),
            b'-' if self.at(p + 1) == b'>' => self.push(Kind::ObjectOp, p, p + 2),
            b':' if self.at(p + 1) == b':' => self.push(Kind::DoubleColon, p, p + 2),
            b'<' if self.starts(p, b"<<<") && self.heredoc_start(p) => {}
            b'{' => {
                if let Some(Mode::Script {
                    interp: true,
                    depth,
                }) = self.modes.last_mut()
                {
                    *depth += 1;
                }
                self.push(Kind::Punct, p, p + 1);
            }
            b'}' => {
                let close_interp = match self.modes.last_mut() {
                    Some(Mode::Script {
                        interp: true,
                        depth,
                    }) if *depth == 0 => true,
                    Some(Mode::Script {
                        interp: true,
                        depth,
                    }) => {
                        *depth -= 1;
                        false
                    }
                    _ => false,
                };
                self.push(Kind::Punct, p, p + 1);
                if close_interp {
                    self.modes.pop();
                }
            }
            _ => self.push(Kind::Punct, p, p + 1),
        }
    }

    fn qualified_end(&self, mut i: usize) -> usize {
        while self.at(i) == b'\\' && is_label_start(self.at(i + 1)) {
            i = self.label_end(i + 1);
        }
        i
    }

    fn ident(&mut self) {
        let p = self.p;
        let e = self.label_end(p);

        if e == p + 1 && (self.s[p] | 0x20) == b'b' {
            match self.at(e) {
                b'\'' => return self.single_quoted(p, e),
                b'"' => return self.double_quoted(p, e),
                _ => {}
            }
        }

        let qe = self.qualified_end(e);
        if qe > e {
            self.push(Kind::Name, p, qe);
            return;
        }

        self.push(Kind::Ident, p, e);
        if self.s[p..e].eq_ignore_ascii_case(b"__halt_compiler") {
            self.halt = Some(3);
        }
    }

    fn number(&mut self, p: usize) {
        let mut e = p;
        let digits = |lx: &Self, mut i: usize, hex: bool| {
            while i < lx.s.len()
                && (lx.s[i].is_ascii_digit()
                    || lx.s[i] == b'_'
                    || (hex && lx.s[i].is_ascii_hexdigit()))
            {
                i += 1;
            }
            i
        };

        if self.at(p) == b'0' && matches!(self.at(p + 1) | 0x20, b'x' | b'b' | b'o') {
            e = digits(self, p + 2, (self.at(p + 1) | 0x20) == b'x');
        } else {
            e = digits(self, e, false);
            if self.at(e) == b'.' {
                e = digits(self, e + 1, false);
            }
            if matches!(self.at(e), b'e' | b'E') {
                let sign = usize::from(matches!(self.at(e + 1), b'+' | b'-'));
                if self.at(e + 1 + sign).is_ascii_digit() {
                    e = digits(self, e + 1 + sign, false);
                }
            }
        }

        self.push(Kind::Number, p, e.max(p + 1));
    }

    fn line_comment(&mut self, p: usize) {
        let mut e = p;
        while e < self.s.len() && !matches!(self.s[e], b'\n' | b'\r') && !self.starts(e, b"?>") {
            e += 1;
        }
        self.push(Kind::Comment, p, e);
    }

    fn block_comment(&mut self, p: usize) {
        let mut e = p + 2;
        while e < self.s.len() && !self.starts(e, b"*/") {
            e += 1;
        }
        let e = (e + 2).min(self.s.len());
        let doc = self.starts(p, b"/**") && matches!(self.at(p + 3), b' ' | b'\t' | b'\n' | b'\r');
        self.push(if doc { Kind::DocComment } else { Kind::Comment }, p, e);
    }

    fn close_tag(&mut self, p: usize) {
        let e = match self.at(p + 2) {
            b'\n' => p + 3,
            b'\r' if self.at(p + 3) == b'\n' => p + 4,
            b'\r' => p + 3,
            _ => p + 2,
        };
        self.push(Kind::CloseTag, p, e.min(self.s.len()));
        self.modes = vec![Mode::Html];
    }
}

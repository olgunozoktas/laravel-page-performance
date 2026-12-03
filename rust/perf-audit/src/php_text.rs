//! Byte-level text helpers for `php_rules`: PHP's `trim()`, `explode("\n")`,
//! `str_contains()`, and hand-written forms of the PCRE patterns that
//! `PhpCodeRules` uses (`\s` is `[ \t\n\x0B\f\r]` and `\w` is `[A-Za-z0-9_]`, as in PCRE2 without `/u`).

pub fn contains(hay: &[u8], needle: &[u8]) -> bool {
    needle.is_empty() || hay.windows(needle.len()).any(|w| w == needle)
}

/// PHP `trim()`: strips `" \t\n\r\0\x0B"` from both ends.
pub fn php_trim(s: &[u8]) -> &[u8] {
    let strip = |c: &u8| matches!(c, b' ' | b'\t' | b'\n' | b'\r' | 0 | 0x0B);
    let start = s.iter().position(|c| !strip(c)).unwrap_or(s.len());
    let end = s.iter().rposition(|c| !strip(c)).map_or(start, |i| i + 1);
    &s[start..end]
}

/// PHP `explode("\n", $source)`.
pub fn split_lines(src: &[u8]) -> Vec<&[u8]> {
    src.split(|&c| c == b'\n').collect()
}

fn is_ws(c: u8) -> bool {
    matches!(c, b' ' | b'\t' | b'\n' | 0x0B | 0x0C | b'\r')
}

fn is_word(c: u8) -> bool {
    c.is_ascii_alphanumeric() || c == b'_'
}

fn ws(s: &[u8], mut i: usize) -> usize {
    while i < s.len() && is_ws(s[i]) {
        i += 1;
    }
    i
}

fn lit(s: &[u8], i: usize, l: &[u8]) -> Option<usize> {
    (s.get(i..i + l.len()) == Some(l)).then_some(i + l.len())
}

fn lit_ci(s: &[u8], i: usize, l: &[u8]) -> Option<usize> {
    s.get(i..i + l.len())
        .is_some_and(|t| t.eq_ignore_ascii_case(l))
        .then_some(i + l.len())
}

/// Each start offset of `l` in `s`.
fn starts_of<'a>(s: &'a [u8], l: &'a [u8]) -> impl Iterator<Item = usize> + 'a {
    (0..s.len()).filter(move |&i| s[i..].starts_with(l))
}

/// `/\bclass\s+[A-Za-z_]\w*\s+extends\b/`
pub fn class_has_extends(src: &[u8]) -> bool {
    starts_of(src, b"class").any(|i| {
        if i > 0 && is_word(src[i - 1]) {
            return false;
        }
        let j = ws(src, i + 5);
        if j == i + 5
            || !src
                .get(j)
                .is_some_and(|&c| c.is_ascii_alphabetic() || c == b'_')
        {
            return false;
        }
        let mut k = j + 1;
        while k < src.len() && is_word(src[k]) {
            k += 1;
        }
        let m = ws(src, k);
        if m == k {
            return false;
        }
        lit(src, m, b"extends").is_some_and(|e| !src.get(e).is_some_and(|&c| is_word(c)))
    })
}

/// `/::all\s*\(\s*\)\s*->\s*count\s*\(\s*\)/`
pub fn is_all_count(line: &[u8]) -> bool {
    starts_of(line, b"::all").any(|i| {
        (|| {
            let j = lit(line, ws(line, i + 5), b"(")?;
            let j = lit(line, ws(line, j), b")")?;
            let j = lit(line, ws(line, j), b"->")?;
            let j = lit(line, ws(line, j), b"count")?;
            let j = lit(line, ws(line, j), b"(")?;
            lit(line, ws(line, j), b")")
        })()
        .is_some()
    })
}

/// `/->\s*get\s*\([^)]*\)\s*->\s*count\s*\(\s*\)/`
pub fn is_get_count(line: &[u8]) -> bool {
    starts_of(line, b"->").any(|i| {
        (|| {
            let j = lit(line, ws(line, i + 2), b"get")?;
            let j = lit(line, ws(line, j), b"(")?;
            let close = j + line[j..].iter().position(|&c| c == b')')?;
            let j = lit(line, ws(line, close + 1), b"->")?;
            let j = lit(line, ws(line, j), b"count")?;
            let j = lit(line, ws(line, j), b"(")?;
            lit(line, ws(line, j), b")")
        })()
        .is_some()
    })
}

/// `/->\s*(?:insert|insertOrIgnore|upsert)\s*\(/i`
pub fn is_batched_table_write(line: &[u8]) -> bool {
    starts_of(line, b"->").any(|i| {
        let j = ws(line, i + 2);
        [&b"insert"[..], b"insertOrIgnore", b"upsert"]
            .iter()
            .any(|w| lit_ci(line, j, w).is_some_and(|e| lit(line, ws(line, e), b"(").is_some()))
    })
}

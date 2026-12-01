use std::borrow::Cow;

pub fn contains_ascii_icase(haystack: &str, needle_lower: &str) -> bool {
    let h = haystack.as_bytes();
    let n = needle_lower.as_bytes();
    if n.is_empty() {
        return true;
    }
    if h.len() < n.len() {
        return false;
    }
    let first_lo = n[0];
    let first_hi = first_lo.to_ascii_uppercase();
    let last_start = h.len() - n.len();
    let mut i = 0;
    while i <= last_start {
        let b = h[i];
        if (b == first_lo || b == first_hi) && h[i..i + n.len()].eq_ignore_ascii_case(n) {
            return true;
        }
        i += 1;
    }
    false
}

pub fn has_model_import(source: &str, short: &str) -> bool {
    const PREFIX: &str = "use App\\Models\\";
    let mut offset = 0;
    while let Some(pos) = source[offset..].find(PREFIX) {
        let after = &source[offset + pos + PREFIX.len()..];
        if let Some(rest) = after.strip_prefix(short) {
            if rest.starts_with(';') || rest.starts_with(' ') || rest.starts_with('\t') {
                return true;
            }
        }
        offset += pos + PREFIX.len();
    }
    false
}

pub fn find_line_containing(lines: &[&str], needle: &str) -> Option<usize> {
    lines.iter().position(|l| l.contains(needle)).map(|i| i + 1)
}

pub fn has_fold_true(source: &str) -> bool {
    for line in source.lines() {
        let trimmed = line.trim();
        if (trimmed.starts_with("@blaze(") || trimmed.starts_with("@perf("))
            && trimmed.contains("fold:")
            && trimmed.contains("true")
        {
            return true;
        }
    }
    false
}

pub fn strip_unblaze_and_comments(source: &str) -> Cow<'_, str> {
    if !source.contains("@unblaze") {
        return Cow::Borrowed(source);
    }
    let mut out = String::with_capacity(source.len());
    let mut rest = source;
    while let Some(pos) = rest.find("@unblaze") {
        out.push_str(&rest[..pos]);
        if let Some(end) = rest[pos..].find("@endunblaze") {
            rest = &rest[pos + end + "@endunblaze".len()..];
        } else {
            rest = "";
            break;
        }
    }
    out.push_str(rest);
    Cow::Owned(out)
}

pub fn has_app_prop(source: &str) -> bool {
    let Some(idx) = source.find("@props") else {
        return false;
    };
    let rest = &source[idx + "@props".len()..];
    let Some(open) = rest.find('(') else {
        return false;
    };
    let slice = &rest[open + 1..];
    let mut depth = 1usize;
    let mut end = slice.len();
    let bytes = slice.as_bytes();
    let mut i = 0;
    let mut quote: Option<u8> = None;
    let mut cleaned = String::with_capacity(256);

    while i < bytes.len() {
        let b = bytes[i];
        let next = if i + 1 < bytes.len() { bytes[i + 1] } else { 0 };
        if let Some(q) = quote {
            cleaned.push(b as char);
            if b == b'\\' && i + 1 < bytes.len() {
                cleaned.push(next as char);
                i += 2;
                continue;
            }
            if b == q {
                quote = None;
            }
            i += 1;
            continue;
        }
        if b == b'/' && next == b'/' {
            while i < bytes.len() && bytes[i] != b'\n' {
                i += 1;
            }
            continue;
        }
        if b == b'/' && next == b'*' {
            i += 2;
            while i + 1 < bytes.len() && !(bytes[i] == b'*' && bytes[i + 1] == b'/') {
                i += 1;
            }
            i += 2;
            continue;
        }
        if b == b'\'' || b == b'"' {
            quote = Some(b);
            cleaned.push(b as char);
            i += 1;
            continue;
        }
        if b == b'(' {
            depth += 1;
        } else if b == b')' {
            depth -= 1;
            if depth == 0 {
                end = i;
                break;
            }
        }
        cleaned.push(b as char);
        i += 1;
    }

    if end == slice.len() && depth != 0 {
        return false;
    }

    let trimmed = cleaned.trim();
    let inner = trimmed
        .strip_prefix('[')
        .and_then(|s| s.strip_suffix(']'))
        .unwrap_or(trimmed);

    for item in inner.split(',') {
        let key_part = item.split("=>").next().unwrap_or("").trim();
        if key_part == "'app'" || key_part == "\"app\"" {
            return true;
        }
    }
    false
}

pub fn has_aware_in_comment(lines: &[&str]) -> bool {
    lines.iter().any(|l| {
        if let Some(c) = l.find("//") {
            l[c..].contains("@aware")
        } else {
            l.contains("/*") && l.contains("@aware")
        }
    })
}

pub fn extract_x_component_name(line: &str) -> Option<&str> {
    let mut rest = line;
    while let Some(idx) = rest.find("<x-") {
        let after = &rest[idx + 3..];
        let end = after
            .find(|c: char| !(c.is_ascii_alphanumeric() || c == '_' || c == '.' || c == '-' || c == ':'))
            .unwrap_or(after.len());
        let name = &after[..end];
        if !name.is_empty() && name != "slot" && !name.starts_with("slot:") {
            return Some(name);
        }
        rest = &after[end..];
    }
    None
}

pub fn parse_public_property(line: &str) -> Option<(&str, bool)> {
    let trimmed = line.trim_start();
    let rest = trimmed.strip_prefix("public ")?;
    let rest = rest.trim_start();
    if rest.starts_with("function ") || rest.starts_with("const ") || rest.starts_with("static ") {
        return None;
    }
    let mut parts = rest.split_whitespace();
    let first = parts.next()?;
    if first.starts_with('$') {
        return Some(("", false));
    }
    let second = parts.next()?;
    if !second.starts_with('$') {
        return None;
    }
    let is_array = first.eq_ignore_ascii_case("array") || first.eq_ignore_ascii_case("?array");
    Some((first, is_array))
}

pub fn has_unthrottled_wire_model_live(line: &str) -> bool {
    let Some(idx) = line.find("wire:model.live") else {
        return false;
    };
    let after = &line[idx + "wire:model.live".len()..];
    after.starts_with('=') || after.starts_with(' ') || after.is_empty()
}

pub fn has_bare_wire_poll(line: &str) -> bool {
    let Some(idx) = line.find("wire:poll") else {
        return false;
    };
    let after = &line[idx + "wire:poll".len()..];
    matches!(
        after.chars().next(),
        None | Some('>') | Some(' ') | Some('=') | Some('"') | Some('\'') | Some('/')
    )
}

pub fn has_alpine_blade_interpolation(line: &str) -> bool {
    if line.contains("@js(") || line.contains("Js::from(") || !line.contains("{{") {
        return false;
    }
    for prefix in [
        "x-data=\"",
        "x-init=\"",
        "x-on:",
        "@click=\"",
        "@submit=\"",
        "@change=\"",
        "@input=\"",
    ] {
        if let Some(pos) = line.find(prefix) {
            let rest = &line[pos..];
            if let Some(q1) = rest.find('"') {
                if let Some(q2) = rest[q1 + 1..].find('"') {
                    let val = &rest[q1 + 1..q1 + 1 + q2];
                    if val.contains("{{") {
                        return true;
                    }
                }
            }
        }
    }
    false
}

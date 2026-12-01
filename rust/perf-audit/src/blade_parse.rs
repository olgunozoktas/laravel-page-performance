/// Pure Blade directive, `@props` / `@aware`, comment, and raw PHP block
/// parsing helpers shared by the Rust `perf-audit --plan` analyzer.

use std::borrow::Cow;

pub fn has_var_ref(text: &str, var: &str) -> bool {
    let bytes = text.as_bytes();
    let var_bytes = var.as_bytes();
    let mut offset = 0;
    while let Some(pos) = text[offset..].find('$') {
        let start = offset + pos + 1;
        let end = start + var_bytes.len();
        if end <= bytes.len() && &bytes[start..end] == var_bytes {
            let next_ok = end >= bytes.len()
                || !matches!(bytes[end], b'a'..=b'z' | b'A'..=b'Z' | b'0'..=b'9' | b'_');
            if next_ok {
                return true;
            }
        }
        offset = start;
    }
    false
}

pub fn has_directive_word(text: &str, directive: &str) -> bool {
    let bytes = text.as_bytes();
    let mut offset = 0;
    while let Some(pos) = text[offset..].find(directive) {
        let abs = offset + pos;
        let prev_ok = abs == 0
            || !matches!(bytes[abs - 1], b'a'..=b'z' | b'A'..=b'Z' | b'0'..=b'9' | b'_' | b'@');
        let end = abs + directive.len();
        let next_ok = end >= bytes.len()
            || !matches!(bytes[end], b'a'..=b'z' | b'A'..=b'Z' | b'0'..=b'9' | b'_');
        if prev_ok && next_ok {
            return true;
        }
        offset = end;
    }
    false
}

pub fn has_word_call(text: &str, func: &str) -> bool {
    let mut offset = 0;
    let bytes = text.as_bytes();
    while let Some(pos) = text[offset..].find(func) {
        let abs = offset + pos;
        let prev_ok = abs == 0
            || !matches!(
                bytes[abs - 1],
                b'a'..=b'z' | b'A'..=b'Z' | b'0'..=b'9' | b'_'
            );
        if prev_ok {
            let after = text[abs + func.len()..].trim_start();
            if after.starts_with('(') {
                return true;
            }
        }
        offset = abs + func.len();
    }
    false
}

pub fn strip_php_comments(source: &str) -> Cow<'_, str> {
    if !source.contains("//") && !source.contains("/*") {
        return Cow::Borrowed(source);
    }
    let bytes = source.as_bytes();
    let mut out = String::with_capacity(source.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'/' && i + 1 < bytes.len() && bytes[i + 1] == b'*' {
            i += 2;
            while i + 1 < bytes.len() && !(bytes[i] == b'*' && bytes[i + 1] == b'/') {
                i += 1;
            }
            i = (i + 2).min(bytes.len());
            continue;
        }
        if bytes[i] == b'/'
            && i + 1 < bytes.len()
            && bytes[i + 1] == b'/'
            && i > 0
            && matches!(bytes[i - 1], b' ' | b'\t' | b'\n' | b'\r' | b';')
        {
            while i < bytes.len() && bytes[i] != b'\n' {
                i += 1;
            }
            continue;
        }
        let ch = source[i..].chars().next().unwrap();
        out.push(ch);
        i += ch.len_utf8();
    }
    Cow::Owned(out)
}

pub fn is_prop_pass_through_safe(prop: &str, template_only: &str, php_blocks: &str) -> bool {
    if !php_blocks.is_empty() && has_var_ref(php_blocks, prop) {
        return false;
    }
    if !has_var_ref(template_only, prop) {
        return true;
    }
    if appears_in_component_tag(template_only, prop) {
        return false;
    }
    let cleaned = remove_standalone_echo(template_only, prop);
    !has_var_ref(&cleaned, prop)
}

fn remove_standalone_echo(text: &str, prop: &str) -> String {
    let mut out = String::with_capacity(text.len());
    let mut cursor = 0;
    let needle_var = format!("${}", prop);
    while let Some(rel_start) = text[cursor..].find("{{") {
        let start = cursor + rel_start;
        out.push_str(&text[cursor..start]);
        if let Some(rel_end) = text[start + 2..].find("}}") {
            let end = start + 2 + rel_end;
            let inner = text[start + 2..end].trim();
            if inner == needle_var {
                cursor = end + 2;
                continue;
            }
        }
        out.push_str("{{");
        cursor = start + 2;
    }
    out.push_str(&text[cursor..]);
    out
}

fn appears_in_component_tag(template: &str, prop: &str) -> bool {
    let mut cursor = 0;
    while let Some(rel) = template[cursor..].find("<x-") {
        let start = cursor + rel;
        if let Some(end_rel) = template[start..].find('>') {
            let header = &template[start..start + end_rel + 1];
            if has_var_ref(header, prop) {
                return true;
            }
            cursor = start + end_rel + 1;
        } else {
            break;
        }
    }
    false
}

pub fn extract_directive_keys_from_clean(clean: &str, directive: &str) -> Vec<String> {
    let Some(pos) = clean.find(directive) else {
        return Vec::new();
    };
    let after = &clean[pos + directive.len()..];
    let Some(open_rel) = after.find('(') else {
        return Vec::new();
    };
    let open = pos + directive.len() + open_rel;
    let Some(close) = find_matching_paren(clean, open) else {
        return Vec::new();
    };
    parse_php_array_keys(&clean[open + 1..close])
}

fn parse_php_array_keys(expr: &str) -> Vec<String> {
    let mut keys = Vec::new();
    let trimmed = expr.trim();
    let inner = trimmed
        .strip_prefix('[')
        .and_then(|s| s.strip_suffix(']'))
        .unwrap_or(trimmed);

    let bytes = inner.as_bytes();
    let mut i = 0;
    let mut depth = 0usize;
    let mut start = 0usize;
    let mut quote: Option<u8> = None;

    let mut push_segment = |seg: &str| {
        let s = seg.trim();
        if s.is_empty() {
            return;
        }
        let lhs = s.split("=>").next().unwrap_or(s).trim();
        if (lhs.starts_with('\'') && lhs.ends_with('\'')) || (lhs.starts_with('"') && lhs.ends_with('"')) {
            let key = &lhs[1..lhs.len().saturating_sub(1)];
            if !key.is_empty() && !keys.iter().any(|k| k == key) {
                keys.push(key.to_string());
            }
        }
    };

    while i < bytes.len() {
        let b = bytes[i];
        if let Some(q) = quote {
            if b == b'\\' && i + 1 < bytes.len() {
                i += 2;
                continue;
            }
            if b == q {
                quote = None;
            }
            i += 1;
            continue;
        }
        if b == b'/' && i + 1 < bytes.len() && bytes[i + 1] == b'/' {
            while i < bytes.len() && bytes[i] != b'\n' {
                i += 1;
            }
            continue;
        }
        if b == b'/' && i + 1 < bytes.len() && bytes[i + 1] == b'*' {
            i += 2;
            while i + 1 < bytes.len() && !(bytes[i] == b'*' && bytes[i + 1] == b'/') {
                i += 1;
            }
            i = (i + 2).min(bytes.len());
            continue;
        }
        if b == b'#' && (i + 1 >= bytes.len() || bytes[i + 1] != b'[') {
            while i < bytes.len() && bytes[i] != b'\n' {
                i += 1;
            }
            continue;
        }
        match b {
            b'\'' | b'"' => quote = Some(b),
            b'(' | b'[' | b'{' => depth += 1,
            b')' | b']' | b'}' => depth = depth.saturating_sub(1),
            b',' if depth == 0 => {
                push_segment(&inner[start..i]);
                start = i + 1;
            }
            _ => {}
        }
        i += 1;
    }
    push_segment(&inner[start..]);
    keys
}

pub fn strip_meta_directives(no_blade_comments: &str) -> Cow<'_, str> {
    if !no_blade_comments.contains("@props")
        && !no_blade_comments.contains("@aware")
        && !no_blade_comments.contains("@perf")
        && !no_blade_comments.contains("@blaze")
    {
        return Cow::Borrowed(no_blade_comments);
    }
    let mut out = no_blade_comments.to_string();
    for dir in ["@props", "@aware", "@perf", "@blaze"] {
        while let Some(pos) = out.find(dir) {
            let after_dir = pos + dir.len();
            let rest = &out[after_dir..];
            let trimmed_ws = rest.len() - rest.trim_start_matches([' ', '\t']).len();
            let paren_idx = after_dir + trimmed_ws;
            if out.as_bytes().get(paren_idx) == Some(&b'(') {
                if let Some(close) = find_matching_paren(&out, paren_idx) {
                    out.replace_range(pos..=close, "");
                    continue;
                }
            }
            out.replace_range(pos..after_dir, "");
        }
    }
    Cow::Owned(out)
}

pub fn strip_blade_comments(source: &str) -> Cow<'_, str> {
    if !source.contains("{{--") {
        return Cow::Borrowed(source);
    }
    let mut out = String::with_capacity(source.len());
    let mut cursor = 0;
    while let Some(rel) = source[cursor..].find("{{--") {
        let start = cursor + rel;
        out.push_str(&source[cursor..start]);
        if let Some(end_rel) = source[start + 4..].find("--}}") {
            cursor = start + 4 + end_rel + 4;
        } else {
            return Cow::Owned(out);
        }
    }
    out.push_str(&source[cursor..]);
    Cow::Owned(out)
}

pub fn split_raw_php_blocks(source: &str) -> (Cow<'_, str>, String) {
    if !source.contains("@php") && !source.contains("<?") {
        return (Cow::Borrowed(source), String::new());
    }
    let mut template = String::with_capacity(source.len());
    let mut php = String::new();
    let mut cursor = 0;

    while cursor < source.len() {
        let next_at_php = source[cursor..].find("@php").map(|p| cursor + p);
        let next_tag = source[cursor..].find("<?").map(|p| cursor + p);
        let next = match (next_at_php, next_tag) {
            (Some(a), Some(b)) => Some((a.min(b), a <= b)),
            (Some(a), None) => Some((a, true)),
            (None, Some(b)) => Some((b, false)),
            (None, None) => None,
        };
        let Some((pos, is_blade_php)) = next else {
            template.push_str(&source[cursor..]);
            break;
        };
        template.push_str(&source[cursor..pos]);
        if is_blade_php {
            if let Some(end_rel) = source[pos + 4..].find("@endphp") {
                let end = pos + 4 + end_rel + 7;
                php.push_str(&source[pos..end]);
                php.push('\n');
                cursor = end;
            } else {
                template.push_str(&source[pos..pos + 4]);
                cursor = pos + 4;
            }
        } else if let Some(end_rel) = source[pos + 2..].find("?>") {
            let end = pos + 2 + end_rel + 2;
            php.push_str(&source[pos..end]);
            php.push('\n');
            cursor = end;
        } else {
            php.push_str(&source[pos..]);
            break;
        }
    }
    (Cow::Owned(template), php)
}

fn find_matching_paren(text: &str, open_idx: usize) -> Option<usize> {
    let bytes = text.as_bytes();
    let mut depth = 0usize;
    let mut quote: Option<u8> = None;
    let mut i = open_idx;
    while i < bytes.len() {
        let b = bytes[i];
        if let Some(q) = quote {
            if b == b'\\' && i + 1 < bytes.len() {
                i += 2;
                continue;
            }
            if b == q {
                quote = None;
            }
            i += 1;
            continue;
        }
        if b == b'/' && i + 1 < bytes.len() && bytes[i + 1] == b'/' {
            while i < bytes.len() && bytes[i] != b'\n' {
                i += 1;
            }
            continue;
        }
        if b == b'/' && i + 1 < bytes.len() && bytes[i + 1] == b'*' {
            i += 2;
            while i + 1 < bytes.len() && !(bytes[i] == b'*' && bytes[i + 1] == b'/') {
                i += 1;
            }
            i = (i + 2).min(bytes.len());
            continue;
        }
        if b == b'#' && (i + 1 >= bytes.len() || bytes[i + 1] != b'[') {
            while i < bytes.len() && bytes[i] != b'\n' {
                i += 1;
            }
            continue;
        }
        match b {
            b'\'' | b'"' => quote = Some(b),
            b'(' => depth += 1,
            b')' => {
                depth = depth.saturating_sub(1);
                if depth == 0 {
                    return Some(i);
                }
            }
            _ => {}
        }
        i += 1;
    }
    None
}

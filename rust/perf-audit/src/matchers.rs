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

pub fn strip_unblaze_and_comments(source: &str) -> String {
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
    out
}

pub fn has_app_prop(source: &str) -> bool {
    if let Some(idx) = source.find("@props(") {
        let slice = &source[idx..];
        if let Some(end) = slice.find(')') {
            let body = &slice[..end];
            return body.contains("'app'") || body.contains("\"app\"");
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
    let idx = line.find("<x-")?;
    let rest = &line[idx + 3..];
    let end = rest
        .find(|c: char| !(c.is_ascii_alphanumeric() || c == '_' || c == '.' || c == '-' || c == ':'))
        .unwrap_or(rest.len());
    let name = &rest[..end];
    if name.is_empty() || name == "slot" || name.starts_with("slot:") {
        None
    } else {
        Some(name)
    }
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

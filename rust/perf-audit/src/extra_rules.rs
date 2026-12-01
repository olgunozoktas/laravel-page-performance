use crate::matchers::contains_ascii_icase;
use crate::rules::Finding;

pub fn scan_extra(
    rel: &str,
    source: &str,
    cached_lines: Option<&[&str]>,
    is_blade: bool,
    in_php_class: bool,
    out: &mut Vec<Finding>,
) {
    let mut owned_lines: Option<Vec<&str>> = None;

    if is_blade {
        let has_livewire_tag = source.contains("<livewire:") || source.contains("@livewire(");
        let has_scroll_or_resize =
            contains_ascii_icase(source, "scroll") || contains_ascii_icase(source, "resize");
        let has_svg = contains_ascii_icase(source, "<svg");
        let has_x_slot = source.contains("<x-slot");

        if has_livewire_tag || has_scroll_or_resize || has_svg || has_x_slot {
            let lines = cached_lines.unwrap_or_else(|| {
                owned_lines.get_or_insert_with(|| source.lines().collect()).as_slice()
            });
            scan_blade_extra(
                rel,
                lines,
                out,
                has_livewire_tag,
                has_scroll_or_resize,
                has_svg,
                has_x_slot,
            );
        }
    }

    if in_php_class
        && (source.contains("function render")
            || source.contains("::all(")
            || source.contains("->get()"))
    {
        let lines = cached_lines.unwrap_or_else(|| {
            owned_lines.get_or_insert_with(|| source.lines().collect()).as_slice()
        });
        scan_livewire_php_extra(rel, lines, out);
    }
}

fn scan_blade_extra(
    rel: &str,
    lines: &[&str],
    out: &mut Vec<Finding>,
    has_livewire_tag: bool,
    has_scroll_or_resize: bool,
    has_svg: bool,
    has_x_slot: bool,
) {
    let track_loops = has_livewire_tag || has_svg;
    let mut loop_depth: usize = 0;
    let mut cond_depth: usize = 0;

    for (idx, &line) in lines.iter().enumerate() {
        let n = idx + 1;

        if track_loops {
            if line.contains("@for") && has_blade_loop_open(line) {
                loop_depth += 1;
            }
            if line.contains("@endfor") && has_blade_loop_close(line) {
                loop_depth = loop_depth.saturating_sub(1);
            }
        }

        if has_x_slot {
            if (line.contains("@if") || line.contains("@unless")) && has_cond_open(line) {
                cond_depth += 1;
            }
            if (line.contains("@endif") || line.contains("@endunless")) && has_cond_close(line) {
                cond_depth = cond_depth.saturating_sub(1);
            }
        }

        // 1. livewire-unkeyed-loop
        if has_livewire_tag && loop_depth > 0 && (line.contains("<livewire:") || line.contains("@livewire(")) {
            let end = (idx + 2).min(lines.len().saturating_sub(1));
            let has_key = lines[idx..=end]
                .iter()
                .any(|l| l.contains(":key") || l.contains("wire:key") || l.contains("key("));
            if !has_key {
                out.push(Finding {
                    file: rel.to_string(),
                    line: n,
                    rule: "livewire-unkeyed-loop",
                    category: "livewire",
                    severity: "error",
                    message: "Nested Livewire component inside a loop lacks :key or wire:key (causes morph collisions and full re-renders).".to_string(),
                    snippet: line.trim().to_string(),
                });
            }
        }

        // 4. alpine-unthrottled-scroll-resize
        if has_scroll_or_resize
            && (contains_ascii_icase(line, "scroll") || contains_ascii_icase(line, "resize"))
            && has_unthrottled_scroll_or_resize(line)
        {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "alpine-unthrottled-scroll-resize",
                category: "alpine",
                severity: "warn",
                message: "Unthrottled Alpine scroll/resize handler fires on every frame and hurts INP. Add .throttle or .debounce.".to_string(),
                snippet: line.trim().to_string(),
            });
        }

        // 5. blade-inline-svg-in-loop
        if has_svg && loop_depth > 0 && contains_ascii_icase(line, "<svg") {
            let end = (idx + 3).min(lines.len().saturating_sub(1));
            let has_use = lines[idx..=end].iter().any(|l| contains_ascii_icase(l, "<use"));
            if !has_use && !contains_ascii_icase(line, "data-no-sprite") {
                out.push(Finding {
                    file: rel.to_string(),
                    line: n,
                    rule: "blade-inline-svg-in-loop",
                    category: "blade",
                    severity: "warn",
                    message: "Inline <svg> rendered inside a loop duplicates SVG markup per row. Hoist to a <symbol>/<use> sprite or enable DeduplicateSvgIcons.".to_string(),
                    snippet: line.trim().to_string(),
                });
            }
        }

        // 6. blade-fold-conditional-slot
        if has_x_slot && cond_depth > 0 && line.contains("<x-slot") {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "blade-fold-conditional-slot",
                category: "blade",
                severity: "warn",
                message: "Conditional <x-slot> inside @if/@unless prevents compile-time folding on the parent component.".to_string(),
                snippet: line.trim().to_string(),
            });
        }
    }
}

fn scan_livewire_php_extra(rel: &str, lines: &[&str], out: &mut Vec<Finding>) {
    let mut in_render = false;
    let mut brace_depth: isize = 0;

    for (idx, &line) in lines.iter().enumerate() {
        let n = idx + 1;

        // 2. eloquent-select-star-livewire
        if line.contains("$this->")
            && (line.contains("::all(") || line.contains("->get()"))
            && !line.contains("->select(")
            && has_property_all_or_get_assignment(line)
        {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "eloquent-select-star-livewire",
                category: "livewire",
                severity: "warn",
                message: "Assigning ::all() or unfiltered ->get() to a public Livewire property bloats wire:snapshot. Select specific columns or use #[Computed].".to_string(),
                snippet: line.trim().to_string(),
            });
        }

        if !in_render && line.contains("function render") && has_render_signature(line) {
            in_render = true;
            brace_depth = count_char(line, b'{') - count_char(line, b'}');
            continue;
        }

        if in_render {
            brace_depth += count_char(line, b'{') - count_char(line, b'}');

            let trimmed = line.trim_start();
            if !trimmed.starts_with("//")
                && (line.contains("DB::")
                    || line.contains("::where(")
                    || line.contains("::query(")
                    || line.contains("::all(")
                    || line.contains("::count("))
            {
                out.push(Finding {
                    file: rel.to_string(),
                    line: n,
                    rule: "livewire-render-queries",
                    category: "livewire",
                    severity: "warn",
                    message: "Direct DB/Eloquent query inside Livewire render() runs on every interaction. Move to a #[Computed] property or Cache::remember().".to_string(),
                    snippet: line.trim().to_string(),
                });
            }

            if brace_depth <= 0 {
                in_render = false;
            }
        }
    }
}

fn count_char(s: &str, ch: u8) -> isize {
    s.as_bytes().iter().filter(|&&b| b == ch).count() as isize
}

fn has_blade_loop_open(line: &str) -> bool {
    for kw in ["@foreach", "@forelse", "@for"] {
        if let Some(pos) = line.find(kw) {
            let after = line[pos + kw.len()..].trim_start();
            if after.starts_with('(') {
                return true;
            }
        }
    }
    false
}

fn has_blade_loop_close(line: &str) -> bool {
    for kw in ["@endforeach", "@endforelse", "@endfor"] {
        if let Some(pos) = line.find(kw) {
            let next = line[pos + kw.len()..].chars().next();
            if !next.is_some_and(|c| c.is_alphanumeric() || c == '_') {
                return true;
            }
        }
    }
    false
}

fn has_cond_open(line: &str) -> bool {
    for kw in ["@if", "@unless"] {
        if let Some(pos) = line.find(kw) {
            let after = line[pos + kw.len()..].trim_start();
            if after.starts_with('(') {
                return true;
            }
        }
    }
    false
}

fn has_cond_close(line: &str) -> bool {
    for kw in ["@endif", "@endunless"] {
        if let Some(pos) = line.find(kw) {
            let next = line[pos + kw.len()..].chars().next();
            if !next.is_some_and(|c| c.is_alphanumeric() || c == '_') {
                return true;
            }
        }
    }
    false
}

fn has_unthrottled_scroll_or_resize(line: &str) -> bool {
    let lower = line.to_ascii_lowercase();
    for trigger in ["@scroll", "x-on:scroll", "@resize", "x-on:resize"] {
        let mut offset = 0;
        while let Some(pos) = lower[offset..].find(trigger) {
            let abs = offset + pos + trigger.len();
            let rest = &lower[abs..];
            let next_ch = rest.chars().next();
            if matches!(next_ch, Some('a'..='z' | '0'..='9' | '_')) {
                offset = abs;
                continue;
            }
            if let Some(eq_idx) = rest.find('=') {
                let mods = rest[..eq_idx].trim();
                if !mods.contains(' ')
                    && !mods.contains(".throttle")
                    && !mods.contains(".debounce")
                {
                    return true;
                }
            }
            offset = abs;
        }
    }
    false
}

fn has_property_all_or_get_assignment(line: &str) -> bool {
    let Some(this_pos) = line.find("$this->") else {
        return false;
    };
    let rest = &line[this_pos + 7..];
    let Some(eq_pos) = rest.find('=') else {
        return false;
    };
    let lhs = rest[..eq_pos].trim();
    if lhs.is_empty() || !lhs.chars().all(|c| c.is_alphanumeric() || c == '_') {
        return false;
    }
    let rhs = &rest[eq_pos + 1..];
    rhs.contains("::all()") || rhs.contains("->get()")
}

fn has_render_signature(line: &str) -> bool {
    let Some(pos) = line.find("function") else {
        return false;
    };
    let after = line[pos + 8..].trim_start();
    if let Some(rest) = after.strip_prefix("render") {
        return rest.trim_start().starts_with('(');
    }
    false
}

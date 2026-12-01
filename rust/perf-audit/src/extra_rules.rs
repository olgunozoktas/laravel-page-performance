use crate::matchers::contains_ascii_icase;
use crate::rules::Finding;

pub fn scan_extra(rel: &str, lines: &[&str], is_blade: bool, in_php_class: bool, out: &mut Vec<Finding>) {
    if is_blade {
        scan_blade_extra(rel, lines, out);
    }
    if in_php_class {
        scan_livewire_php_extra(rel, lines, out);
    }
}

fn scan_blade_extra(rel: &str, lines: &[&str], out: &mut Vec<Finding>) {
    let mut loop_depth: usize = 0;
    let mut cond_depth: usize = 0;

    for (idx, &line) in lines.iter().enumerate() {
        let n = idx + 1;

        if line.contains("@for") && has_blade_loop_open(line) {
            loop_depth += 1;
        }
        if line.contains("@endfor") && has_blade_loop_close(line) {
            loop_depth = loop_depth.saturating_sub(1);
        }

        if (line.contains("@if") || line.contains("@unless")) && has_cond_open(line) {
            cond_depth += 1;
        }
        if (line.contains("@endif") || line.contains("@endunless")) && has_cond_close(line) {
            cond_depth = cond_depth.saturating_sub(1);
        }

        // 1. livewire-unkeyed-loop
        if loop_depth > 0 && (line.contains("<livewire:") || line.contains("@livewire(")) {
            let window = join_window(lines, idx, 2);
            if !window.contains(":key") && !window.contains("wire:key") && !window.contains("key(") {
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
        if (contains_ascii_icase(line, "scroll") || contains_ascii_icase(line, "resize"))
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
        if loop_depth > 0 && contains_ascii_icase(line, "<svg") {
            let window = join_window(lines, idx, 3);
            if !contains_ascii_icase(&window, "<use") && !contains_ascii_icase(line, "data-no-sprite") {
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
        if cond_depth > 0 && line.contains("<x-slot") {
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
            brace_depth = count_char(line, '{') - count_char(line, '}');
            continue;
        }

        if in_render {
            brace_depth += count_char(line, '{') - count_char(line, '}');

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

fn join_window(lines: &[&str], start: usize, ahead: usize) -> String {
    let end = (start + ahead).min(lines.len().saturating_sub(1));
    lines[start..=end].join("\n")
}

fn count_char(s: &str, ch: char) -> isize {
    s.chars().filter(|&c| c == ch).count() as isize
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

pub struct Finding {
    pub file: String,
    pub line: usize,
    pub rule: &'static str,
    pub category: &'static str,
    pub severity: &'static str,
    pub message: String,
    pub snippet: String,
}

const UNSAFE_FOLD_CHECKS: &[(&str, &str)] = &[
    ("@auth", "authorization/auth directive depends on the current user"),
    ("@guest", "authorization/auth directive depends on the current user"),
    ("@can", "authorization/auth directive depends on the current user"),
    ("auth(", "auth() depends on the current user"),
    ("Auth::", "Auth:: depends on the current user"),
    ("session(", "session() depends on the active session"),
    ("Session::", "Session:: depends on the active session"),
    ("request(", "request() depends on the incoming HTTP request"),
    ("Request::", "Request:: depends on the incoming HTTP request"),
    ("@csrf", "CSRF token is per-session and must never be folded"),
    ("csrf_token(", "CSRF token is per-session and must never be folded"),
    ("csrf_field(", "CSRF token is per-session and must never be folded"),
    ("$errors", "validation $errors bag is per-request"),
    ("@error(", "validation @error is per-request"),
    ("old(", "old() reads flashed session input"),
    ("@once", "stack/once directive has per-request side effects"),
    ("@push", "stack/once directive has per-request side effects"),
    ("@prepend", "stack/once directive has per-request side effects"),
    ("<livewire:", "Livewire component mounts carry per-request snapshots"),
    ("@livewire", "Livewire component mounts carry per-request snapshots"),
    ("now(", "time-dependent call produces stale output if folded"),
    ("today(", "time-dependent call produces stale output if folded"),
    ("Carbon::", "time-dependent call produces stale output if folded"),
    ("Str::random(", "random or unique id call would freeze one value forever"),
    ("Str::uuid(", "random or unique id call would freeze one value forever"),
    ("Str::ulid(", "random or unique id call would freeze one value forever"),
    ("random_bytes(", "random or unique id call would freeze one value forever"),
    ("route(", "URL helper depends on runtime host/scheme or current request"),
    ("url(", "URL helper depends on runtime host/scheme or current request"),
    ("DB::", "database query must not run at template compile time"),
    ("$component", "$component is not available in compiled anonymous components"),
];

pub fn scan_source(rel: &str, source: &str) -> Vec<Finding> {
    let mut out = Vec::new();
    let is_blade = rel.ends_with(".blade.php");
    let is_component_file = is_blade && (rel.contains("views/components/") || rel.starts_with("components/"));
    let is_livewire = source.contains("extends Component")
        || source.contains("new class extends Component")
        || source.contains("wire:");
    let in_php_class = source.contains("extends Component") || source.contains("new class extends Component");
    let lines: Vec<&str> = source.lines().collect();

    if is_blade {
        if has_fold_true(source) {
            let stripped = strip_unblaze_and_comments(source);
            for (needle, reason) in UNSAFE_FOLD_CHECKS {
                if stripped.contains(needle) {
                    let line = find_line_containing(&lines, "@blaze")
                        .or_else(|| find_line_containing(&lines, "@perf"))
                        .unwrap_or(1);
                    out.push(Finding {
                        file: rel.to_string(),
                        line,
                        rule: "blade-unsafe-fold",
                        category: "blade",
                        severity: "error",
                        message: format!("fold: true component uses unsafe runtime state: {}", reason),
                        snippet: lines.get(line.saturating_sub(1)).copied().unwrap_or("").trim().to_string(),
                    });
                    break;
                }
            }
        }

        if is_component_file && has_app_prop(source) {
            let line = find_line_containing(&lines, "@props").unwrap_or(1);
            out.push(Finding {
                file: rel.to_string(),
                line,
                rule: "blade-app-prop",
                category: "blade",
                severity: "warn",
                message: "Component declares an `app` prop (safe in laravel-page-performance; crashes upstream livewire/blaze).".to_string(),
                snippet: lines.get(line.saturating_sub(1)).copied().unwrap_or("").trim().to_string(),
            });
        }

        if is_component_file && has_aware_in_comment(&lines) {
            let line = find_line_containing(&lines, "@aware").unwrap_or(1);
            out.push(Finding {
                file: rel.to_string(),
                line,
                rule: "blade-aware-in-comment",
                category: "blade",
                severity: "warn",
                message: "@aware appears inside a PHP comment (safe in laravel-page-performance; fails upstream livewire/blaze view:cache).".to_string(),
                snippet: lines.get(line.saturating_sub(1)).copied().unwrap_or("").trim().to_string(),
            });
        }
    }

    let mut loop_depth: usize = 0;
    let mut in_head = false;

    for (idx, line) in lines.iter().enumerate() {
        let n = idx + 1;
        let lower = line.to_ascii_lowercase();
        let prev1 = if idx > 0 { lines[idx - 1] } else { "" };
        let prev2 = if idx > 1 { lines[idx - 2] } else { "" };

        if lower.contains("<head") {
            in_head = true;
        }
        if lower.contains("</head>") {
            in_head = false;
        }

        if is_blade && (line.contains("@foreach(") || line.contains("@foreach ") || line.contains("@forelse(") || line.contains("@forelse ") || line.contains("@for(") || line.contains("@for ")) {
            loop_depth += 1;
            if is_livewire {
                let end = (idx + 6).min(lines.len().saturating_sub(1));
                let has_key = (idx..=end).any(|k| lines[k].contains("wire:key"));
                if !has_key {
                    out.push(Finding {
                        file: rel.to_string(),
                        line: n,
                        rule: "lw-foreach-no-key",
                        category: "livewire",
                        severity: "error",
                        message: "Loop in a Livewire view has no wire:key on its child element (causes morph bugs and wrong rows).".to_string(),
                        snippet: line.trim().to_string(),
                    });
                }
            }
        }

        if is_blade && (line.contains("@endforeach") || line.contains("@endforelse") || line.contains("@endfor")) {
            loop_depth = loop_depth.saturating_sub(1);
        }

        if is_blade && loop_depth > 0 {
            if let Some(tag_name) = extract_x_component_name(line) {
                out.push(Finding {
                    file: rel.to_string(),
                    line: n,
                    rule: "blade-component-in-loop",
                    category: "blade",
                    severity: "info",
                    message: format!("<x-{}> renders inside a loop — prime candidate for PagePerformance::optimize() compile, memo, or fold.", tag_name),
                    snippet: line.trim().to_string(),
                });
            }
        }

        if in_php_class {
            if let Some((prop_type, is_array)) = parse_public_property(line) {
                let locked = prev1.contains("#[Locked]") || prev2.contains("#[Locked]");
                let short = prop_type.trim_start_matches('?').rsplit('\\').next().unwrap_or("");
                let model_import = !short.is_empty() && source.contains(&format!("use App\\Models\\{};", short));

                if short == "Model" || short == "Collection" || short == "EloquentCollection" || model_import {
                    out.push(Finding {
                        file: rel.to_string(),
                        line: n,
                        rule: "lw-model-property",
                        category: "livewire",
                        severity: "warn",
                        message: "Public Eloquent model or collection property re-queries via the WRITE connection on hydrate. Prefer an ID + #[Computed].".to_string(),
                        snippet: line.trim().to_string(),
                    });
                }

                if is_array && !locked {
                    out.push(Finding {
                        file: rel.to_string(),
                        line: n,
                        rule: "lw-unbounded-array",
                        category: "livewire",
                        severity: "warn",
                        message: "Unlocked public array travels both ways in wire:snapshot on every interaction.".to_string(),
                        snippet: line.trim().to_string(),
                    });
                }
            }

            if line.contains("#[Computed(") && line.contains("cache:") && line.contains("true") && !line.contains("key:") {
                out.push(Finding {
                    file: rel.to_string(),
                    line: n,
                    rule: "lw-cached-computed-no-key",
                    category: "livewire",
                    severity: "error",
                    message: "#[Computed(cache: true)] without key: shares one cached value across all users and tenants.".to_string(),
                    snippet: line.trim().to_string(),
                });
            }
        }

        if is_blade && has_unthrottled_wire_model_live(line) {
            let context = format!("{}\n{}\n{}", prev2, prev1, line).to_ascii_lowercase();
            if context.contains("<input") || context.contains("<textarea") {
                out.push(Finding {
                    file: rel.to_string(),
                    line: n,
                    rule: "lw-live-text-input",
                    category: "livewire",
                    severity: "warn",
                    message: "wire:model.live on a text input fires one request per keystroke. Use .blur, .change, or .live.debounce.300ms.".to_string(),
                    snippet: line.trim().to_string(),
                });
            }
        }

        if is_blade && has_bare_wire_poll(line) {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "lw-poll-no-interval",
                category: "livewire",
                severity: "warn",
                message: "wire:poll without an interval polls every 2.5s continuously. Add an explicit interval (e.g. .30s) and .visible.".to_string(),
                snippet: line.trim().to_string(),
            });
        }

        if is_blade && has_alpine_blade_interpolation(line) {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "alpine-blade-interpolation",
                category: "alpine",
                severity: "error",
                message: "Blade {{ }} inside an Alpine expression attribute is HTML-escaped, not JS-escaped. Use @js() or data-* with $el.dataset.".to_string(),
                snippet: line.trim().to_string(),
            });
        }

        if is_blade && line.contains("x-for=") && !line.contains(":key") && !line.contains("x-bind:key") {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "alpine-x-for-no-key",
                category: "alpine",
                severity: "warn",
                message: "x-for without :key loses DOM identity on reorder or filter updates.".to_string(),
                snippet: line.trim().to_string(),
            });
        }

        if is_blade && in_head && lower.contains("<script") && lower.contains("src=")
            && !lower.contains("defer") && !lower.contains("async") && !lower.contains("type=\"module\"") && !lower.contains("type='module'")
        {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "cwv-render-blocking-script",
                category: "cwv",
                severity: "error",
                message: "Render-blocking <script src> in <head> without defer, async, or type=\"module\".".to_string(),
                snippet: line.trim().to_string(),
            });
        }

        if is_blade && lower.contains("<img") && lower.contains("fetchpriority=\"high\"") && lower.contains("loading=\"lazy\"") {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "cwv-lcp-lazy-conflict",
                category: "cwv",
                severity: "error",
                message: "<img> combines fetchpriority=\"high\" with loading=\"lazy\", which delays LCP.".to_string(),
                snippet: line.trim().to_string(),
            });
        }

        if is_blade && lower.contains("<link") && lower.contains("rel=\"preload\"") && lower.contains("as=\"font\"") && !lower.contains("crossorigin") {
            out.push(Finding {
                file: rel.to_string(),
                line: n,
                rule: "cwv-font-preload-no-crossorigin",
                category: "cwv",
                severity: "error",
                message: "Font preload lacks crossorigin attribute and will trigger a duplicate font download.".to_string(),
                snippet: line.trim().to_string(),
            });
        }
    }

    if !is_blade && source.contains("Illuminate\\View\\Component") && source.contains("extends Component") {
        let line = find_line_containing(&lines, "class ").unwrap_or(1);
        out.push(Finding {
            file: rel.to_string(),
            line,
            rule: "blade-class-component",
            category: "blade",
            severity: "info",
            message: "Class-based Blade component cannot be compiled to a fast anonymous function. Convert to an anonymous component if hot.".to_string(),
            snippet: lines.get(line.saturating_sub(1)).copied().unwrap_or("").trim().to_string(),
        });
    }

    out
}

fn find_line_containing(lines: &[&str], needle: &str) -> Option<usize> {
    lines.iter().position(|l| l.contains(needle)).map(|i| i + 1)
}

fn has_fold_true(source: &str) -> bool {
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

fn strip_unblaze_and_comments(source: &str) -> String {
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

fn has_app_prop(source: &str) -> bool {
    if let Some(idx) = source.find("@props(") {
        let slice = &source[idx..];
        if let Some(end) = slice.find(')') {
            let body = &slice[..end];
            return body.contains("'app'") || body.contains("\"app\"");
        }
    }
    false
}

fn has_aware_in_comment(lines: &[&str]) -> bool {
    lines.iter().any(|l| {
        if let Some(c) = l.find("//") {
            l[c..].contains("@aware")
        } else {
            l.contains("/*") && l.contains("@aware")
        }
    })
}

fn extract_x_component_name(line: &str) -> Option<&str> {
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

fn parse_public_property(line: &str) -> Option<(&str, bool)> {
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

fn has_unthrottled_wire_model_live(line: &str) -> bool {
    let Some(idx) = line.find("wire:model.live") else {
        return false;
    };
    let after = &line[idx + "wire:model.live".len()..];
    after.starts_with('=') || after.starts_with(' ') || after.is_empty()
}

fn has_bare_wire_poll(line: &str) -> bool {
    let Some(idx) = line.find("wire:poll") else {
        return false;
    };
    let after = &line[idx + "wire:poll".len()..];
    match after.chars().next() {
        None | Some('>') | Some(' ') | Some('=') | Some('"') | Some('\'') | Some('/') => true,
        _ => false,
    }
}

fn has_alpine_blade_interpolation(line: &str) -> bool {
    if line.contains("@js(") || line.contains("Js::from(") || !line.contains("{{") {
        return false;
    }
    for prefix in ["x-data=\"", "x-init=\"", "x-on:", "@click=\"", "@submit=\"", "@change=\"", "@input=\""] {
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

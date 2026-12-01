use crate::matchers::{
    contains_ascii_icase, extract_x_component_name, find_line_containing,
    has_alpine_blade_interpolation, has_app_prop, has_aware_in_comment, has_bare_wire_poll,
    has_fold_true, has_unthrottled_wire_model_live, parse_public_property,
    strip_unblaze_and_comments,
};

pub struct Finding {
    pub file: String,
    pub line: usize,
    pub rule: &'static str,
    pub category: &'static str,
    pub severity: &'static str,
    pub message: String,
    pub snippet: String,
}

pub const UNSAFE_FOLD_CHECKS: &[(&str, &str)] = &[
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
    ("DB::", "database query must not run at view compile time"),
    ("$component", "$component is not available in compiled anonymous components"),
];

pub fn scan_source(rel: &str, source: &str) -> Vec<Finding> {
    let is_blade = rel.ends_with(".blade.php");
    let in_php_class = source.contains("extends Component") || source.contains("new class extends Component");

    // Fast O(1) skip for plain PHP classes (controllers, models, jobs, migrations).
    if !is_blade && !in_php_class {
        return Vec::new();
    }

    let mut out = Vec::new();
    let is_component_file = is_blade && (rel.contains("views/components/") || rel.starts_with("components/"));
    let is_livewire = in_php_class || source.contains("wire:");
    let lines: Vec<&str> = source.lines().collect();

    if is_blade {
        if (source.contains("@blaze") || source.contains("@perf")) && has_fold_true(source) {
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

        if is_component_file && source.contains("@props") && has_app_prop(source) {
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

        if is_component_file && source.contains("@aware") && has_aware_in_comment(&lines) {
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
    let has_head_tag = is_blade && contains_ascii_icase(source, "<head");

    for (idx, line) in lines.iter().enumerate() {
        let n = idx + 1;
        let prev1 = if idx > 0 { lines[idx - 1] } else { "" };
        let prev2 = if idx > 1 { lines[idx - 2] } else { "" };
        let has_lt = line.as_bytes().contains(&b'<');

        if has_head_tag && has_lt {
            if contains_ascii_icase(line, "<head") {
                in_head = true;
            }
            if contains_ascii_icase(line, "</head>") {
                in_head = false;
            }
        }

        if is_blade && line.contains("@for") && (line.contains("@foreach(") || line.contains("@foreach ") || line.contains("@forelse(") || line.contains("@forelse ") || line.contains("@for(") || line.contains("@for ")) {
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

        if is_blade && line.contains("@endfor") && (line.contains("@endforeach") || line.contains("@endforelse") || line.contains("@endfor")) {
            loop_depth = loop_depth.saturating_sub(1);
        }

        if is_blade && loop_depth > 0 && has_lt && line.contains("<x-") {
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

        if is_blade && has_lt {
            if in_head
                && contains_ascii_icase(line, "<script")
                && contains_ascii_icase(line, "src=")
                && !contains_ascii_icase(line, "defer")
                && !contains_ascii_icase(line, "async")
                && !contains_ascii_icase(line, "type=\"module\"")
                && !contains_ascii_icase(line, "type='module'")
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

            if contains_ascii_icase(line, "<img")
                && contains_ascii_icase(line, "fetchpriority=\"high\"")
                && contains_ascii_icase(line, "loading=\"lazy\"")
            {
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

            if contains_ascii_icase(line, "<link")
                && contains_ascii_icase(line, "rel=\"preload\"")
                && contains_ascii_icase(line, "as=\"font\"")
                && !contains_ascii_icase(line, "crossorigin")
            {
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

    crate::extra_rules::scan_extra(rel, &lines, is_blade, in_php_class, &mut out);

    out
}

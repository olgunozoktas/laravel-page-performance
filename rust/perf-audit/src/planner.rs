use crate::blade_parse::{
    extract_directive_keys_from_clean, has_directive_word, has_var_ref, has_word_call,
    is_prop_pass_through_safe, split_raw_php_blocks, strip_blade_comments, strip_meta_directives,
    strip_php_comments,
};
use crate::matchers::strip_unblaze_and_comments;
use std::collections::BTreeMap;
use std::fs;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicUsize, Ordering};
use std::thread;

const DIRECTIVE_FOLD_CHECKS: &[(&str, &str)] = &[
    ("@auth", "authorization/auth directive depends on the current user"),
    ("@guest", "authorization/auth directive depends on the current user"),
    ("@can", "authorization/auth directive depends on the current user"),
    ("@cannot", "authorization/auth directive depends on the current user"),
    ("@canany", "authorization/auth directive depends on the current user"),
    ("@csrf", "CSRF token is per-session and must never be folded"),
    ("@once", "stack/once directive has per-request side effects"),
    ("@push", "stack/once directive has per-request side effects"),
    ("@pushOnce", "stack/once directive has per-request side effects"),
    ("@pushIf", "stack/once directive has per-request side effects"),
    ("@prepend", "stack/once directive has per-request side effects"),
    ("@prependOnce", "stack/once directive has per-request side effects"),
    ("@livewire", "Livewire component mounts carry per-request snapshots"),
];

const CALL_FOLD_CHECKS: &[(&str, &str)] = &[
    ("auth", "auth() or Auth:: depends on the current user"),
    ("session", "session() or Session:: depends on the active session"),
    ("request", "request() or Request:: depends on the incoming HTTP request"),
    ("csrf_token", "CSRF token is per-session and must never be folded"),
    ("csrf_field", "CSRF token is per-session and must never be folded"),
    ("old", "old() reads flashed session input"),
    ("now", "time-dependent call produces stale output if folded"),
    ("today", "time-dependent call produces stale output if folded"),
    ("time", "time-dependent call produces stale output if folded"),
    ("date", "time-dependent call produces stale output if folded"),
    ("rand", "random or unique id call would freeze one value forever"),
    ("mt_rand", "random or unique id call would freeze one value forever"),
    ("random_int", "random or unique id call would freeze one value forever"),
    ("random_bytes", "random or unique id call would freeze one value forever"),
    ("uniqid", "random or unique id call would freeze one value forever"),
    ("route", "URL helper depends on runtime host/scheme or current request"),
    ("url", "URL helper depends on runtime host/scheme or current request"),
    ("action", "URL helper depends on runtime host/scheme or current request"),
    ("asset", "URL helper depends on runtime host/scheme or current request"),
    ("__", "translation/locale helper depends on the active locale"),
    ("trans", "translation/locale helper depends on the active locale"),
    ("trans_choice", "translation/locale helper depends on the active locale"),
];

const STATIC_FOLD_CHECKS: &[(&str, &str)] = &[
    ("Auth::", "auth() or Auth:: depends on the current user"),
    ("Session::", "session() or Session:: depends on the active session"),
    ("Request::", "request() or Request:: depends on the incoming HTTP request"),
    ("@error(", "validation $errors bag is per-request"),
    ("<livewire:", "Livewire component mounts carry per-request snapshots"),
    ("Carbon::", "time-dependent call produces stale output if folded"),
    ("Str::random(", "random or unique id call would freeze one value forever"),
    ("Str::uuid(", "random or unique id call would freeze one value forever"),
    ("Str::ulid(", "random or unique id call would freeze one value forever"),
    ("@lang(", "translation/locale helper depends on the active locale"),
    ("->getLocale(", "translation/locale helper depends on the active locale"),
    ("DB::", "database query must not run at view compile time"),
];

pub struct ComponentPlan {
    pub name: String,
    pub path: String,
    pub directory: String,
    pub strategy: &'static str,
    pub safe_props: Vec<String>,
    pub unsafe_props: Vec<String>,
    pub reasons: Vec<String>,
    pub is_leaf: bool,
}

pub struct DirectoryCounts {
    pub fold: usize,
    pub memo: usize,
    pub compile: usize,
    pub exclude: usize,
    pub recommended: &'static str,
}

pub struct PlanOutput {
    pub total: usize,
    pub fold: usize,
    pub memo: usize,
    pub compile: usize,
    pub exclude: usize,
    pub directories: BTreeMap<String, DirectoryCounts>,
    pub components: Vec<ComponentPlan>,
}

pub fn analyze_directories(dirs: &[PathBuf], base_path: Option<&Path>) -> PlanOutput {
    let mut pairs: Vec<(PathBuf, PathBuf)> = Vec::new();
    for root in dirs {
        if !root.is_dir() {
            continue;
        }
        let real_root = fs::canonicalize(root).unwrap_or_else(|_| root.clone());
        let mut files = Vec::new();
        collect_blade_files(&real_root, &mut files);
        for f in files {
            pairs.push((f, real_root.clone()));
        }
    }

    let total_files = pairs.len();
    let real_base = base_path.map(|p| fs::canonicalize(p).unwrap_or_else(|_| p.to_path_buf()));

    let mut components = if total_files == 0 {
        Vec::new()
    } else {
        let workers = thread::available_parallelism()
            .map(|n| n.get())
            .unwrap_or(4)
            .min(total_files);
        let cursor = AtomicUsize::new(0);
        let pairs_ref = &pairs;
        let base_ref = real_base.as_deref();
        let mut all = Vec::with_capacity(total_files);

        thread::scope(|scope| {
            let mut handles = Vec::with_capacity(workers);
            for _ in 0..workers {
                let cursor_ref = &cursor;
                handles.push(scope.spawn(move || {
                    let mut local = Vec::new();
                    loop {
                        let idx = cursor_ref.fetch_add(1, Ordering::Relaxed);
                        if idx >= pairs_ref.len() {
                            break;
                        }
                        let (ref file_path, ref root_dir) = pairs_ref[idx];
                        local.push(classify_file(file_path, root_dir, base_ref));
                    }
                    local
                }));
            }
            for h in handles {
                if let Ok(part) = h.join() {
                    all.extend(part);
                }
            }
        });
        all
    };

    components.sort_by(|a, b| a.name.cmp(&b.name));

    let mut fold = 0;
    let mut memo = 0;
    let mut compile = 0;
    let mut exclude = 0;
    let mut directories: BTreeMap<String, DirectoryCounts> = BTreeMap::new();

    for c in &components {
        let entry = directories.entry(c.directory.clone()).or_insert(DirectoryCounts {
            fold: 0,
            memo: 0,
            compile: 0,
            exclude: 0,
            recommended: "compile",
        });
        match c.strategy {
            "fold" => {
                fold += 1;
                entry.fold += 1;
            }
            "memo" => {
                memo += 1;
                entry.memo += 1;
            }
            "exclude" => {
                exclude += 1;
                entry.exclude += 1;
            }
            _ => {
                compile += 1;
                entry.compile += 1;
            }
        }
    }

    for entry in directories.values_mut() {
        entry.recommended = if entry.compile == 0 && entry.exclude == 0 && entry.fold > 0 && entry.memo == 0 {
            "fold"
        } else if entry.compile == 0 && entry.exclude == 0 && (entry.memo > 0 || entry.fold > 0) {
            if entry.fold >= entry.memo {
                "fold"
            } else {
                "memo"
            }
        } else {
            "compile"
        };
    }

    PlanOutput {
        total: components.len(),
        fold,
        memo,
        compile,
        exclude,
        directories,
        components,
    }
}

fn classify_file(file_path: &Path, root_dir: &Path, base_path: Option<&Path>) -> ComponentPlan {
    let source = fs::read_to_string(file_path).unwrap_or_default();
    let is_leaf = !source.contains("<x-")
        && !source.contains("@include")
        && !source.contains("view(")
        && !source.contains("<livewire:")
        && !source.contains("@livewire");

    let rel_path = relative_path(file_path, base_path);
    let dir_path = relative_path(file_path.parent().unwrap_or(root_dir), base_path);
    let rel_to_root = file_path
        .strip_prefix(root_dir)
        .unwrap_or(file_path)
        .to_string_lossy()
        .replace('\\', "/");
    let mut name = rel_to_root
        .strip_suffix(".blade.php")
        .unwrap_or(&rel_to_root)
        .replace('/', ".");
    if let Some(stripped) = name.strip_suffix(".index") {
        name = stripped.to_string();
    }

    let no_blade = strip_blade_comments(&source);
    let (template_no_php, _) = split_raw_php_blocks(&no_blade);
    let props = extract_directive_keys_from_clean(&template_no_php, "@props");
    let aware = extract_directive_keys_from_clean(&template_no_php, "@aware");
    let no_comments = strip_php_comments(&no_blade);
    let stripped = strip_unblaze_and_comments(&no_comments);

    if has_var_ref(&stripped, "component") {
        return ComponentPlan {
            name,
            path: rel_path,
            directory: dir_path,
            strategy: "exclude",
            safe_props: Vec::new(),
            unsafe_props: props,
            reasons: vec!["reads $component, which only exists in standard Blade component rendering".to_string()],
            is_leaf,
        };
    }

    let mut fold_reasons = collect_unsafe_fold_reasons(&stripped);
    let (safe_props, unsafe_props) = classify_props(&no_blade, &props);

    if !fold_reasons.is_empty() || !aware.is_empty() {
        if !aware.is_empty() {
            fold_reasons.push(format!("uses @aware({})", aware.join(", ")));
        }
        return ComponentPlan {
            name,
            path: rel_path,
            directory: dir_path,
            strategy: "compile",
            safe_props,
            unsafe_props,
            reasons: fold_reasons,
            is_leaf,
        };
    }

    if unsafe_props.is_empty() {
        let reason = if safe_props.is_empty() {
            "pure static/pass-through component".to_string()
        } else {
            format!("all @props are pass-through safe: {}", safe_props.join(", "))
        };
        return ComponentPlan {
            name,
            path: rel_path,
            directory: dir_path,
            strategy: "fold",
            safe_props,
            unsafe_props: Vec::new(),
            reasons: vec![reason],
            is_leaf,
        };
    }

    let reason = format!("pure component branching on dynamic props: {}", unsafe_props.join(", "));
    ComponentPlan {
        name,
        path: rel_path,
        directory: dir_path,
        strategy: "memo",
        safe_props,
        unsafe_props,
        reasons: vec![reason],
        is_leaf,
    }
}

fn collect_unsafe_fold_reasons(stripped: &str) -> Vec<String> {
    let mut reasons: Vec<String> = Vec::new();
    let mut push_unique = |reason: &str| {
        if !reasons.iter().any(|r| r == reason) {
            reasons.push(reason.to_string());
        }
    };

    for &(dir, reason) in DIRECTIVE_FOLD_CHECKS {
        if has_directive_word(stripped, dir) {
            push_unique(reason);
        }
    }
    for &(func, reason) in CALL_FOLD_CHECKS {
        if has_word_call(stripped, func) {
            push_unique(reason);
        }
    }
    for &(needle, reason) in STATIC_FOLD_CHECKS {
        if stripped.contains(needle) {
            push_unique(reason);
        }
    }
    if has_var_ref(stripped, "errors") {
        push_unique("validation $errors bag is per-request");
    }
    if has_var_ref(stripped, "component") {
        push_unique("$component is not available in compiled anonymous components");
    }
    reasons
}

fn classify_props(no_blade_comments: &str, props: &[String]) -> (Vec<String>, Vec<String>) {
    if props.is_empty() {
        return (Vec::new(), Vec::new());
    }

    let body = strip_meta_directives(no_blade_comments);
    let (template_only, php_blocks) = split_raw_php_blocks(&body);
    let mut safe = Vec::new();
    let mut unsafe_list = Vec::new();

    for prop in props {
        if is_prop_pass_through_safe(prop, &template_only, &php_blocks) {
            safe.push(prop.clone());
        } else {
            unsafe_list.push(prop.clone());
        }
    }
    (safe, unsafe_list)
}

fn collect_blade_files(dir: &Path, out: &mut Vec<PathBuf>) {
    let Ok(entries) = fs::read_dir(dir) else {
        return;
    };
    for entry in entries.flatten() {
        let Ok(ft) = entry.file_type() else {
            continue;
        };
        let path = entry.path();
        let is_dir = ft.is_dir() || (ft.is_symlink() && path.is_dir());
        if is_dir {
            collect_blade_files(&path, out);
        } else if path.file_name().and_then(|n| n.to_str()).is_some_and(|n| n.ends_with(".blade.php")) {
            out.push(path);
        }
    }
}

fn relative_path(path: &Path, base: Option<&Path>) -> String {
    if let Some(b) = base {
        if let Ok(rel) = path.strip_prefix(b) {
            return rel.to_string_lossy().replace('\\', "/");
        }
    }
    path.to_string_lossy().replace('\\', "/")
}

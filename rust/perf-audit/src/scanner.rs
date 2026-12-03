use crate::php_rules::scan_php_source;
use crate::rules::{scan_source, Finding};
use std::fs;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicUsize, Ordering};
use std::thread;

const SKIP_DIRS: &[&str] = &["vendor", "node_modules", ".git", "storage", "bootstrap"];

pub fn scan_parallel(
    root: &Path,
    category: Option<&str>,
    explicit_files: Option<&[PathBuf]>,
) -> (usize, Vec<Finding>) {
    let files = match explicit_files {
        Some(list) => list.iter().filter(|p| p.is_file()).cloned().collect(),
        None => collect_files(root),
    };
    let total = files.len();

    if total == 0 {
        return (0, Vec::new());
    }

    let workers = thread::available_parallelism()
        .map(|n| n.get())
        .unwrap_or(4)
        .min(total);

    let base = root.to_path_buf();
    let cursor = AtomicUsize::new(0);
    let mut all_findings: Vec<Finding> = Vec::new();

    // Chunked lock-free work-stealing reduces atomic cache-line contention while
    // keeping all CPU cores busy even when large templates cluster in one directory.
    const CHUNK: usize = 4;

    thread::scope(|scope| {
        let mut handles = Vec::with_capacity(workers);

        for _ in 0..workers {
            let files_ref = &files;
            let base_ref = &base;
            let cursor_ref = &cursor;

            handles.push(scope.spawn(move || {
                let mut local = Vec::new();
                loop {
                    let start = cursor_ref.fetch_add(CHUNK, Ordering::Relaxed);
                    if start >= files_ref.len() {
                        break;
                    }
                    let end = (start + CHUNK).min(files_ref.len());
                    for path in &files_ref[start..end] {
                        let Ok(bytes) = fs::read(path) else {
                            continue;
                        };
                        let rel = relative_path(path, base_ref);

                        // Blade/Livewire/Alpine rules read UTF-8 text; the plain-PHP rules read bytes, as PHP does.
                        let legacy = std::str::from_utf8(&bytes)
                            .map(|source| scan_source(&rel, source))
                            .unwrap_or_default();

                        for f in legacy.into_iter().chain(scan_php_source(&rel, &bytes)) {
                            if let Some(cat) = category {
                                if f.category != cat {
                                    continue;
                                }
                            }
                            local.push(f);
                        }
                    }
                }
                local
            }));
        }

        for handle in handles {
            if let Ok(part) = handle.join() {
                all_findings.extend(part);
            }
        }
    });

    all_findings.sort_by(|a, b| {
        a.file
            .cmp(&b.file)
            .then(a.line.cmp(&b.line))
            .then(a.rule.cmp(&b.rule))
    });

    (total, all_findings)
}

/// The path relative to the scan root, as `CodeAuditor` writes it: the full
/// path when the root is the file itself or the file is outside the root.
fn relative_path(path: &Path, base: &Path) -> String {
    let rel = match path.strip_prefix(base) {
        Ok(r) if !r.as_os_str().is_empty() => r,
        _ => path,
    };
    rel.to_string_lossy().replace('\\', "/")
}

fn collect_files(root: &Path) -> Vec<PathBuf> {
    if root.is_file() {
        return vec![root.to_path_buf()];
    }

    let mut roots = Vec::new();
    let app_dir = root.join("app");
    let views_dir = root.join("resources").join("views");

    if app_dir.is_dir() || views_dir.is_dir() {
        if app_dir.is_dir() {
            roots.push(app_dir);
        }
        if views_dir.is_dir() {
            roots.push(views_dir);
        }
    } else if root.is_dir() {
        roots.push(root.to_path_buf());
    }

    let mut files = Vec::new();
    for dir in roots {
        walk_dir(&dir, &mut files);
    }
    files
}

fn walk_dir(dir: &Path, out: &mut Vec<PathBuf>) {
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
            if let Some(name) = path.file_name().and_then(|s| s.to_str()) {
                if SKIP_DIRS.contains(&name) {
                    continue;
                }
            }
            walk_dir(&path, out);
        } else if path.extension().and_then(|e| e.to_str()) == Some("php") {
            out.push(path);
        }
    }
}

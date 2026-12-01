use crate::rules::{scan_source, Finding};
use std::fs;
use std::path::{Path, PathBuf};
use std::thread;

const SKIP_DIRS: &[&str] = &["vendor", "node_modules", ".git", "storage", "bootstrap"];

pub fn scan_parallel(root: &Path, category: Option<&str>) -> (usize, Vec<Finding>) {
    let files = collect_files(root);
    let total = files.len();

    if total == 0 {
        return (0, Vec::new());
    }

    let workers = thread::available_parallelism()
        .map(|n| n.get())
        .unwrap_or(4)
        .min(total);

    let chunk_size = (total + workers - 1) / workers;
    let base = root.to_path_buf();
    let mut all_findings: Vec<Finding> = Vec::new();

    thread::scope(|scope| {
        let mut handles = Vec::with_capacity(workers);

        for chunk in files.chunks(chunk_size) {
            let base_ref = &base;
            handles.push(scope.spawn(move || {
                let mut local = Vec::new();
                for path in chunk {
                    let Ok(source) = fs::read_to_string(path) else {
                        continue;
                    };
                    let rel = path
                        .strip_prefix(base_ref)
                        .unwrap_or(path)
                        .to_string_lossy()
                        .replace('\\', "/");

                    for f in scan_source(&rel, &source) {
                        if let Some(cat) = category {
                            if f.category != cat {
                                continue;
                            }
                        }
                        local.push(f);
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
            .then(a.rule.cmp(b.rule))
    });

    (total, all_findings)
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
    files.sort();
    files
}

fn walk_dir(dir: &Path, out: &mut Vec<PathBuf>) {
    let Ok(entries) = fs::read_dir(dir) else {
        return;
    };

    for entry in entries.flatten() {
        let path = entry.path();
        if path.is_dir() {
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

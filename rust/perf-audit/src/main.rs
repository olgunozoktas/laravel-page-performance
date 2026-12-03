mod blade_parse;
mod extra_rules;
mod matchers;
mod php_lexer;
mod php_loop_tracker;
mod php_rules;
mod php_text;
mod planner;
mod rules;
mod scanner;

use std::env;
use std::fs;
use std::io::{self, BufWriter, Write};
use std::path::PathBuf;
use std::process;
use std::time::Instant;

fn main() {
    let args: Vec<String> = env::args().skip(1).collect();

    if args.is_empty() || args.iter().any(|a| a == "-h" || a == "--help") {
        eprintln!("Usage: perf-audit <path> [--category blade|livewire|alpine|cwv|database|cache|network|config|queue] [--files-from <file>]");
        eprintln!("       perf-audit --plan <dir...> [--base <base_path>]");
        process::exit(if args.is_empty() { 2 } else { 0 });
    }

    if args.iter().any(|a| a == "--version" || a == "-V") {
        println!("perf-audit {}", env!("CARGO_PKG_VERSION"));
        process::exit(0);
    }

    if args[0] == "--plan" {
        run_plan_mode(&args[1..]);
        return;
    }

    let root = PathBuf::from(&args[0]);
    let mut category: Option<String> = None;
    let mut files_from: Option<PathBuf> = None;

    let mut i = 1;
    while i < args.len() {
        if args[i] == "--category" && i + 1 < args.len() {
            category = Some(args[i + 1].clone());
            i += 2;
        } else if args[i] == "--files-from" && i + 1 < args.len() {
            files_from = Some(PathBuf::from(&args[i + 1]));
            i += 2;
        } else {
            i += 1;
        }
    }

    if !root.exists() {
        eprintln!("Path does not exist: {}", root.display());
        process::exit(2);
    }

    let explicit_files: Option<Vec<PathBuf>> = files_from.as_ref().and_then(|list_path| {
        fs::read_to_string(list_path).ok().map(|raw| {
            raw.lines()
                .map(str::trim)
                .filter(|l| !l.is_empty())
                .map(PathBuf::from)
                .collect()
        })
    });

    let started = Instant::now();
    let (file_count, findings) =
        scanner::scan_parallel(&root, category.as_deref(), explicit_files.as_deref());
    let elapsed_ms = started.elapsed().as_secs_f64() * 1000.0;

    let stdout = io::stdout();
    let mut out = BufWriter::new(stdout.lock());
    let _ = write!(
        out,
        "{{\"engine\":\"rust\",\"version\":\"{}\",\"php_rules\":true,\"files\":{},\"elapsed_ms\":{:.2},\"findings\":[",
        env!("CARGO_PKG_VERSION"),
        file_count,
        elapsed_ms
    );

    for (idx, f) in findings.iter().enumerate() {
        if idx > 0 {
            let _ = out.write_all(b",");
        }
        let _ = write!(
            out,
            "{{\"file\":\"{}\",\"line\":{},\"rule\":\"{}\",\"category\":\"{}\",\"severity\":\"{}\",\"message\":\"{}\",\"snippet\":\"{}\"}}",
            json_escape(&f.file),
            f.line,
            json_escape(f.rule),
            json_escape(f.category),
            json_escape(f.severity),
            json_escape(&f.message),
            json_escape(&f.snippet),
        );
    }
    let _ = out.write_all(b"]}\n");
    let _ = out.flush();

    let has_error = findings.iter().any(|f| f.severity == "error");
    process::exit(if has_error { 1 } else { 0 });
}

fn run_plan_mode(args: &[String]) {
    let mut dirs: Vec<PathBuf> = Vec::new();
    let mut base: Option<PathBuf> = None;
    let mut i = 0;

    while i < args.len() {
        if args[i] == "--base" && i + 1 < args.len() {
            base = Some(PathBuf::from(&args[i + 1]));
            i += 2;
        } else {
            dirs.push(PathBuf::from(&args[i]));
            i += 1;
        }
    }

    let started = Instant::now();
    let plan = planner::analyze_directories(&dirs, base.as_deref());
    let elapsed_ms = started.elapsed().as_secs_f64() * 1000.0;

    let stdout = io::stdout();
    let mut out = BufWriter::new(stdout.lock());

    let _ = write!(
        out,
        "{{\"engine\":\"rust\",\"elapsed_ms\":{:.2},\"summary\":{{\"total\":{},\"fold\":{},\"memo\":{},\"compile\":{},\"exclude\":{}}},\"directories\":{{",
        elapsed_ms, plan.total, plan.fold, plan.memo, plan.compile, plan.exclude
    );

    for (idx, (dir, c)) in plan.directories.iter().enumerate() {
        if idx > 0 {
            let _ = out.write_all(b",");
        }
        let _ = write!(
            out,
            "\"{}\":{{\"fold\":{},\"memo\":{},\"compile\":{},\"exclude\":{},\"recommended\":\"{}\"}}",
            json_escape(dir),
            c.fold,
            c.memo,
            c.compile,
            c.exclude,
            c.recommended
        );
    }

    let _ = out.write_all(b"},\"components\":[");
    for (idx, comp) in plan.components.iter().enumerate() {
        if idx > 0 {
            let _ = out.write_all(b",");
        }
        let _ = write!(
            out,
            "{{\"name\":\"{}\",\"path\":\"{}\",\"directory\":\"{}\",\"strategy\":\"{}\",\"safe_props\":[{}],\"unsafe_props\":[{}],\"reasons\":[{}],\"is_leaf\":{}}}",
            json_escape(&comp.name),
            json_escape(&comp.path),
            json_escape(&comp.directory),
            comp.strategy,
            json_string_list(&comp.safe_props),
            json_string_list(&comp.unsafe_props),
            json_string_list(&comp.reasons),
            if comp.is_leaf { "true" } else { "false" }
        );
    }
    let _ = out.write_all(b"]}\n");
    let _ = out.flush();
}

fn json_string_list(items: &[String]) -> String {
    items
        .iter()
        .map(|s| format!("\"{}\"", json_escape(s)))
        .collect::<Vec<_>>()
        .join(",")
}

fn json_escape(input: &str) -> String {
    let mut out = String::with_capacity(input.len() + 8);
    for ch in input.chars() {
        match ch {
            '"' => out.push_str("\\\""),
            '\\' => out.push_str("\\\\"),
            '\n' => out.push_str("\\n"),
            '\r' => out.push_str("\\r"),
            '\t' => out.push_str("\\t"),
            c if (c as u32) < 0x20 => out.push_str(&format!("\\u{:04x}", c as u32)),
            c => out.push(c),
        }
    }
    out
}

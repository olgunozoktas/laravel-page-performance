mod matchers;
mod rules;
mod scanner;

use std::env;
use std::path::PathBuf;
use std::process;
use std::time::Instant;

fn main() {
    let args: Vec<String> = env::args().skip(1).collect();

    if args.is_empty() || args.iter().any(|a| a == "-h" || a == "--help") {
        eprintln!("Usage: perf-audit <path> [--category blade|livewire|alpine|cwv]");
        process::exit(if args.is_empty() { 2 } else { 0 });
    }

    let root = PathBuf::from(&args[0]);
    let mut category: Option<String> = None;

    let mut i = 1;
    while i < args.len() {
        if args[i] == "--category" && i + 1 < args.len() {
            category = Some(args[i + 1].clone());
            i += 2;
        } else {
            i += 1;
        }
    }

    if !root.exists() {
        eprintln!("Path does not exist: {}", root.display());
        process::exit(2);
    }

    let started = Instant::now();
    let (file_count, findings) = scanner::scan_parallel(&root, category.as_deref());
    let elapsed_ms = started.elapsed().as_secs_f64() * 1000.0;

    print!("{{\"engine\":\"rust\",\"files\":{},\"elapsed_ms\":{:.2},\"findings\":[", file_count, elapsed_ms);
    for (idx, f) in findings.iter().enumerate() {
        if idx > 0 {
            print!(",");
        }
        print!(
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
    println!("]}}");

    let has_error = findings.iter().any(|f| f.severity == "error");
    process::exit(if has_error { 1 } else { 0 });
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

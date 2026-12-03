//! The 7 token-verified plain-PHP rules: a port of `PhpCodeRules` (the same
//! Strategy / Rule Module shape). Rule IDs, severities, messages, snippets and
//! line numbers match the PHP class exactly; `RustAuditV2AndRulesTest` checks it.
//!
//! 1. `php-query-in-loop`  2. `php-cache-in-loop`  3. `php-http-in-loop`
//! 4. `php-unbounded-get`  5. `php-collection-count`  6. `php-env-outside-config`
//! 7. `php-job-missing-without-relations`

use crate::php_lexer::{tokenize, Kind, Token};
use crate::php_loop_tracker::LoopTracker;
use crate::php_text::{
    class_has_extends, contains, is_all_count, is_batched_table_write, is_get_count, php_trim,
    split_lines,
};
use crate::rules::Finding;
use std::collections::HashSet;

const LOOP_DB_STATIC_METHODS: &[&str] = &[
    "find",
    "findOrFail",
    "findMany",
    "where",
    "whereIn",
    "first",
    "firstOrCreate",
    "firstOrFail",
    "updateOrCreate",
    "create",
    "insert",
    "table",
    "select",
    "statement",
];
const LOOP_DB_INSTANCE_METHODS: &[&str] = &[
    "save",
    "update",
    "delete",
    "forceDelete",
    "fresh",
    "refresh",
];
const CACHE_METHODS: &[&str] = &[
    "get",
    "put",
    "remember",
    "rememberForever",
    "has",
    "forget",
    "add",
];
const HTTP_METHODS: &[&str] = &["get", "post", "put", "patch", "delete", "head", "send"];
const NON_MODEL_ALL_CLASSES: &[&str] = &[
    "Arr",
    "Artisan",
    "Auth",
    "Broadcast",
    "Bus",
    "Cache",
    "Carbon",
    "Collection",
    "Config",
    "Cookie",
    "Crypt",
    "DB",
    "Event",
    "File",
    "Gate",
    "Hash",
    "Http",
    "Lang",
    "Log",
    "Mail",
    "Notification",
    "Number",
    "Queue",
    "RateLimiter",
    "Redirect",
    "Request",
    "Response",
    "Route",
    "Schema",
    "Session",
    "Storage",
    "Str",
    "URL",
    "Validator",
    "View",
];
const QUERY_IN_LOOP_SKIP_CLASSES: &[&str] = &[
    "Arr",
    "Str",
    "Collection",
    "Cache",
    "Http",
    "Carbon",
    "Route",
    "View",
    "Config",
    "Session",
    "File",
    "Storage",
    "Log",
    "Event",
];

fn listed(list: &[&str], text: &[u8]) -> bool {
    list.iter().any(|w| w.as_bytes() == text)
}

fn lossy(bytes: &[u8]) -> String {
    String::from_utf8_lossy(bytes).into_owned()
}

struct Ctx<'a> {
    rel: &'a str,
    src: &'a [u8],
    toks: Vec<Token>,
    lines: Vec<&'a [u8]>,
    out: Vec<Finding>,
    reported: HashSet<(&'static str, usize)>,
}

impl Ctx<'_> {
    fn text(&self, i: usize) -> &[u8] {
        self.toks[i].text(self.src)
    }

    fn line_text(&self, line: usize) -> &[u8] {
        line.checked_sub(1)
            .and_then(|i| self.lines.get(i))
            .copied()
            .unwrap_or(b"")
    }

    fn next_sig(&self, start: usize) -> Option<usize> {
        (start..self.toks.len()).find(|&i| !self.toks[i].is_trivia())
    }

    fn prev_sig(&self, start: Option<usize>) -> Option<usize> {
        start.and_then(|s| (0..=s).rev().find(|&i| !self.toks[i].is_trivia()))
    }

    fn add_unique(
        &mut self,
        line: usize,
        rule: &'static str,
        category: &'static str,
        severity: &'static str,
        message: String,
    ) {
        if !self.reported.insert((rule, line)) {
            return;
        }
        let snippet = lossy(php_trim(self.line_text(line)));
        self.out.push(Finding {
            file: self.rel.to_string(),
            line,
            rule,
            category,
            severity,
            message,
            snippet,
        });
    }
}

pub fn scan_php_source(rel: &str, src: &[u8]) -> Vec<Finding> {
    if rel.ends_with(".blade.php") || !contains(src, b"<?php") {
        return Vec::new();
    }

    let mut cx = Ctx {
        rel,
        src,
        toks: tokenize(src),
        lines: split_lines(src),
        out: Vec::new(),
        reported: HashSet::new(),
    };
    let is_config_file = rel.starts_with("config/") || rel.contains("/config/");
    let is_migration_or_seeder = rel.contains("migrations/") || rel.contains("seeders/");
    let class_extends = class_has_extends(src);

    scan_job_relations(&mut cx);

    let mut tracker = LoopTracker::default();

    for i in 0..cx.toks.len() {
        if cx.toks[i].is_trivia() {
            continue;
        }

        let prev_sig = cx.prev_sig(i.checked_sub(1));
        if tracker.advance(&cx.toks, src, i, prev_sig) {
            continue;
        }

        let in_loop = tracker.in_loop();
        let in_chunk_loop = tracker.in_chunk_loop();
        let tok = cx.toks[i];
        let line = tok.line;

        // 6. php-env-outside-config
        if !is_config_file && tok.kind == Kind::Ident && tok.text(src).eq_ignore_ascii_case(b"env")
        {
            let next = cx.next_sig(i + 1);
            let prev_ok = prev_sig.is_none_or(|p| {
                let pt = &cx.toks[p];
                !(matches!(
                    pt.kind,
                    Kind::ObjectOp | Kind::NullsafeOp | Kind::DoubleColon
                ) || (pt.kind == Kind::Ident && pt.text(src).eq_ignore_ascii_case(b"function")))
            });
            if next.is_some_and(|n| cx.text(n) == b"(") && prev_ok {
                cx.add_unique(line, "php-env-outside-config", "config", "error", "env() called outside config/ returns null once `php artisan config:cache` is active. Read via config() instead.".to_string());
            }
        }

        match tok.kind {
            Kind::DoubleColon => static_call(
                &mut cx,
                i,
                line,
                in_loop,
                in_chunk_loop,
                is_migration_or_seeder,
                class_extends,
            ),
            Kind::ObjectOp | Kind::NullsafeOp => {
                instance_call(&mut cx, i, line, in_loop, is_migration_or_seeder)
            }
            _ => {}
        }
    }

    cx.out
}

/// The method token and the `(` after it, for `Class::method(` and `->method(`.
fn call_parts(cx: &Ctx, op: usize) -> Option<(usize, usize)> {
    let method = cx.next_sig(op + 1)?;
    let open = cx.next_sig(method + 1)?;
    (cx.toks[method].kind == Kind::Ident && cx.text(open) == b"(").then_some((method, open))
}

fn static_call(
    cx: &mut Ctx,
    i: usize,
    line: usize,
    in_loop: bool,
    in_chunk_loop: bool,
    migration: bool,
    class_extends: bool,
) {
    let Some(class_idx) = cx.prev_sig(i.checked_sub(1)) else {
        return;
    };
    let Some((method_idx, open_idx)) = call_parts(cx, i) else {
        return;
    };
    let class = cx.text(class_idx).to_vec();
    let method = cx.text(method_idx).to_vec();
    let (class_s, method_s) = (lossy(&class), lossy(&method));
    let line_text = cx.line_text(line).to_vec();

    if method == b"all" {
        let first_arg = cx.next_sig(open_idx + 1);
        let eloquent_args = first_arg.is_some_and(|a| matches!(cx.text(a), b")" | b"["));
        let self_non_model = (class == b"self" || class == b"static") && !class_extends;

        if is_all_count(&line_text) {
            // 5. php-collection-count
            cx.add_unique(line, "php-collection-count", "database", "warn", "::all()->count() hydrates every row into PHP memory just to count. Use ::count() in SQL instead.".to_string());
        } else if !migration
            && eloquent_args
            && !self_non_model
            && !listed(NON_MODEL_ALL_CLASSES, &class)
        {
            // 4. php-unbounded-get
            cx.add_unique(line, "php-unbounded-get", "database", "warn", format!("{class_s}::all() loads the entire table into memory without limit/select. Prefer select(), paginate(), or cursor()/chunkById()."));
        }
    }

    // 2. php-cache-in-loop
    if in_loop && class == b"Cache" && listed(CACHE_METHODS, &method) {
        cx.add_unique(line, "php-cache-in-loop", "cache", "warn", format!("Cache::{method_s}() inside a loop causes per-item cache round-trips. Batch with Cache::many() or memoize with Cache::memo()."));
    }

    // 3. php-http-in-loop
    if in_loop && class == b"Http" && listed(HTTP_METHODS, &method) {
        cx.add_unique(line, "php-http-in-loop", "network", "error", format!("Http::{method_s}() inside a loop runs sequential network round-trips. Batch concurrently with Http::pool()."));
    }

    // 1. php-query-in-loop (static DB/Model calls)
    let batched = method == b"insert" || (method == b"table" && is_batched_table_write(&line_text));
    if in_loop
        && !migration
        && listed(LOOP_DB_STATIC_METHODS, &method)
        && !listed(QUERY_IN_LOOP_SKIP_CLASSES, &class)
        && !(in_chunk_loop && batched)
    {
        cx.add_unique(line, "php-query-in-loop", "database", "error", format!("{class_s}::{method_s}() inside a loop triggers N+1 queries or per-row writes. Batch with whereIn(), upsert(), insert(), or eager-load with()."));
    }
}

fn instance_call(cx: &mut Ctx, i: usize, line: usize, in_loop: bool, migration: bool) {
    let Some((method_idx, _)) = call_parts(cx, i) else {
        return;
    };
    let method = cx.text(method_idx).to_vec();

    // 5. php-collection-count: ->get()->count()
    if method == b"get" && is_get_count(cx.line_text(line)) {
        cx.add_unique(line, "php-collection-count", "database", "warn", "->get()->count() hydrates all matching rows into PHP before counting. Replace with ->count() or withCount().".to_string());
    }

    // 1. php-query-in-loop (instance writes inside a loop)
    if in_loop && !migration && listed(LOOP_DB_INSTANCE_METHODS, &method) {
        let method_s = lossy(&method);
        cx.add_unique(line, "php-query-in-loop", "database", "error", format!("->{method_s}() inside a loop issues one SQL write/query per iteration. Batch with bulk update/upsert/delete."));
    }
}

/// 7. `php-job-missing-without-relations`: added first, outside the unique set (as in PHP).
fn scan_job_relations(cx: &mut Ctx) {
    let src = cx.src;
    if !contains(src, b"ShouldQueue") || !contains(src, b"SerializesModels") {
        return;
    }
    if contains(src, b"WithoutRelations") || contains(src, b"withoutRelations(") {
        return;
    }

    let hit = cx
        .lines
        .iter()
        .position(|l| contains(l, b"SerializesModels") && contains(l, b"use "));

    if let Some(idx) = hit {
        let snippet = lossy(php_trim(cx.lines[idx]));
        cx.out.push(Finding {
            file: cx.rel.to_string(),
            line: idx + 1,
            rule: "php-job-missing-without-relations",
            category: "queue",
            severity: "warn",
            message: "Queued job uses SerializesModels without #[WithoutRelations] (loaded Eloquent relations bloat queue payloads and re-query on unserialize).".to_string(),
            snippet,
        });
    }
}

#[cfg(test)]
#[path = "php_rules_tests.rs"]
mod tests;

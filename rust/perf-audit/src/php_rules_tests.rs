//! Unit tests for `php_rules`, `php_loop_tracker` and `php_lexer`.

use super::scan_php_source;
use crate::php_lexer::{tokenize, Kind};

fn hits(rel: &str, src: &str) -> Vec<(usize, &'static str)> {
    scan_php_source(rel, src.as_bytes())
        .into_iter()
        .map(|f| (f.line, f.rule))
        .collect()
}

#[test]
fn query_cache_and_http_calls_in_a_loop() {
    let src = "<?php\nforeach ($ids as $id) {\n    User::find($id);\n    Cache::get($id);\n    Http::post($id);\n    $user->save();\n}\nUser::find(1);\n";
    assert_eq!(
        hits("app/Services/A.php", src),
        vec![
            (3, "php-query-in-loop"),
            (4, "php-cache-in-loop"),
            (5, "php-http-in-loop"),
            (6, "php-query-in-loop")
        ]
    );
}

#[test]
fn unbounded_all_and_collection_count() {
    let src = "<?php\nclass A {\n  function x() {\n    $a = Order::all();\n    $b = Order::all()->count();\n    $c = $q->get()->count();\n    $d = Arr::all([]);\n    $e = Order::all($cols);\n  }\n}\n";
    assert_eq!(
        hits("app/Http/Controllers/A.php", src),
        vec![
            (4, "php-unbounded-get"),
            (5, "php-collection-count"),
            (6, "php-collection-count")
        ]
    );
}

#[test]
fn self_all_needs_an_extends_clause() {
    let plain = "<?php\nclass Tags {\n  function x() { return self::all(); }\n}\n";
    let model = "<?php\nclass Tag extends Model {\n  function x() { return self::all(); }\n}\n";
    assert!(hits("app/Tags.php", plain).is_empty());
    assert_eq!(hits("app/Tag.php", model), vec![(3, "php-unbounded-get")]);
}

#[test]
fn env_outside_config_only() {
    let src = "<?php\n$a = env('A');\n$b = $this->env('B');\nfunction env() {}\n";
    assert_eq!(hits("app/A.php", src), vec![(2, "php-env-outside-config")]);
    assert!(hits("config/app.php", src).is_empty());
}

#[test]
fn queued_job_without_relations() {
    let src = "<?php\nclass J implements ShouldQueue {\n    use SerializesModels;\n}\n";
    assert_eq!(
        hits("app/Jobs/J.php", src),
        vec![(3, "php-job-missing-without-relations")]
    );
    let ok = "<?php\n#[WithoutRelations]\nclass J implements ShouldQueue {\n    use SerializesModels;\n}\n";
    assert!(hits("app/Jobs/J.php", ok).is_empty());
}

#[test]
fn semi_reserved_names_do_while_and_braceless_loops() {
    let src = "<?php\nclass A {\n  public function for($x) { return User::find($x); }\n  public function b() {\n    do { $i++; } while ($i < 3);\n    User::find(1);\n    $q->for(1)->first();\n    foreach ($a as $b) $b->save();\n    User::find(2);\n  }\n}\n";
    assert!(hits("app/A.php", src).is_empty());
}

#[test]
fn chunked_bulk_inserts_are_allowed() {
    let src = "<?php\nforeach (array_chunk($rows, 500) as $chunk) {\n    DB::table('t')->insert($chunk);\n    Item::insert($chunk);\n    DB::table('t')->where('a', 1)->delete();\n}\n";
    assert_eq!(hits("app/A.php", src), vec![(5, "php-query-in-loop")]);
}

#[test]
fn migrations_and_blade_files_are_skipped() {
    let src = "<?php\nforeach ($a as $b) { $b->save(); }\n";
    assert!(hits("database/migrations/2024_x.php", src).is_empty());
    assert!(hits("resources/views/a.blade.php", src).is_empty());
    assert!(hits("app/A.php", "no php tag foreach ($a as $b) { $b->save(); }").is_empty());
}

#[test]
fn interpolation_chunks_move_the_brace_depth_as_in_php() {
    // `"{$id}}"`: the chunk `}` closes the loop body early, as PhpToken does.
    let src = "<?php\nforeach ($a as $id) {\n    $s = \"{$id}}\";\n    $m->save();\n}\n";
    assert!(hits("app/A.php", src).is_empty());
    let calls = "<?php\nforeach ($a as $m) {\n    $s = \"x {$m->save()} y\";\n}\n";
    assert_eq!(hits("app/A.php", calls), vec![(3, "php-query-in-loop")]);
}

#[test]
fn lexer_heredoc_halt_compiler_and_lone_cr_lines() {
    let src = b"<?php\r$s = <<<EOT\n  a {$x} }\n  EOT;\n__halt_compiler(); for(){";
    let toks = tokenize(src);
    let kinds: Vec<(Kind, &[u8], usize)> =
        toks.iter().map(|t| (t.kind, t.text(src), t.line)).collect();
    assert!(kinds.contains(&(Kind::Variable, &b"$s"[..], 2)));
    assert!(kinds.contains(&(Kind::Chunk, &b" }\n"[..], 3)));
    assert!(kinds.contains(&(Kind::EndHeredoc, &b"  EOT"[..], 4)));
    assert_eq!(kinds.last(), Some(&(Kind::InlineHtml, &b" for(){"[..], 5)));
}

#[test]
fn lexer_names_comments_and_tags() {
    let src = b"<?php #[A] # c ?>\nx<?= \\Foo\\Bar::x() ?>";
    let kinds: Vec<Kind> = tokenize(src).iter().map(|t| t.kind).collect();
    assert_eq!(
        kinds,
        vec![
            Kind::OpenTag,
            Kind::Attribute,
            Kind::Ident,
            Kind::Punct,
            Kind::Whitespace,
            Kind::Comment,
            Kind::CloseTag,
            Kind::InlineHtml,
            Kind::OpenTag,
            Kind::Whitespace,
            Kind::Name,
            Kind::DoubleColon,
            Kind::Ident,
            Kind::Punct,
            Kind::Punct,
            Kind::Whitespace,
            Kind::CloseTag,
        ]
    );
}

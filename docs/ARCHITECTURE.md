# Architecture & Design Patterns

This document explains how `laravel-page-performance` (and its lean production runtime twin `laravel-blade-optimizer`) is structured, which classic design patterns solve concrete problems in the codebase, where code is intentionally kept plain, and how to extend or benchmark every layer.

## System Overview

```mermaid
flowchart TD
    subgraph PROD["Production Runtime Layer (shared with laravel-blade-optimizer)"]
        BC["BladeCompiler + BladeWrapper + DirectPropsCompiler"]
        BR["BladeRuntime + BladeMemoStore + BladeAttributeRenderer"]
        HTMLRT["BladeWhitespaceCompactor + SvgSpriteDeduplicator + AddPerformanceHints"]
        BRIDGE["ExternalBladeBridge (Adapter)"]
    end

    subgraph PROF["Page & Request Profiling Layer"]
        PM["PageMeasurer + RequestSandbox"]
        QD["QueryDigest + QueryBottleneckAnalyzer"]
        FC["FindingCollector (Composite)"]
        FE["FindingExtractor Strategies (6)"]
        PR["PageReport"]
    end

    subgraph AUDIT["Static & Runtime Auditing Layer"]
        HA["HtmlAuditor (Facade)"]
        HAC["HtmlAuditContext (Flyweight)"]
        HC["HtmlCheck Strategies (3+)"]
        CA["CodeAuditor + RustAuditorBridge"]
    end

    subgraph TRACE["Local Debug Tracer"]
        TM["TraceMiddleware -> TraceRecorder -> TraceStore"]
        UI["TraceShowCommand + ProfilerHtmlRenderer"]
    end

    subgraph BENCH["Repeatable Benchmark Architecture"]
        REG["BenchmarkRegistry (Factory/Registry)"]
        RUN["BenchmarkRunner (Facade)"]
        CASE["AbstractBenchmarkCase (Template Method) / BenchmarkCase (Strategy)"]
        MEM["BenchmarkBaseline (Memento)"]
        REP["BenchmarkReporter Strategies (Table / JSON / Markdown)"]
    end

    PM --> QD --> FC
    FE --> FC --> PR
    PM --> HA
    HA --> HAC --> HC
    TM --> UI
    REG --> RUN --> CASE --> MEM --> REP
    BC --> BR
    BRIDGE -. delegates when blade-optimizer installed .-> BC
```

## Design Patterns Applied (and Why)

Each pattern below was introduced only where a concrete maintenance or extensibility bottleneck existed on disk:

| Subsystem | Pattern | Concrete Problem Removed | Key Files |
|---|---|---|---|
| **Benchmark Engine** | **Template Method** | Ad-hoc scripts duplicated warmup, `getrusage()` CPU timing, `hrtime()` wall timing, GC settling, median/spread math, and SHA-256 parity checks | `src/Benchmark/AbstractBenchmarkCase.php` |
| **Benchmark Engine** | **Strategy** | Adding a new benchmark scenario or a new output format (table, JSON, Markdown) should be a pure addition with zero edits to the runner or command | `src/Benchmark/BenchmarkCase.php`, `src/Benchmark/Reporters/BenchmarkReporter.php` |
| **Benchmark Engine** | **Factory Method / Registry** | Centralizes the 15 built-in benchmarks across 5 suites (`blade`, `html`, `query`, `report`, `audit`) and merges custom host classes from `config('page-performance.benchmarks')` | `src/Benchmark/BenchmarkRegistry.php` |
| **Benchmark Engine** | **Memento** | Captures an immutable run snapshot (`--save=`) with environment metadata + per-case CPU/wall/memory/output-hash stats and diffs future runs (`--compare=`) without exposing internals | `src/Benchmark/BenchmarkBaseline.php` |
| **Benchmark Engine** | **Facade** | Provides one entry point (`BenchmarkRunner::run()` / `php artisan perf:benchmark` / `bin/benchmark`) over registry, execution, and environment metadata | `src/Benchmark/BenchmarkRunner.php`, `src/Console/RunBenchmarks.php` |
| **Page Diagnostics** | **Strategy + Composite** | `PageReport.php` had grown to 578 lines with a 143-line procedural `findingsFor()` cascade and repeated `O(P^2 log P)` sort/diagnosis work across table methods. Extracting 6 focused `FindingExtractor` strategies behind `FindingCollector` plus single-pass Schwartzian sorting cut `PageReport.php` to 371 lines and sped up 30-page report generation by **9.8x–12.1x** with identical JSON output | `src/PageReport.php`, `src/Report/FindingCollector.php`, `src/Report/FindingExtractor.php`, `src/Report/Extractors/*` |
| **HTML SEO/CWV Audit** | **Facade + Strategy + Flyweight** | `HtmlAuditor.php` reached 397 lines with 16 inline checks inside one monolithic `audit()` method. Extracting `HtmlAuditContext` (parses `<head>`, DOM node count, and Alpine `x-data` once) and 3 stateless `HtmlCheck` strategies shrank `HtmlAuditor.php` to 75 lines while preserving exact order and speed | `src/Audit/HtmlAuditor.php`, `src/Audit/Html/*` |
| **Package Split** | **Adapter** | Bridges `laravel-page-performance` transparently onto `olgunozoktas/laravel-blade-optimizer` when both are installed, forwarding config and span hooks without coupling | `src/Blade/ExternalBladeBridge.php` |

## Where Code Is Intentionally Kept Plain

A design pattern adds indirection; when a component is small, fixed, or on an inner hot loop, plain PHP is faster and clearer:

- **`BladeCompiler::compileTag()`** (`src/Blade/BladeCompiler.php`): three fixed compilation tiers (`fold` → `memo` → `compiled`) in ~40 lines. Keeping them inline avoids extra classes across both repositories.
- **`CodeAuditor::scanSource()`** (`src/Audit/CodeAuditor.php`): single-pass line loop with file-level token pre-guards to maintain speed and line-for-line parity with `rust/perf-audit/`.
- **`QueryBottleneckAnalyzer::sqlFlags()`** (`src/QueryBottleneckAnalyzer.php`): five compact static regex guards (`SELECT *`, `LEADING-%`, `FUNC-IN-WHERE`, `OFFSET`, `ORDER-RAND`) with zero object allocations.
- **`QuietMachineWait`** (`src/Benchmark/QuietMachineWait.php`): one loop that reads the load, sleeps and stops at a limit or a timeout. No pattern: the load reader, the sleep and the clock are plain closures in the constructor, so a test drives a falling load without a real wait.
- **`laravel-blade-optimizer`**: intentionally excludes profiling, auditing, and benchmark subsystems from its production `src/` tree to keep production `vendor/` lean.

## Benchmarking Workflow (Run After Every Optimization)

Inside this repository (with OPcache enabled for steady-state numbers):

```bash
# 1. Capture a baseline snapshot BEFORE your optimization
php -d opcache.enable_cli=1 bin/benchmark --runs=7 --save=/tmp/before.json

# 2. Implement your optimization

# 3. Compare against the baseline, fail on >15% regression or any parity diff, and print a Markdown table
php -d opcache.enable_cli=1 bin/benchmark --runs=7 --compare=/tmp/before.json --fail-on-regression=15 --format=markdown
```

On a busy machine, add `--wait-quiet` to both runs: before each case it waits (at most `--wait-timeout`, default 120 s) until the 1-minute load is at most the core count (or `--quiet-load`). Each result records `load_at_start`, so a comparison can show which cases ran on a busy machine.

Inside any host Laravel application:

```bash
php -d opcache.enable_cli=1 artisan perf:benchmark --list
php -d opcache.enable_cli=1 artisan perf:benchmark --suite=blade,query --runs=9 --save=storage/bench-before.json
php -d opcache.enable_cli=1 artisan perf:benchmark --suite=blade,query --runs=9 --compare=storage/bench-before.json
```

### Adding a New Benchmark Case

Extend `AbstractBenchmarkCase` and register your class in `config/page-performance.php` under `'benchmarks'` (or in `BenchmarkRegistry::builtInCases()` for package-level cases):

```php
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;

final class CheckoutPricingCase extends AbstractBenchmarkCase
{
    public function id(): string { return 'app.checkout-pricing'; }
    public function suite(): string { return 'app'; }
    public function label(): string { return 'Checkout pricing calculation'; }
    public function defaultIterations(): int { return 1_000; }

    public function runOnce(int $iterations): string
    {
        // Execute $iterations ops and return a deterministic summary/output string
        return 'ok';
    }
}
```

### Extending Diagnostics & HTML Checks

- **Custom HTML check:** implement `Olgun\PagePerformance\Audit\Html\HtmlCheck` and pass `[...HtmlAuditor::defaultChecks(), new MyCustomHtmlCheck]` to `HtmlAuditor::audit()`.
- **Custom page finding extractor:** implement `Olgun\PagePerformance\Report\FindingExtractor` and inject `new FindingCollector([...])` into `PageReport`.

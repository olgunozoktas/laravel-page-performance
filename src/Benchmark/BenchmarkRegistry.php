<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark;

use InvalidArgumentException;
use Olgun\PagePerformance\Benchmark\Cases\BladeAttributeBagCase;
use Olgun\PagePerformance\Benchmark\Cases\BladeCompilationCase;
use Olgun\PagePerformance\Benchmark\Cases\CodeAuditorCase;
use Olgun\PagePerformance\Benchmark\Cases\EloquentCacheExplainCase;
use Olgun\PagePerformance\Benchmark\Cases\FragmentCacheCase;
use Olgun\PagePerformance\Benchmark\Cases\HtmlAuditorCase;
use Olgun\PagePerformance\Benchmark\Cases\HtmlWhitespaceCompactorCase;
use Olgun\PagePerformance\Benchmark\Cases\LcpClsBundleEtagCase;
use Olgun\PagePerformance\Benchmark\Cases\PageReportCase;
use Olgun\PagePerformance\Benchmark\Cases\ParentBladeEchoCase;
use Olgun\PagePerformance\Benchmark\Cases\PhpCodeRulesCase;
use Olgun\PagePerformance\Benchmark\Cases\QueryBottleneckCase;
use Olgun\PagePerformance\Benchmark\Cases\SvgSpriteDeduplicatorCase;
use Olgun\PagePerformance\Benchmark\Cases\TraceRecorderCase;

/**
 * Factory & registry that builds the default benchmark catalog and merges any
 * custom host {@see BenchmarkCase} implementations from `page-performance.benchmarks`.
 *
 * Pattern: **Factory Method / Registry** — adding a new benchmark scenario is a
 * single entry here (or in `config/page-performance.php`), never an edit to the
 * runner or CLI command.
 */
final class BenchmarkRegistry
{
    /** @var list<BenchmarkCase> */
    private array $cases = [];

    /**
     * @param  list<BenchmarkCase>  $cases
     */
    public function __construct(array $cases = [])
    {
        foreach ($cases as $case) {
            $this->register($case);
        }
    }

    public static function defaults(): self
    {
        $registry = new self(self::builtInCases());

        if (function_exists('app') && app()->bound('config')) {
            /** @var array<array-key, mixed> $custom */
            $custom = config('page-performance.benchmarks', []);

            foreach ($custom as $entry) {
                $registry->register($registry->resolveCustom($entry));
            }
        }

        return $registry;
    }

    public function register(BenchmarkCase $case): self
    {
        $this->cases[] = $case;

        return $this;
    }

    /**
     * @return list<BenchmarkCase>
     */
    public function all(): array
    {
        return $this->cases;
    }

    /**
     * Filter registered cases by comma-separated suite names (`all` for every suite)
     * and optional substring match on case ID or label.
     *
     * @return list<BenchmarkCase>
     */
    public function filter(string $suite = 'all', string $only = ''): array
    {
        $suites = $suite === '' || strtolower($suite) === 'all'
            ? []
            : array_values(array_filter(array_map(static fn (string $s): string => strtolower(trim($s)), explode(',', $suite))));

        $needle = strtolower(trim($only));

        return array_values(array_filter($this->cases, static function (BenchmarkCase $case) use ($suites, $needle): bool {
            if ($suites !== [] && ! in_array(strtolower($case->suite()), $suites, true)) {
                return false;
            }

            if ($needle !== '' && ! str_contains(strtolower($case->id()), $needle) && ! str_contains(strtolower($case->label()), $needle)) {
                return false;
            }

            return true;
        }));
    }

    /**
     * @return list<string>
     */
    public function suites(): array
    {
        $unique = [];

        foreach ($this->cases as $case) {
            $unique[$case->suite()] = true;
        }

        return array_keys($unique);
    }

    /**
     * @return list<BenchmarkCase>
     */
    private static function builtInCases(): array
    {
        return [
            new BladeCompilationCase(
                caseId: 'blade.leaf-static-slot',
                caseLabel: 'Paired leaf @props + static slot',
                components: [
                    'leaf' => "@props(['tone' => 'info'])\n<span class=\"badge badge-{{ \$tone }}\">{{ \$slot }}</span>",
                ],
                template: '@for($i = 0; $i < $count; $i++)<x-{{NS}}::leaf tone="ok">Active</x-{{NS}}::leaf>@endfor',
            ),
            new BladeCompilationCase(
                caseId: 'blade.self-closing-leaf',
                caseLabel: 'Self-closing leaf @props',
                components: [
                    'tag' => "@props(['label' => 'Default', 'tone' => 'info'])\n<span class=\"tag tag-{{ \$tone }}\">{{ \$label }}</span>",
                ],
                template: '@for($i = 0; $i < $count; $i++)<x-{{NS}}::tag :label="$keys[$i % 10]" tone="brand" />@endfor',
            ),
            new BladeCompilationCase(
                caseId: 'blade.card-class-merge',
                caseLabel: 'Paired card @props + single-key class merge + dynamic slot',
                components: [
                    'card' => "@props(['title' => 'Card'])\n<section {{ \$attributes->merge(['class' => 'card p-4']) }}><h3>{{ \$title }}</h3><div>{{ \$slot }}</div></section>",
                ],
                template: '@for($i = 0; $i < $count; $i++)<x-{{NS}}::card class="shadow" :title="$keys[$i % 10]">Row {{ $i }}</x-{{NS}}::card>@endfor',
            ),
            new BladeCompilationCase(
                caseId: 'blade.button-multikey-merge',
                caseLabel: 'Paired button @props + multi-key merge(4 keys) + dynamic slot',
                components: [
                    'btn' => "@props(['tone' => 'primary'])\n<button {{ \$attributes->merge(['type' => 'button', 'class' => 'btn btn-primary', 'data-role' => 'cta', 'disabled' => false]) }}>{{ \$slot }}</button>",
                ],
                template: '@for($i = 0; $i < $count; $i++)<x-{{NS}}::btn class="w-full" data-idx="{{ $i }}">Save {{ $i }}</x-{{NS}}::btn>@endfor',
            ),
            new BladeCompilationCase(
                caseId: 'blade.memo-static',
                caseLabel: 'Memoized component with static inputs',
                components: [
                    'chip' => "@props(['label' => 'Tag'])\n<span class=\"chip\">{{ \$label }}</span>",
                ],
                template: '@for($i = 0; $i < $count; $i++)<x-{{NS}}::chip label="Verified" />@endfor',
                memo: true,
            ),
            new BladeCompilationCase(
                caseId: 'blade.memo-dynamic-scalar',
                caseLabel: 'Memoized 1-prop dynamic scalar (10 keys)',
                components: [
                    'pill' => "@props(['label' => 'Tag'])\n<span class=\"pill\">{{ \$label }}</span>",
                ],
                template: '@for($i = 0; $i < $count; $i++)<x-{{NS}}::pill :label="$keys[$i % 10]" />@endfor',
                memo: true,
            ),
            new BladeCompilationCase(
                caseId: 'blade.fold-dynamic-passthrough',
                caseLabel: 'Dynamic pass-through autoSafeFold card',
                components: [
                    'fcard' => "@props(['title' => 'Card'])\n<div class=\"fcard\"><h4>{{ \$title }}</h4><p>{{ \$slot }}</p></div>",
                ],
                template: '@for($i = 0; $i < $count; $i++)<x-{{NS}}::fcard :title="$keys[$i % 10]">Item {{ $i }}</x-{{NS}}::fcard>@endfor',
                fold: true,
                autoSafeFold: true,
            ),
            new BladeCompilationCase(
                caseId: 'blade.bound-attrs-leaf',
                caseLabel: 'Self-closing leaf + 2 bound props + 2 bound non-prop attributes (call-site sanitization)',
                components: [
                    'badge' => "@props(['label' => '', 'tone' => 'gray'])\n<span {{ \$attributes->merge(['class' => 'badge badge-'.\$tone]) }}>{{ \$label }}</span>",
                ],
                template: '@for($i = 0; $i < $count; $i++)<x-{{NS}}::badge :label="$keys[$i % 10]" :tone="$keys[$i % 5]" :title="$keys[$i % 10]" :data-idx="$i" />@endfor',
            ),
            new BladeAttributeBagCase,
            new ParentBladeEchoCase,
            new FragmentCacheCase,
            new HtmlWhitespaceCompactorCase,
            new SvgSpriteDeduplicatorCase,
            new HtmlAuditorCase,
            new LcpClsBundleEtagCase,
            new QueryBottleneckCase,
            new EloquentCacheExplainCase,
            new TraceRecorderCase,
            new PageReportCase,
            new CodeAuditorCase,
            new PhpCodeRulesCase,
        ];
    }

    private function resolveCustom(mixed $entry): BenchmarkCase
    {
        if ($entry instanceof BenchmarkCase) {
            return $entry;
        }

        if (is_string($entry) && class_exists($entry)) {
            $instance = app()->make($entry);

            if ($instance instanceof BenchmarkCase) {
                return $instance;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Configured benchmark entry must implement %s.',
            BenchmarkCase::class,
        ));
    }
}

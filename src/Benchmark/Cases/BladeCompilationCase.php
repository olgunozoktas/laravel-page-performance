<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\Factory as ViewFactory;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Blade\BladeCompiler;
use Olgun\PagePerformance\Blade\BladeConfig;
use Olgun\PagePerformance\Blade\BladeRuntime;
use Olgun\PagePerformance\Blade\ExternalBladeBridge;
use Olgun\PagePerformance\PagePerformance;

/**
 * Parameterized Blade component rendering benchmark that measures steady-state
 * compiled PHP view execution AND verifies 100% byte-for-byte SHA-256 parity
 * against stock Laravel Blade.
 */
final class BladeCompilationCase extends AbstractBenchmarkCase
{
    private string $tempDir = '';

    private string $optimizedViewFile = '';

    private string $stockHtml = '';

    private bool $prevEnabled = true;

    private bool $prevAutoSafeFold = false;

    private bool $prevPromoteStaticMemo = false;

    private ?ViewFactory $viewFactory = null;

    /**
     * @param  array<string, string>  $components  component basename (without `.blade.php`) => Blade template source
     */
    public function __construct(
        private readonly string $caseId,
        private readonly string $caseLabel,
        private readonly array $components,
        private readonly string $template,
        private readonly int $iterations = 5_000,
        private readonly bool $memo = false,
        private readonly bool $fold = false,
        private readonly bool $autoSafeFold = false,
        private readonly bool $promoteStaticMemo = false,
    ) {}

    public function id(): string
    {
        return $this->caseId;
    }

    public function suite(): string
    {
        return 'blade';
    }

    public function label(): string
    {
        return $this->caseLabel;
    }

    public function defaultIterations(): int
    {
        return $this->iterations;
    }

    public function prepare(int $iterations): void
    {
        /** @var BladeConfig $config */
        $config = app(BladeConfig::class);
        /** @var LaravelBladeCompiler $laravelBlade */
        $laravelBlade = app('blade.compiler');
        /** @var ViewFactory $viewFactory */
        $viewFactory = app('view');
        $this->viewFactory = $viewFactory;

        $this->prevEnabled = PagePerformance::isEnabled();
        $this->prevAutoSafeFold = $config->shouldAutoSafeFold();
        $this->prevPromoteStaticMemo = $config->shouldPromoteStaticMemoToFold();

        $token = bin2hex(random_bytes(5));
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'perf-bench-'.$token;
        $compDir = $this->tempDir.DIRECTORY_SEPARATOR.'components';
        $viewsDir = $this->tempDir.DIRECTORY_SEPARATOR.'views';
        File::ensureDirectoryExists($compDir);
        File::ensureDirectoryExists($viewsDir);

        foreach ($this->components as $name => $source) {
            File::put($compDir.DIRECTORY_SEPARATOR.$name.'.blade.php', $source);
        }

        $namespace = 'pbench'.$token;
        Blade::anonymousComponentPath($compDir, $namespace);
        $resolvedTemplate = str_replace('{{NS}}', $namespace, $this->template);

        // 1. Compile and capture stock Laravel Blade output as exact parity reference.
        PagePerformance::disable();
        $stockFile = $viewsDir.DIRECTORY_SEPARATOR.'stock.php';
        File::put($stockFile, $laravelBlade->compileString($resolvedTemplate));
        $this->stockHtml = self::evaluateCompiledView($stockFile, $viewFactory, $iterations);

        // 2. Compile optimized view using isolated component directory rules.
        PagePerformance::enable();
        PagePerformance::autoSafeFold($this->autoSafeFold);
        PagePerformance::promoteStaticMemoToFold($this->promoteStaticMemo);
        $config->in($compDir, compile: true, memo: $this->memo, fold: $this->fold);

        if (ExternalBladeBridge::isInstalled()) {
            ExternalBladeBridge::syncFromConfig($config);
        }

        /** @var BladeCompiler $compiler */
        $compiler = app(BladeCompiler::class);
        $compiler->resetCaches();

        $this->optimizedViewFile = $viewsDir.DIRECTORY_SEPARATOR.'optimized.php';
        File::put($this->optimizedViewFile, $laravelBlade->compileString($resolvedTemplate));
    }

    public function referenceOutput(int $iterations): string
    {
        return $this->stockHtml;
    }

    public function runOnce(int $iterations): string
    {
        if ($this->memo) {
            PagePerformance::flushState();
        }

        /** @var ViewFactory $viewFactory */
        $viewFactory = $this->viewFactory ?? app('view');

        return self::evaluateCompiledView($this->optimizedViewFile, $viewFactory, $iterations);
    }

    public function cleanup(): void
    {
        PagePerformance::autoSafeFold($this->prevAutoSafeFold);
        PagePerformance::promoteStaticMemoToFold($this->prevPromoteStaticMemo);

        if ($this->prevEnabled) {
            PagePerformance::enable();
        } else {
            PagePerformance::disable();
        }

        PagePerformance::flushState();

        if (app()->resolved(BladeRuntime::class)) {
            /** @var BladeRuntime $runtime */
            $runtime = app(BladeRuntime::class);
            $runtime->flushState();
        }

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            File::deleteDirectory($this->tempDir);
        }

        $this->tempDir = '';
        $this->optimizedViewFile = '';
        $this->stockHtml = '';
    }

    private static function evaluateCompiledView(string $__perfBenchPath, ViewFactory $__env, int $count): string
    {
        $__data = [
            '__env' => $__env,
            'app' => app(),
            'count' => $count,
            'keys' => ['alpha', 'beta', 'gamma', 'delta', 'epsilon', 'zeta', 'eta', 'theta', 'iota', 'kappa'],
        ];

        ob_start();

        (static function (string $__path, array $__vars): void {
            extract($__vars, EXTR_SKIP);
            include $__path;
        })($__perfBenchPath, $__data);

        return (string) ob_get_clean();
    }
}

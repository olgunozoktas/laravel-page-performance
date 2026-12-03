<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Illuminate\Support\Facades\File;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\Factory as ViewFactory;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Blade\BladeConfig;
use Olgun\PagePerformance\PagePerformance;

/**
 * Benchmarks flat parent `.blade.php` templates with zero `<x-...>` components
 * (4 `{{ ... }}` echoes per row), verifying 100% SHA-256 parity against stock
 * Laravel `e()`.
 */
final class ParentBladeEchoCase extends AbstractBenchmarkCase
{
    private string $tempDir = '';

    private string $optimizedViewFile = '';

    private string $stockHtml = '';

    private bool $prevEnabled = true;

    private bool $prevOptimizeEchoes = true;

    private ?ViewFactory $viewFactory = null;

    public function id(): string
    {
        return 'blade.parent-flat-echoes';
    }

    public function suite(): string
    {
        return 'blade';
    }

    public function label(): string
    {
        return 'Flat parent .blade.php echoes (zero components, 4 echoes/row)';
    }

    public function defaultIterations(): int
    {
        return 2_000;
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
        $this->prevOptimizeEchoes = $config->shouldOptimizeEchoes();

        $token = bin2hex(random_bytes(5));
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'perf-bench-echo-'.$token;
        File::ensureDirectoryExists($this->tempDir);

        $template = '<table><tbody>@for($i = 0; $i < $count; $i++)<tr><td>{{ $i }}</td><td>{{ $names[$i % 10] }}</td><td>{{ $emails[$i % 10] }}</td><td>{{ $statuses[$i % 5] }}</td></tr>@endfor</tbody></table>';

        PagePerformance::disable();
        $stockFile = $this->tempDir.DIRECTORY_SEPARATOR.'stock.php';
        File::put($stockFile, $laravelBlade->compileString($template));
        $this->stockHtml = self::evaluate($stockFile, $viewFactory, $iterations);

        PagePerformance::enable();
        PagePerformance::optimizeEchoes(true);
        $this->optimizedViewFile = $this->tempDir.DIRECTORY_SEPARATOR.'optimized.php';
        File::put($this->optimizedViewFile, $laravelBlade->compileString($template));
    }

    public function referenceOutput(int $iterations): string
    {
        return $this->stockHtml;
    }

    public function runOnce(int $iterations): string
    {
        /** @var ViewFactory $viewFactory */
        $viewFactory = $this->viewFactory ?? app('view');

        return self::evaluate($this->optimizedViewFile, $viewFactory, $iterations);
    }

    public function cleanup(): void
    {
        PagePerformance::optimizeEchoes($this->prevOptimizeEchoes);

        if ($this->prevEnabled) {
            PagePerformance::enable();
        } else {
            PagePerformance::disable();
        }

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            File::deleteDirectory($this->tempDir);
        }

        $this->tempDir = '';
        $this->optimizedViewFile = '';
        $this->stockHtml = '';
    }

    private static function evaluate(string $__path, ViewFactory $__env, int $count): string
    {
        $__data = [
            '__env' => $__env,
            'app' => app(),
            'count' => $count,
            'names' => ['Ada Lovelace', 'Grace Hopper', 'Alan Turing', 'Linus & Co', 'Ken <Thompson>', 'Barbara Liskov', 'Donald Knuth', 'Margaret Hamilton', 'Tim Berners-Lee', 'Dennis Ritchie'],
            'emails' => ['ada@example.test', 'grace@example.test', 'alan@example.test', 'linus@example.test', 'ken@example.test', 'barbara@example.test', 'don@example.test', 'margaret@example.test', 'tim@example.test', 'dennis@example.test'],
            'statuses' => ['Active', 'Trial', 'Paused', 'Enterprise', 'Archived'],
        ];

        ob_start();

        (static function (string $file, array $vars): void {
            extract($vars, EXTR_SKIP);
            include $file;
        })($__path, $__data);

        return (string) ob_get_clean();
    }
}

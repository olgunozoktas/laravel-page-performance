<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Illuminate\Support\Facades\File;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\Factory as ViewFactory;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;
use Olgun\PagePerformance\Blade\FragmentCacheStore;

/**
 * Benchmarks `@perfCache` L1 fragment cache hit throughput and verifies exact
 * SHA-256 HTML parity against an uncached render.
 */
final class FragmentCacheCase extends AbstractBenchmarkCase
{
    private string $tempDir = '';

    private string $compiledViewFile = '';

    private string $referenceHtml = '';

    private string $cacheKey = '';

    private bool $prevEnabled = true;

    private ?ViewFactory $viewFactory = null;

    public function id(): string
    {
        return 'blade.fragment-cache-hit';
    }

    public function suite(): string
    {
        return 'blade';
    }

    public function label(): string
    {
        return '@perfCache safe fragment cache L1 hit';
    }

    public function defaultIterations(): int
    {
        return 2_000;
    }

    public function prepare(int $iterations): void
    {
        /** @var LaravelBladeCompiler $laravelBlade */
        $laravelBlade = app('blade.compiler');
        /** @var ViewFactory $viewFactory */
        $viewFactory = app('view');
        $this->viewFactory = $viewFactory;

        $this->prevEnabled = FragmentCacheStore::isEnabled();
        $token = bin2hex(random_bytes(5));
        $this->cacheKey = 'bench-frag-'.$token;
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'perf-bench-frag-'.$token;
        File::ensureDirectoryExists($this->tempDir);

        $template = "@for(\$i = 0; \$i < \$count; \$i++)\n@perfCache('{$this->cacheKey}', 300)<section class=\"pricing\">@for(\$r = 0; \$r < 10; \$r++)<div class=\"tier\"><h3>Tier {{ \$r }}</h3><p>Plan details for item {{ \$r }}</p></div>@endfor</section>@endPerfCache\n@endfor";

        $this->compiledViewFile = $this->tempDir.DIRECTORY_SEPARATOR.'frag.php';
        File::put($this->compiledViewFile, $laravelBlade->compileString($template));

        FragmentCacheStore::disable();
        $this->referenceHtml = self::evaluate($this->compiledViewFile, $viewFactory, $iterations);

        FragmentCacheStore::enable();
        FragmentCacheStore::flushState();
        // Warm L1 + Laravel Cache store once.
        self::evaluate($this->compiledViewFile, $viewFactory, 1);
    }

    public function referenceOutput(int $iterations): string
    {
        return $this->referenceHtml;
    }

    public function runOnce(int $iterations): string
    {
        /** @var ViewFactory $viewFactory */
        $viewFactory = $this->viewFactory ?? app('view');

        return self::evaluate($this->compiledViewFile, $viewFactory, $iterations);
    }

    public function cleanup(): void
    {
        if ($this->cacheKey !== '') {
            FragmentCacheStore::forget($this->cacheKey);
        }

        FragmentCacheStore::flushState();

        if ($this->prevEnabled) {
            FragmentCacheStore::enable();
        } else {
            FragmentCacheStore::disable();
        }

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            File::deleteDirectory($this->tempDir);
        }

        $this->tempDir = '';
        $this->compiledViewFile = '';
        $this->referenceHtml = '';
        $this->cacheKey = '';
    }

    private static function evaluate(string $__path, ViewFactory $__env, int $count): string
    {
        $__data = ['__env' => $__env, 'app' => app(), 'count' => $count];

        ob_start();

        (static function (string $file, array $vars): void {
            extract($vars, EXTR_SKIP);
            include $file;
        })($__path, $__data);

        return (string) ob_get_clean();
    }
}

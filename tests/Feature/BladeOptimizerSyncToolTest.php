<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->twin = storage_path('framework/testing-sync-twin-'.uniqid());
    File::ensureDirectoryExists($this->twin.'/src/Blade');
    File::ensureDirectoryExists($this->twin.'/src/Console');
});

afterEach(function (): void {
    File::deleteDirectory($this->twin);
});

/** @return array{exit: int, out: string} */
function runSync(string ...$args): array
{
    $command = array_merge([PHP_BINARY, dirname(__DIR__, 2).'/bin/blade-optimizer-sync/sync.php'], $args);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exit' => proc_close($process), 'out' => (string) $out];
}

function mappedSource(string $relative): string
{
    return str_replace(
        ['Olgun\\PagePerformance', 'Olgun\\\\PagePerformance', "'page-performance."],
        ['Olgun\\BladeOptimizer', 'Olgun\\\\BladeOptimizer', "'blade-optimizer."],
        (string) file_get_contents(dirname(__DIR__, 2).'/src/'.$relative),
    );
}

it('passes --check when each shared twin file equals the mapped source', function (): void {
    File::put($this->twin.'/src/Blade/BladeEscaper.php', mappedSource('Blade/BladeEscaper.php'));

    $result = runSync('--check', '--target='.$this->twin);

    expect($result['exit'])->toBe(0)
        ->and($result['out'])->toContain('same      Blade/BladeEscaper.php')
        ->and($result['out'])->toContain('0 drifted');
});

it('fails --check on drift, and --apply writes the mapped namespace and config prefix', function (): void {
    $relative = 'Http/Middleware/AddPerformanceHints.php';
    $path = $this->twin.'/src/'.$relative;
    File::ensureDirectoryExists(dirname($path));
    File::put($path, mappedSource($relative)."\n// hand edit\n");

    $check = runSync('--check', '--target='.$this->twin);

    expect($check['exit'])->toBe(1)
        ->and($check['out'])->toContain('drift     '.$relative);

    $apply = runSync('--apply', '--target='.$this->twin);
    $written = (string) file_get_contents($path);

    expect($apply['exit'])->toBe(0)
        ->and($written)->toBe(mappedSource($relative))
        ->and($written)->toContain('namespace Olgun\\BladeOptimizer\\Http\\Middleware;')
        ->and($written)->toContain("'blade-optimizer.auto_early_hints'")
        ->and($written)->not->toContain('PagePerformance')
        ->and($written)->not->toContain("'page-performance.")
        ->and(runSync('--check', '--target='.$this->twin)['exit'])->toBe(0);
});

it('never compares or writes an adapter file', function (): void {
    $path = $this->twin.'/src/Console/WarmBladeCache.php';
    File::put($path, "<?php // the twin's own command\n");

    $result = runSync('--apply', '--target='.$this->twin);

    expect($result['exit'])->toBe(0)
        ->and($result['out'])->toContain('adapter   Console/WarmBladeCache.php')
        ->and((string) file_get_contents($path))->toBe("<?php // the twin's own command\n");
});

it('reports a file named by --add as missing until --apply writes it', function (): void {
    $check = runSync('--check', '--target='.$this->twin, '--add=Blade/BladeSlot.php');

    expect($check['exit'])->toBe(1)
        ->and($check['out'])->toContain('missing   Blade/BladeSlot.php');

    runSync('--apply', '--target='.$this->twin, '--add=Blade/BladeSlot.php');

    expect((string) file_get_contents($this->twin.'/src/Blade/BladeSlot.php'))->toBe(mappedSource('Blade/BladeSlot.php'));
});

it('exits 2 with a reason when the twin folder is absent or the modes conflict', function (): void {
    $absent = runSync('--target='.$this->twin.'/nowhere');
    $conflict = runSync('--check', '--apply', '--target='.$this->twin);

    expect($absent['exit'])->toBe(2)
        ->and($absent['out'])->toContain('absent: no src/ folder')
        ->and($conflict['exit'])->toBe(2)
        ->and($conflict['out'])->toContain('--check and --apply cannot run together');
});

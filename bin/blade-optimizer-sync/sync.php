<?php

declare(strict_types=1);

/*
 * Keeps the shared Blade runtime of olgunozoktas/laravel-blade-optimizer in step with this repository.
 *
 * This repository is the source. Each file under the lean twin's `src/` that also exists here is a shared file,
 * except the adapters below. The tool maps the namespace and the config prefix, then compares or writes.
 *
 *   bin/sync-blade-optimizer                    plan: list each shared file and its state (read-only, exit 0)
 *   bin/sync-blade-optimizer --check            exit 1 when a shared file drifts or is missing in the twin
 *   bin/sync-blade-optimizer --apply            write each drifted shared file into the twin
 *   bin/sync-blade-optimizer --add=Blade/X.php  also share a new file that the twin does not have yet
 *   --target=DIR                                the twin's checkout (default: ../laravel-blade-optimizer)
 *
 * Exit: 0 in step (or plan / apply done) · 1 drift found by --check · 2 usage or a missing folder.
 */

const ADAPTERS = [
    'Blade/BladeRuntime.php' => 'uses the BladeTracer contract in place of TraceRecorder',
    'Blade/FragmentCacheStore.php' => 'adds the @bladeCache / @endBladeCache aliases',
    'Blade/BladeBundleCompiler.php' => 'writes blade-optimizer-bundle.php',
    'Console/WarmBladeCache.php' => 'names the command blade:warm and reads blade-optimizer.bundle_path',
];

const MAP = [
    'Olgun\\PagePerformance' => 'Olgun\\BladeOptimizer',
    'Olgun\\\\PagePerformance' => 'Olgun\\\\BladeOptimizer',
    "'page-performance." => "'blade-optimizer.",
];

function usage(string $message): never
{
    fwrite(STDERR, "sync-blade-optimizer: {$message}\n");
    exit(2);
}

/** @return list<string> paths relative to $root, sorted */
function phpFiles(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    sort($files);

    return $files;
}

$options = getopt('', ['check', 'apply', 'target:', 'add:', 'help']);

if ($options === false || isset($options['help'])) {
    usage('usage: bin/sync-blade-optimizer [--check | --apply] [--target=DIR] [--add=REL_PATH]...');
}

if (isset($options['check'], $options['apply'])) {
    usage('--check and --apply cannot run together');
}

$repo = dirname(__DIR__, 2);
$source = $repo.'/src';
$targetRepo = is_string($options['target'] ?? null) ? $options['target'] : dirname($repo).'/laravel-blade-optimizer';
$target = rtrim($targetRepo, '/').'/src';

if (! is_dir($target)) {
    usage("absent: no src/ folder at {$targetRepo} (pass --target=DIR)");
}

$added = array_values(array_filter((array) ($options['add'] ?? []), 'is_string'));
$shared = array_values(array_unique([...array_intersect(phpFiles($target), phpFiles($source)), ...$added]));
sort($shared);

$drift = 0;
$written = 0;

foreach ($shared as $relative) {
    if (isset(ADAPTERS[$relative])) {
        printf("adapter   %s (%s)\n", $relative, ADAPTERS[$relative]);

        continue;
    }

    $from = (string) @file_get_contents($source.'/'.$relative);

    if ($from === '') {
        usage("absent: src/{$relative} in this repository");
    }

    $expected = strtr($from, MAP);
    $path = $target.'/'.$relative;
    $actual = is_file($path) ? (string) file_get_contents($path) : null;

    if ($actual === $expected) {
        printf("same      %s\n", $relative);

        continue;
    }

    $drift++;
    printf("%s %s\n", $actual === null ? 'missing  ' : 'drift    ', $relative);

    if (isset($options['apply'])) {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $expected);
        $written++;
    }
}

printf(
    "\n%d shared files, %d adapters, %d drifted%s (source: %s, target: %s)\n",
    count($shared),
    count(array_intersect_key(ADAPTERS, array_flip($shared))),
    $drift,
    isset($options['apply']) ? ", {$written} written" : '',
    $source,
    $target,
);

exit(isset($options['check']) && $drift > 0 ? 1 : 0);

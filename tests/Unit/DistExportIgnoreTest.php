<?php

declare(strict_types=1);

it('keeps repository-only docs, images and agent files out of the Composer dist, but ships the agent skill', function (): void {
    $root = dirname(__DIR__, 2);

    $paths = ['docs', 'assets', '.github', 'AGENTS.md', 'CLAUDE.md', 'tests', 'rust', 'bin', '.claude', 'src', 'config', 'README.md'];
    $args = implode(' ', array_map('escapeshellarg', $paths));
    exec(sprintf('git -C %s check-attr export-ignore -- %s 2>&1', escapeshellarg($root), $args), $lines, $code);

    expect($code)->toBe(0);

    $ignored = [];

    foreach ($lines as $line) {
        [$path, , $value] = array_map('trim', explode(':', $line, 3));
        $ignored[$path] = $value === 'set';
    }

    expect($ignored)->toBe([
        'docs' => true,
        'assets' => true,
        '.github' => true,
        'AGENTS.md' => true,
        'CLAUDE.md' => true,
        'tests' => true,
        'rust' => true,
        'bin' => true,
        // The README tells users to copy this skill from vendor/: it must ship.
        '.claude' => false,
        'src' => false,
        'config' => false,
        'README.md' => false,
    ]);
});

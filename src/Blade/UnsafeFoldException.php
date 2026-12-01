<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use RuntimeException;

/**
 * Thrown when strict fold mode is active and a component marked `fold: true`
 * contains runtime-dependent or stateful patterns.
 */
final class UnsafeFoldException extends RuntimeException
{
    /**
     * @param  list<string>  $reasons
     */
    public static function forComponent(string $path, array $reasons): self
    {
        return new self(sprintf(
            'Cannot fold Blade component [%s]: %s.',
            $path,
            implode('; ', $reasons),
        ));
    }
}

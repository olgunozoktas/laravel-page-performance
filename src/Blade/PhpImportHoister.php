<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use PhpToken;

/**
 * Hoists top-level PHP `use Foo\Bar;` import statements out of a compiled Blade
 * body so they sit at file scope above the generated component function.
 */
final readonly class PhpImportHoister
{
    /**
     * @return array{0: string, 1: string} [hoisted imports, cleaned body]
     */
    public static function extract(string $compiled): array
    {
        if (! str_contains($compiled, 'use ')) {
            return ['', $compiled];
        }

        $tokens = array_values(PhpToken::tokenize($compiled));
        $imports = [];
        $rebuilt = '';
        $count = count($tokens);
        $braceDepth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->text === '{') {
                $braceDepth++;
                $rebuilt .= $token->text;

                continue;
            }

            if ($token->text === '}') {
                $braceDepth = max(0, $braceDepth - 1);
                $rebuilt .= $token->text;

                continue;
            }

            // Only hoist namespace import `use` statements at brace depth 0, NOT closure `use ($var)`.
            if ($braceDepth === 0 && $token->is(T_USE)) {
                $nextNonWs = self::nextNonWhitespace($tokens, $i + 1);

                if ($nextNonWs !== null && $tokens[$nextNonWs]->text !== '(') {
                    $stmt = $token->text;
                    $j = $i + 1;

                    while ($j < $count && $tokens[$j]->text !== ';') {
                        $stmt .= $tokens[$j]->text;
                        $j++;
                    }

                    if ($j < $count && $tokens[$j]->text === ';') {
                        $stmt .= ';';
                        $imports[] = trim($stmt);
                        $i = $j;

                        continue;
                    }
                }
            }

            $rebuilt .= $token->text;
        }

        return [implode("\n", array_unique($imports)), $rebuilt];
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function nextNonWhitespace(array $tokens, int $start): ?int
    {
        $count = count($tokens);

        for ($i = $start; $i < $count; $i++) {
            if (! $tokens[$i]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                return $i;
            }
        }

        return null;
    }
}

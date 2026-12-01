<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use PhpToken;

/**
 * Parses PHP array definitions inside `@props([...])` and `@aware([...])` using
 * PHP's native tokenizer with zero external AST dependency.
 */
final readonly class ArrayDefinitionParser
{
    /**
     * @return array<string, array{hasDefault: bool, defaultPhp: string}>
     */
    public static function parse(string $expression): array
    {
        $trimmed = trim($expression);

        if ($trimmed === '') {
            return [];
        }

        $tokens = array_values(PhpToken::tokenize('<?php '.$trimmed.';'));
        $items = self::splitTopLevelArrayItems($tokens);
        $parsed = [];

        foreach ($items as $itemTokens) {
            $entry = self::parseArrayItem($itemTokens);

            if ($entry !== null) {
                $parsed[$entry['name']] = [
                    'hasDefault' => $entry['hasDefault'],
                    'defaultPhp' => $entry['defaultPhp'],
                ];
            }
        }

        return $parsed;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return list<list<PhpToken>>
     */
    private static function splitTopLevelArrayItems(array $tokens): array
    {
        $inArray = false;
        $depth = 0;
        $items = [];
        $current = [];

        foreach ($tokens as $token) {
            if ($token->is([T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            if (! $inArray) {
                if ($token->text === '[' || $token->text === '(') {
                    $inArray = true;
                    $depth = 1;
                }

                continue;
            }

            if ($token->text === '[' || $token->text === '(' || $token->text === '{') {
                $depth++;
                $current[] = $token;

                continue;
            }

            if ($token->text === ']' || $token->text === ')' || $token->text === '}') {
                $depth--;

                if ($depth === 0) {
                    if ($current !== []) {
                        $items[] = $current;
                    }

                    break;
                }

                $current[] = $token;

                continue;
            }

            if ($depth === 1 && $token->text === ',') {
                if ($current !== []) {
                    $items[] = $current;
                    $current = [];
                }

                continue;
            }

            $current[] = $token;
        }

        return $items;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return array{name: string, hasDefault: bool, defaultPhp: string}|null
     */
    private static function parseArrayItem(array $tokens): ?array
    {
        $arrowPos = null;
        $depth = 0;

        foreach ($tokens as $idx => $token) {
            if ($token->text === '[' || $token->text === '(' || $token->text === '{') {
                $depth++;
            } elseif ($token->text === ']' || $token->text === ')' || $token->text === '}') {
                $depth--;
            } elseif ($depth === 0 && $token->is(T_DOUBLE_ARROW)) {
                $arrowPos = $idx;

                break;
            }
        }

        if ($arrowPos === null) {
            $name = self::extractFirstString($tokens);

            return $name !== null ? ['name' => $name, 'hasDefault' => false, 'defaultPhp' => 'null'] : null;
        }

        $keyTokens = array_slice($tokens, 0, $arrowPos);
        $valueTokens = array_slice($tokens, $arrowPos + 1);
        $name = self::extractFirstString($keyTokens);

        if ($name === null) {
            return null;
        }

        $defaultPhp = trim(implode('', array_map(static fn (PhpToken $t): string => $t->text, $valueTokens)));

        return [
            'name' => $name,
            'hasDefault' => true,
            'defaultPhp' => $defaultPhp === '' ? 'null' : $defaultPhp,
        ];
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function extractFirstString(array $tokens): ?string
    {
        foreach ($tokens as $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $raw = substr($token->text, 1, -1);

                return $raw !== '' ? $raw : null;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Contracts\Support\DeferringDisplayableValue;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\EncodedHtmlString;

/**
 * Laravel 13+ fast HTML escaper that bypasses per-echo `new EncodedHtmlString`
 * and closure allocations while reading `parent::$encodeUsingFactory` directly
 * so custom `EncodedHtmlString::encodeUsing()` callbacks take effect immediately.
 */
final class EncodedHtmlEscaper extends EncodedHtmlString
{
    public static function escape(mixed $value, bool $doubleEncode = true): string
    {
        if (parent::$encodeUsingFactory === null) {
            if (is_string($value)) {
                return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $doubleEncode);
            }

            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }

            if ($value === null) {
                return '';
            }
        }

        if ($value instanceof Htmlable && ! $value instanceof DeferringDisplayableValue) {
            return $value->toHtml();
        }

        /** @var \BackedEnum|DeferringDisplayableValue|Htmlable|float|int|string|null $value */
        return e($value, $doubleEncode);
    }
}

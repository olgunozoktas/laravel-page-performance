<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

/**
 * Immutable representation of one parsed `<x-...>` Blade component tag.
 */
final readonly class ComponentTag
{
    /**
     * @param  list<array{name: string, value: string, bound: bool, short: bool, boolean: bool, rawAttr: bool}>  $attributes
     * @param  array<string, array{body: string, attributes: list<array{name: string, value: string, bound: bool, short: bool, boolean: bool, rawAttr: bool}>}>  $namedSlots
     */
    public function __construct(
        public string $name,
        public int $startOffset,
        public int $endOffset,
        public bool $selfClosing,
        public array $attributes,
        public string $defaultSlot,
        public array $namedSlots,
        public bool $hasRawPhpAttributes,
        public bool $hasConditionalSlots = false,
    ) {}

    public function hasAnySlotContent(): bool
    {
        if (trim($this->defaultSlot) !== '') {
            return true;
        }

        return $this->namedSlots !== [];
    }

    /**
     * True when every attribute is a static literal (no PHP expressions or
     * Blade echo tags) and every slot body is static HTML.
     */
    public function hasOnlyStaticInputs(): bool
    {
        if ($this->hasRawPhpAttributes) {
            return false;
        }

        foreach ($this->attributes as $attr) {
            if ($attr['bound'] || $attr['short'] || $attr['rawAttr']) {
                return false;
            }

            if (self::containsDynamicBlade($attr['value'])) {
                return false;
            }
        }

        if (self::containsDynamicBlade($this->defaultSlot)) {
            return false;
        }

        foreach ($this->namedSlots as $slot) {
            if (self::containsDynamicBlade($slot['body'])) {
                return false;
            }

            foreach ($slot['attributes'] as $slotAttr) {
                if ($slotAttr['bound'] || $slotAttr['short'] || $slotAttr['rawAttr'] || self::containsDynamicBlade($slotAttr['value'])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * True when every slot body (default + named) contains no dynamic Blade/PHP
     * and no nested component tags, allowing safe request memoization even for
     * components with static slots like `<x-badge color="green">Active</x-badge>`.
     */
    public function hasStaticSlotsOnly(): bool
    {
        if (self::containsDynamicBlade($this->defaultSlot) || str_contains($this->defaultSlot, '<x-')) {
            return false;
        }

        foreach ($this->namedSlots as $slot) {
            if (self::containsDynamicBlade($slot['body']) || str_contains($slot['body'], '<x-')) {
                return false;
            }

            foreach ($slot['attributes'] as $slotAttr) {
                if ($slotAttr['bound'] || $slotAttr['short'] || $slotAttr['rawAttr'] || self::containsDynamicBlade($slotAttr['value'])) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function containsDynamicBlade(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        return str_contains($text, '{{')
            || str_contains($text, '{!!')
            || str_contains($text, '<?')
            || preg_match('/(?<![\w@])@[a-zA-Z]/', $text) === 1;
    }
}

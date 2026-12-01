<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Str;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\Factory as ViewFactory;
use stdClass;

/**
 * Manages the per-request `@aware` component attribute and slot stack for
 * compiled Blade components, with kebab-to-camelCase normalization and
 * fallback to Laravel's ViewFactory consumable component stack.
 */
final class BladeAwareStack
{
    /** @var list<array<string, mixed>> */
    private array $dataStack = [];

    /** @var list<array<string, mixed>> */
    private array $slotsStack = [];

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $slots
     */
    public function push(array $data, array $slots = []): void
    {
        if (($data['attributes'] ?? null) instanceof ComponentAttributeBag) {
            /** @var array<string, mixed> $bagAttrs */
            $bagAttrs = $data['attributes']->getAttributes();
            unset($data['attributes']);
            $data = array_merge($bagAttrs, $data);
        }

        foreach ($data as $key => $value) {
            if (str_contains((string) $key, '-')) {
                $camel = Str::camel((string) $key);

                if (! array_key_exists($camel, $data)) {
                    $data[$camel] = $value;
                }
            }
        }

        $this->dataStack[] = $data;
        $this->slotsStack[] = $slots;
    }

    /**
     * @param  array<string, mixed>  $slots
     */
    public function pushSlots(array $slots): void
    {
        $top = count($this->slotsStack) - 1;

        if ($top >= 0) {
            $this->slotsStack[$top] = $slots;
        }
    }

    public function pop(): void
    {
        array_pop($this->dataStack);
        array_pop($this->slotsStack);
    }

    public function resolve(ViewFactory $view, string $key, mixed $default = null): mixed
    {
        $camelKey = str_contains($key, '-') ? Str::camel($key) : $key;

        for ($i = count($this->dataStack) - 1; $i >= 0; $i--) {
            if (array_key_exists($key, $this->slotsStack[$i])) {
                return $this->slotsStack[$i][$key];
            }

            if ($camelKey !== $key && array_key_exists($camelKey, $this->slotsStack[$i])) {
                return $this->slotsStack[$i][$camelKey];
            }

            if (array_key_exists($key, $this->dataStack[$i])) {
                return $this->dataStack[$i][$key];
            }

            if ($camelKey !== $key && array_key_exists($camelKey, $this->dataStack[$i])) {
                return $this->dataStack[$i][$camelKey];
            }
        }

        $sentinel = new stdClass;
        $fromBlade = $view->getConsumableComponentData($key, $sentinel);

        if ($fromBlade !== $sentinel) {
            return $fromBlade;
        }

        return value($default);
    }

    public function flush(): void
    {
        $this->dataStack = [];
        $this->slotsStack = [];
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use JsonException;

/**
 * What each Livewire component costs in payload, read straight from the HTML.
 *
 * PRIVACY INVARIANT: `memo.name`, `memo.id`, and top-level `data` property
 * NAMES and serialized BYTE LENGTHS are recorded; property VALUES are NEVER
 * read, stored, or emitted to any report or terminal output.
 */
final readonly class SnapshotReader
{
    /**
     * @param  list<array{name: string, id: string, bytes: int, properties: list<array{name: string, bytes: int}>}>  $components
     */
    private function __construct(
        public array $components,
        public int $unreadable,
    ) {}

    public static function read(string $html): self
    {
        if (! str_contains($html, 'wire:snapshot=')) {
            return new self([], 0);
        }

        $quote = chr(34);

        preg_match_all(
            sprintf('/wire:snapshot=%s([^%s]*)%s/', $quote, $quote, $quote),
            $html,
            $matches,
        );

        $components = [];
        $unreadable = 0;

        foreach ($matches[1] as $encoded) {
            $decoded = html_entity_decode($encoded, ENT_QUOTES);
            $parsed = self::parseSnapshot($decoded);

            if ($parsed === null) {
                $unreadable++;

                continue;
            }

            $components[] = [
                'name' => $parsed['name'],
                'id' => $parsed['id'],
                'bytes' => strlen($decoded),
                'properties' => $parsed['properties'],
            ];
        }

        return new self($components, $unreadable);
    }

    public function count(): int
    {
        return count($this->components);
    }

    public function totalBytes(): int
    {
        return array_sum(array_column($this->components, 'bytes'));
    }

    /** Every mount of one component name, summed — a component can appear twice on a page. */
    public function bytesFor(string $name): int
    {
        $matching = array_filter($this->components, static fn (array $c): bool => $c['name'] === $name);

        return array_sum(array_column($matching, 'bytes'));
    }

    /**
     * @return array{name: string, id: string, bytes: int, properties: list<array{name: string, bytes: int}>}|null
     */
    public function heaviest(): ?array
    {
        $heaviest = null;

        foreach ($this->components as $component) {
            if ($heaviest === null || $component['bytes'] > $heaviest['bytes']) {
                $heaviest = $component;
            }
        }

        return $heaviest;
    }

    /**
     * Privacy-safe property size breakdown sorted heaviest component first.
     *
     * @return list<array{component: string, bytes: int, properties: list<array{name: string, bytes: int}>}>
     */
    public function propertyBreakdown(int $limitPerComponent = 5): array
    {
        $sorted = $this->components;
        usort($sorted, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

        $out = [];

        foreach ($sorted as $comp) {
            $out[] = [
                'component' => $comp['name'],
                'bytes' => $comp['bytes'],
                'properties' => array_slice($comp['properties'], 0, max(1, $limitPerComponent)),
            ];
        }

        return $out;
    }

    /**
     * Component id => name, for naming the spans the profile listener collects.
     *
     * @return array<string, string>
     */
    public function names(): array
    {
        return array_column($this->components, 'name', 'id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $heaviest = $this->heaviest();

        return [
            'components' => $this->count(),
            'snapshot_bytes' => $this->totalBytes(),
            'unreadable' => $this->unreadable,
            'heaviest' => $heaviest === null ? null : [
                'name' => $heaviest['name'],
                'id' => $heaviest['id'],
                'bytes' => $heaviest['bytes'],
                'top_properties' => array_slice($heaviest['properties'], 0, 5),
            ],
        ];
    }

    /**
     * @return array{name: string, id: string, properties: list<array{name: string, bytes: int}>}|null
     */
    private static function parseSnapshot(string $json): ?array
    {
        try {
            $snapshot = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($snapshot) || ! is_array($snapshot['memo'] ?? null)) {
            return null;
        }

        $name = $snapshot['memo']['name'] ?? null;
        $id = $snapshot['memo']['id'] ?? null;

        if (! is_string($name) || ! is_string($id)) {
            return null;
        }

        $properties = [];

        if (is_array($snapshot['data'] ?? null)) {
            foreach ($snapshot['data'] as $propName => $value) {
                if (! is_string($propName)) {
                    continue;
                }

                // Measure serialized byte length ONLY; never store or return the value itself.
                $encoded = json_encode($value);
                $properties[] = [
                    'name' => $propName,
                    'bytes' => is_string($encoded) ? strlen($encoded) : 0,
                ];
            }

            usort($properties, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        }

        return [
            'name' => $name,
            'id' => $id,
            'properties' => $properties,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report\Extractors;

use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\FindingExtractor;
use Olgun\PagePerformance\Report\PageFinding;
use Olgun\PagePerformance\RequestMeasurement;

/**
 * Names each nested Livewire child that is a candidate for lazy loading
 * (`livewire-lazy-candidate`, a characteristic, never a defect).
 *
 * A child is a candidate when its parent spent at least
 * `page-performance.livewire_lazy.min_ms` rendering it and that is at least a
 * quarter of the parent's render (the `child-heavy` share). A lazy child moves
 * that render out of the first response into its own request, so it helps only
 * when the first paint does not need the child. The sweep cannot see the fold,
 * so the app owner decides, and lists each child that the first paint needs in
 * `page-performance.livewire_lazy.ignore` to silence it.
 *
 * Measured on 2026-12-03 on a Livewire 4 application: 9 of 132 pages had a child
 * that took 75–92% of its parent's render (13–56 ms).
 *
 * Pattern: **Strategy** ({@see FindingExtractor}), composed by `FindingCollector`.
 */
final readonly class LivewireLazyCandidateExtractor implements FindingExtractor
{
    public const string FINDING = 'livewire-lazy-candidate';

    private const float MIN_SHARE = 0.25;

    private const float DEFAULT_MIN_MS = 20.0;

    /**
     * @param  list<string>  $labels
     * @return list<PageFinding>
     */
    public function extract(
        PageResult $result,
        RequestMeasurement $run,
        array $labels,
        ?float $runMedianMs,
    ): array {
        $minMs = self::configuredMinMs();
        $ignored = array_flip(self::configuredIgnore());
        $found = [];

        foreach ($run->components as $parent) {
            $parentMs = $parent->renderMs();

            foreach ($parent->childIds as $childId) {
                $childMs = $run->childMs[$childId] ?? 0.0;

                if ($childMs < $minMs || $childMs / max($parentMs, 0.01) < self::MIN_SHARE) {
                    continue;
                }

                $child = $run->componentName($childId);

                if (isset($ignored[$child])) {
                    continue;
                }

                $found[] = new PageFinding(
                    finding: self::FINDING,
                    evidence: sprintf(
                        '%s renders in %.1f ms (%.0f%% of %s); if the first paint does not need it, try <livewire:%s lazy /> or #[Lazy], with a placeholder of the same height',
                        $child,
                        $childMs,
                        $childMs / max($parentMs, 0.01) * 100,
                        $parent->name,
                        $child,
                    ),
                );
            }
        }

        return $found;
    }

    public static function configuredMinMs(): float
    {
        $value = config('page-performance.livewire_lazy.min_ms', self::DEFAULT_MIN_MS);

        return is_numeric($value) ? (float) $value : self::DEFAULT_MIN_MS;
    }

    /**
     * @return list<string>
     */
    public static function configuredIgnore(): array
    {
        $value = config('page-performance.livewire_lazy.ignore', []);

        return is_array($value)
            ? array_values(array_filter($value, static fn (mixed $name): bool => is_string($name) && $name !== ''))
            : [];
    }
}

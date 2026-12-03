<?php

declare(strict_types=1);

use Olgun\PagePerformance\ComponentTiming;
use Olgun\PagePerformance\LoadState;
use Olgun\PagePerformance\MeasurableRoute;
use Olgun\PagePerformance\OpcacheState;
use Olgun\PagePerformance\PageReport;
use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\QueryDigest;
use Olgun\PagePerformance\Report\Extractors\LivewireLazyCandidateExtractor;
use Olgun\PagePerformance\Report\FindingCollector;
use Olgun\PagePerformance\RequestMeasurement;
use Olgun\PagePerformance\SnapshotReader;
use Olgun\PagePerformance\Support\EditorLink;

/**
 * A page whose `page.shell` component renders in `$parentMs` and spends
 * `$childMs` of it on each child (child id => [name, ms]).
 *
 * @param  array<string, array{0: string, 1: float}>  $children
 */
function lazyCandidateRun(float $parentMs, array $children): RequestMeasurement
{
    $components = [new ComponentTiming('p1', 'page.shell', null, ['render' => $parentMs, 'child' => array_sum(array_column($children, 1))], array_keys($children), 0)];
    $childMs = [];

    foreach ($children as $id => [$name, $ms]) {
        $components[] = new ComponentTiming($id, $name, 'p1', ['render' => $ms], [], 0);
        $childMs[$id] = $ms;
    }

    return new RequestMeasurement(
        status: 200,
        wallMs: $parentMs + 10.0,
        livewireMs: $parentMs,
        queries: QueryDigest::of([]),
        snapshots: SnapshotReader::read(''),
        components: $components,
        bytes: 1024,
        childMs: $childMs,
        precomputedCompressedBytes: 512,
    );
}

/**
 * @return list<string> the evidence of each `livewire-lazy-candidate` finding
 */
function lazyCandidateEvidence(RequestMeasurement $run): array
{
    $result = new PageResult(MeasurableRoute::measurable('home', '/'), $run->wallMs, [$run]);
    $findings = (new LivewireLazyCandidateExtractor)->extract($result, $run, [], null);

    return array_map(static fn ($finding): string => $finding->evidence, $findings);
}

it('names a dominant child over the threshold, with its time, share, parent and the lazy hint', function (): void {
    $evidence = lazyCandidateEvidence(lazyCandidateRun(40.0, ['c1' => ['dashboard.board', 32.0]]));

    expect($evidence)->toBe([
        'dashboard.board renders in 32.0 ms (80% of page.shell); if the first paint does not need it, try <livewire:dashboard.board lazy /> or #[Lazy], with a placeholder of the same height',
    ]);
});

it('gives nothing for a child under min_ms or under a quarter of its parent render', function (): void {
    expect(lazyCandidateEvidence(lazyCandidateRun(19.0, ['c1' => ['fast.child', 19.9]])))->toBe([])
        ->and(lazyCandidateEvidence(lazyCandidateRun(200.0, ['c1' => ['small.share', 49.0]])))->toBe([])
        ->and(lazyCandidateEvidence(lazyCandidateRun(80.0, ['c1' => ['exact.edge', 20.0]])))->toHaveCount(1);
});

it('names every qualifying child of one parent', function (): void {
    $run = lazyCandidateRun(100.0, ['c1' => ['first.child', 40.0], 'c2' => ['second.child', 30.0], 'c3' => ['tiny.child', 5.0]]);

    $evidence = lazyCandidateEvidence($run);

    expect($evidence)->toHaveCount(2)
        ->and($evidence[0])->toStartWith('first.child renders in 40.0 ms (40% of page.shell)')
        ->and($evidence[1])->toStartWith('second.child renders in 30.0 ms (30% of page.shell)');
});

it('reads min_ms and ignore from config, and falls back on a bad value', function (): void {
    config()->set('page-performance.livewire_lazy.min_ms', 10);
    expect(lazyCandidateEvidence(lazyCandidateRun(20.0, ['c1' => ['mid.child', 15.0]])))->toHaveCount(1);

    config()->set('page-performance.livewire_lazy.min_ms', 'not-a-number');
    expect(LivewireLazyCandidateExtractor::configuredMinMs())->toBe(20.0)
        ->and(lazyCandidateEvidence(lazyCandidateRun(20.0, ['c1' => ['mid.child', 15.0]])))->toBe([]);

    config()->set('page-performance.livewire_lazy.min_ms', 20);
    config()->set('page-performance.livewire_lazy.ignore', ['hero.board', 7, '']);
    expect(LivewireLazyCandidateExtractor::configuredIgnore())->toBe(['hero.board'])
        ->and(lazyCandidateEvidence(lazyCandidateRun(40.0, ['c1' => ['hero.board', 32.0]])))->toBe([])
        ->and(lazyCandidateEvidence(lazyCandidateRun(40.0, ['c1' => ['other.board', 32.0]])))->toHaveCount(1);
});

it('reports the candidate as a characteristic through the default collector, never as a defect', function (): void {
    $run = lazyCandidateRun(40.0, ['c1' => ['dashboard.board', 32.0]]);

    $report = new PageReport(
        results: [new PageResult(MeasurableRoute::measurable('dashboard', '/dashboard'), $run->wallMs, [$run])],
        skipped: [],
        livewireTimingAvailable: true,
        opcache: new OpcacheState,
        loadState: new LoadState,
        findingCollector: FindingCollector::defaults(),
    );

    $links = new EditorLink(null, '', false);

    expect(array_column($report->characteristicRows($links), 2))->toContain('livewire-lazy-candidate')
        ->and(array_column($report->findingRows($links), 2))->not->toContain('livewire-lazy-candidate')
        ->and(array_column($report->findingRows($links), 2))->toContain('child-heavy');
});

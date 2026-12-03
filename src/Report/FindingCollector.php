<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Report;

use Olgun\PagePerformance\PageDiagnosis;
use Olgun\PagePerformance\PageReport;
use Olgun\PagePerformance\PageResult;
use Olgun\PagePerformance\Report\Extractors\BundleFindingExtractor;
use Olgun\PagePerformance\Report\Extractors\EloquentAndCacheFindingExtractor;
use Olgun\PagePerformance\Report\Extractors\HtmlFindingExtractor;
use Olgun\PagePerformance\Report\Extractors\LivewireFindingExtractor;
use Olgun\PagePerformance\Report\Extractors\LivewireLazyCandidateExtractor;
use Olgun\PagePerformance\Report\Extractors\MeasurementNoiseExtractor;
use Olgun\PagePerformance\Report\Extractors\PayloadFindingExtractor;
use Olgun\PagePerformance\Report\Extractors\QueryDefectExtractor;
use Olgun\PagePerformance\Report\Extractors\RuntimeFindingExtractor;
use Olgun\PagePerformance\RequestMeasurement;
use Olgun\PagePerformance\Support\EditorLink;

/**
 * Composes {@see FindingExtractor} strategies, runs them once per measured page,
 * and deduplicates identical findings across pages for {@see PageReport}.
 *
 * Pattern: **Composite / Pipeline** over {@see FindingExtractor} strategies.
 */
final readonly class FindingCollector
{
    /**
     * @param  list<FindingExtractor>  $extractors
     */
    public function __construct(private array $extractors) {}

    public static function defaults(): self
    {
        return new self([
            new QueryDefectExtractor,
            new EloquentAndCacheFindingExtractor,
            new RuntimeFindingExtractor,
            new LivewireFindingExtractor,
            new LivewireLazyCandidateExtractor,
            new PayloadFindingExtractor,
            new BundleFindingExtractor,
            new HtmlFindingExtractor,
            new MeasurementNoiseExtractor,
        ]);
    }

    /**
     * Extract findings once per page across a pre-sorted result list.
     *
     * @param  list<PageResult>  $sortedResults
     * @param  array<int, PageDiagnosis>  $diagnosesByIndex
     * @return list<array{page: string, findings: list<PageFinding>}>
     */
    public function collectAll(array $sortedResults, array $diagnosesByIndex, ?float $runMedianMs): array
    {
        $collected = [];

        foreach ($sortedResults as $index => $result) {
            $run = $result->representative();
            $diagnosis = $diagnosesByIndex[$index] ?? $result->diagnosis($runMedianMs);

            if (! $run instanceof RequestMeasurement || ! $run->answeredWithThePage() || $diagnosis->isOk()) {
                continue;
            }

            $labels = $diagnosis->labels();
            $pageFindings = [];

            foreach ($this->extractors as $extractor) {
                foreach ($extractor->extract($result, $run, $labels, $runMedianMs) as $finding) {
                    $pageFindings[] = $finding;
                }
            }

            if ($pageFindings !== []) {
                $collected[] = [
                    'page' => $result->route->label(),
                    'findings' => $pageFindings,
                ];
            }
        }

        return $collected;
    }

    /**
     * Group pre-collected findings into numbered defect or characteristic table rows.
     *
     * @param  list<array{page: string, findings: list<PageFinding>}>  $collected
     * @return list<array<int, string>>
     */
    public static function groupedRows(array $collected, EditorLink $links, bool $defectsOnly): array
    {
        /** @var array<string, array{finding: PageFinding, pages: list<string>}> $groups */
        $groups = [];

        foreach ($collected as $entry) {
            foreach ($entry['findings'] as $finding) {
                if ($finding->isDefect() !== $defectsOnly) {
                    continue;
                }

                $key = $finding->groupKey();
                $groups[$key] ??= ['finding' => $finding, 'pages' => []];
                $groups[$key]['pages'][] = $entry['page'];
            }
        }

        $rows = [];
        $n = 0;

        foreach ($groups as $group) {
            $pages = $group['pages'];
            $finding = $group['finding'];

            $rows[] = [
                (string) ++$n,
                count($pages) === 1 ? $pages[0] : sprintf('%d pages', count($pages)),
                $finding->finding,
                $finding->evidence,
                $finding->where === '' ? '—' : $links->render($finding->where),
            ];
        }

        return $rows;
    }

    /**
     * Map each grouped finding label to the list of pages carrying it (for `--json`).
     *
     * @param  list<array{page: string, findings: list<PageFinding>}>  $collected
     * @return array<string, list<string>>
     */
    public static function findingPages(array $collected): array
    {
        $groups = [];

        foreach ($collected as $entry) {
            foreach ($entry['findings'] as $finding) {
                $groups[$finding->labelKey()][] = $entry['page'];
            }
        }

        return $groups;
    }

    /**
     * Extract numbered locations across defects then characteristics for `--open=N`.
     *
     * @param  list<array{page: string, findings: list<PageFinding>}>  $collected
     * @return array<int, string>
     */
    public static function locations(array $collected): array
    {
        $plain = new EditorLink(null, '', false);
        $found = [];
        $n = 0;

        foreach ([self::groupedRows($collected, $plain, true), self::groupedRows($collected, $plain, false)] as $table) {
            foreach ($table as $row) {
                $n++;

                if ($row[4] !== '—' && $row[4] !== 'location unknown') {
                    $found[$n] = $row[4];
                }
            }
        }

        return $found;
    }
}

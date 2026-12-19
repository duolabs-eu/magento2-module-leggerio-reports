<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

/**
 * "Real visitors": merges the daily histograms of one device over the period and gives, per variant (original
 * page, optimized copy) and metric, the 75th percentile and the shares of good / needs improvement / poor views.
 *
 * Histogram rules of the service: N edges, N+1 counts; counts[0] = values <= edges[0],
 * counts[i] = values in (edges[i-1], edges[i]], the last = values above the last edge. p75 is the upper edge of
 * the first bucket where the running sum reaches 75 % (open last bucket: "more than the last edge"). The Core Web
 * Vitals thresholds are edges, so the shares are exact.
 */
class FieldReport
{
    public const VARIANTS = ['original', 'optimized'];
    /** Page types of the connector's classifier, in report order; an unknown type follows, alphabetically. */
    public const PAGE_TYPES = ['home', 'category', 'product', 'cms', 'other'];
    public const METRICS = ['lcp', 'inp', 'cls', 'ttfb'];
    /** Core Web Vitals: good up to and including, poor above. */
    public const THRESHOLDS = [
        'lcp' => [2500, 4000],
        'inp' => [200, 500],
        'cls' => [0.1, 0.25],
        'ttfb' => [800, 1800],
    ];

    /**
     * Field data report from the RUM rows.
     *
     * @param array<int,array<string,mixed>> $rows Rows of RumRepository::fetch() (one device, the period)
     * @return array{
     *     views: int,
     *     hasOriginal: bool,
     *     variants: array<string, array{views: int, metrics: array<string, array{
     *         count: int, p75: float|null, above: bool, good: float, needsImprovement: float, poor: float
     *     }>}>
     * }
     */
    public function build(array $rows): array
    {
        $merged = [];
        $views = [];
        foreach (self::VARIANTS as $variant) {
            $views[$variant] = 0;
            $merged[$variant] = [];
        }
        foreach ($rows as $row) {
            $variant = (string)($row['variant'] ?? '');
            if (!isset($merged[$variant])) {
                continue;
            }
            $views[$variant] += (int)($row['views'] ?? 0);
            foreach (self::METRICS as $metric) {
                $counts = $row['histograms'][$metric] ?? null;
                $edges = $row['edges'][$metric] ?? null;
                if (!is_array($counts) || !is_array($edges) || count($counts) !== count($edges) + 1) {
                    continue;
                }
                // Rows are merged per edge set; the set holding the most views wins below.
                $key = json_encode($edges);
                $merged[$variant][$metric][$key] ??= ['edges' => $edges, 'counts' => array_fill(0, count($counts), 0)];
                foreach ($counts as $i => $count) {
                    $merged[$variant][$metric][$key]['counts'][$i] += (int)$count;
                }
            }
        }

        $variants = [];
        foreach (self::VARIANTS as $variant) {
            $metrics = [];
            foreach (self::METRICS as $metric) {
                $best = null;
                foreach ($merged[$variant][$metric] ?? [] as $set) {
                    if ($best === null || array_sum($set['counts']) > array_sum($best['counts'])) {
                        $best = $set;
                    }
                }
                $metrics[$metric] = $this->summarize(
                    $metric,
                    $best['counts'] ?? [],
                    $best['edges'] ?? []
                );
            }
            $variants[$variant] = ['views' => $views[$variant], 'metrics' => $metrics];
        }

        return [
            'views' => $views['original'] + $views['optimized'],
            'hasOriginal' => $this->hasData($variants['original']),
            'variants' => $variants,
        ];
    }

    /**
     * The same report per page type (p75 by page type and device).
     *
     * @param array<int,array<string,mixed>> $rows Rows of RumRepository::fetch() (one device, the period)
     * @return array<string, array<string, mixed>> page type => build() of its rows; types without views are left out
     */
    public function byPageType(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $type = (string)($row['page_type'] ?? '');
            $groups[$type === '' ? 'other' : $type][] = $row;
        }
        $known = array_flip(self::PAGE_TYPES);
        uksort($groups, static function (string $a, string $b) use ($known): int {
            $rankA = $known[$a] ?? PHP_INT_MAX;
            $rankB = $known[$b] ?? PHP_INT_MAX;

            return $rankA === $rankB ? strcmp($a, $b) : $rankA <=> $rankB;
        });
        $result = [];
        foreach ($groups as $type => $typeRows) {
            $report = $this->build($typeRows);
            if ($report['views'] > 0) {
                $result[$type] = $report;
            }
        }

        return $result;
    }

    /**
     * Shares and 75th percentile of one metric.
     *
     * @param string $metric
     * @param array<int,int> $counts
     * @param array<int,int|float> $edges
     * @return array{count: int, p75: float|null, above: bool, good: float, needsImprovement: float, poor: float}
     */
    public function summarize(string $metric, array $counts, array $edges): array
    {
        $total = array_sum($counts);
        $result = ['count' => $total, 'p75' => null, 'above' => false, 'good' => 0.0, 'needsImprovement' => 0.0,
            'poor' => 0.0];
        if ($total <= 0) {
            return $result;
        }
        $need = 0.75 * $total;
        $sum = 0;
        foreach ($counts as $i => $count) {
            $sum += $count;
            if ($sum >= $need) {
                if ($i < count($edges)) {
                    $result['p75'] = (float)$edges[$i];
                } else {
                    $result['p75'] = (float)end($edges);
                    $result['above'] = true;
                }
                break;
            }
        }
        [$goodUpTo, $poorAbove] = self::THRESHOLDS[$metric];
        $good = $poor = 0;
        foreach ($counts as $i => $count) {
            // Upper edge of bucket i; the open last bucket has none (it is above every threshold).
            $upper = $i < count($edges) ? (float)$edges[$i] : INF;
            $lower = $i > 0 ? (float)$edges[$i - 1] : -INF;
            if ($upper <= $goodUpTo) {
                $good += $count;
            } elseif ($lower >= $poorAbove) {
                $poor += $count;
            }
        }
        $result['good'] = (float)$good / $total;
        $result['poor'] = (float)$poor / $total;
        $result['needsImprovement'] = max(0.0, 1 - $result['good'] - $result['poor']);

        return $result;
    }

    /**
     * Whether the report has any field data.
     *
     * @param array{views:int,metrics:array<string,array{count:int}>} $variant
     * @return bool
     */
    private function hasData(array $variant): bool
    {
        foreach ($variant['metrics'] as $metric) {
            if ($metric['count'] > 0) {
                return true;
            }
        }

        return false;
    }
}

<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

/**
 * Builds the Page Speed report from measurement rows of one device.
 *
 * "Before" is the original page, "after" is the optimized copy. Summary numbers compare only pages measured in
 * both variants, each by its latest measurement: a median over different sets of pages would compare nothing.
 *
 * The trend (0.7.0) has one point per measurement round when the rows carry round_at (point = the round's start
 * day, median score per variant within the round); rows without it (older services) give one point per day.
 */
class ReportBuilder
{
    public const METRICS = ['score', 'lcp_ms', 'tbt_ms', 'bytes'];
    public const TREND_BY_ROUND = 'round';
    public const TREND_BY_DAY = 'day';
    public const TREND_MIXED = 'mixed';
    private const TYPE_ORDER = ['home', 'category', 'product', 'cms', 'other'];

    /**
     * Lab report from the measurement rows.
     *
     * @param array<int,array<string,mixed>> $rows Rows of MeasurementRepository::fetch()
     * @return array{
     *     pages: array<int, array{url: string, type: string, before: array<string, mixed>|null,
     *         after: array<string, mixed>|null}>,
     *     paired: int,
     *     summary: array<string, array{before: float|null, after: float|null}>,
     *     types: array<int, array{type: string, pages: int, before: float|null, after: float|null}>,
     *     trend: array<int, array{day: string, round: bool, before: float|null, after: float|null}>,
     *     trendBy: string round|day|mixed (rounds and, before the service sent rounds, days)
     * }
     */
    public function build(array $rows): array
    {
        $latest = [];
        $daily = [];
        foreach ($rows as $row) {
            $url = (string)$row['url'];
            $variant = $row['variant'] === MeasurementParser::VARIANT_OPTIMIZED ? 'after' : 'before';
            $at = (string)$row['measured_at'];
            if (!isset($latest[$url][$variant]) || $at >= (string)$latest[$url][$variant]['measured_at']) {
                $latest[$url][$variant] = $row;
            }
            $round = isset($row['round_at']) && is_string($row['round_at']) && $row['round_at'] !== ''
                ? $row['round_at']
                : null;
            // A round key is the full start time (two rounds may start on one day), a day key is the date only.
            $key = $round ?? substr($at, 0, 10);
            $daily[$key]['round'] = $round !== null;
            // One value per page and device within a point: "Measure again" during a round can measure a page twice
            // in that round; the later measurement counts.
            $page = $url . '|' . (string)($row['device'] ?? '');
            if (!isset($daily[$key][$variant][$page]) || $at >= $daily[$key][$variant][$page]['at']) {
                $daily[$key][$variant][$page] = ['at' => $at, 'score' => (float)$row['score']];
            }
        }

        $pages = [];
        foreach ($latest as $url => $variants) {
            $known = $variants['after'] ?? $variants['before'];
            $type = (string)($known['page_type'] ?? '');
            $pages[] = [
                'url' => (string)$url,
                'type' => in_array($type, self::TYPE_ORDER, true) ? $type : 'other',
                'before' => $variants['before'] ?? null,
                'after' => $variants['after'] ?? null,
            ];
        }
        usort($pages, static function (array $a, array $b): int {
            return [array_search($a['type'], self::TYPE_ORDER, true), $a['url']]
                <=> [array_search($b['type'], self::TYPE_ORDER, true), $b['url']];
        });

        $paired = array_values(array_filter(
            $pages,
            static fn (array $page): bool => $page['before'] !== null && $page['after'] !== null
        ));

        $summary = [];
        foreach (self::METRICS as $metric) {
            $summary[$metric] = [
                'before' => $this->median($this->column($paired, 'before', $metric)),
                'after' => $this->median($this->column($paired, 'after', $metric)),
            ];
        }

        $types = [];
        foreach (self::TYPE_ORDER as $type) {
            $ofType = array_values(array_filter($paired, static fn (array $page): bool => $page['type'] === $type));
            if ($ofType !== []) {
                $types[] = [
                    'type' => $type,
                    'pages' => count($ofType),
                    'before' => $this->median($this->column($ofType, 'before', 'score')),
                    'after' => $this->median($this->column($ofType, 'after', 'score')),
                ];
            }
        }

        ksort($daily, SORT_STRING);
        $trend = [];
        $kinds = [];
        foreach ($daily as $key => $variants) {
            $kinds[$variants['round'] ? self::TREND_BY_ROUND : self::TREND_BY_DAY] = true;
            $trend[] = [
                'day' => substr((string)$key, 0, 10),
                'round' => $variants['round'],
                'before' => $this->median(array_column($variants['before'] ?? [], 'score')),
                'after' => $this->median(array_column($variants['after'] ?? [], 'score')),
            ];
        }

        $trendBy = count($kinds) > 1
            ? self::TREND_MIXED
            : (isset($kinds[self::TREND_BY_ROUND]) ? self::TREND_BY_ROUND : self::TREND_BY_DAY);

        return [
            'pages' => $pages,
            'paired' => count($paired),
            'summary' => $summary,
            'types' => $types,
            'trend' => $trend,
            'trendBy' => $trendBy,
        ];
    }

    /**
     * One "before and after" result per measurement round (0.7.6): the service measures the shop's pages
     * in a round every `schedule.everyDays` (by plan: Start monthly, Growth and Scale weekly), and each round is
     * its own report. Rows without a round (measured outside one, older services) are not part of any.
     *
     * @param array<int,array<string,mixed>> $rows Rows of MeasurementRepository::fetch(), one device and source
     * @return array<int, array{round: string, pages: int, paired: int, faster: int, compared: int,
     *     score: array{before: float|null, after: float|null}, lcp_ms: array{before: float|null, after: float|null}}>
     *     Newest round first; `round` is the stored round_at; `faster` of `compared` (pairs with both LCPs)
     */
    public function rounds(array $rows): array
    {
        $byRound = [];
        foreach ($rows as $row) {
            $round = $row['round_at'] ?? null;
            if (is_string($round) && $round !== '') {
                $byRound[$round][] = $row;
            }
        }
        krsort($byRound, SORT_STRING);
        $result = [];
        foreach ($byRound as $round => $roundRows) {
            $report = $this->build($roundRows);
            $faster = 0;
            $compared = 0;
            foreach ($report['pages'] as $page) {
                $before = $page['before']['lcp_ms'] ?? null;
                $after = $page['after']['lcp_ms'] ?? null;
                if ($before === null || $after === null || $before === '' || $after === '') {
                    continue;
                }
                $compared++;
                // Equal LCP is not faster.
                if ((float)$after < (float)$before) {
                    $faster++;
                }
            }
            $result[] = [
                'round' => (string)$round,
                'pages' => count($report['pages']),
                'paired' => $report['paired'],
                'faster' => $faster,
                'compared' => $compared,
                'score' => $report['summary']['score'],
                'lcp_ms' => $report['summary']['lcp_ms'],
            ];
        }

        return $result;
    }

    /**
     * Median of the values.
     *
     * @param array<int,int|float> $values
     * @return float|null
     */
    public function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? (float)$values[$middle]
            : ((float)$values[$middle - 1] + (float)$values[$middle]) / 2;
    }

    /**
     * Values of one metric of one variant.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param string $variant
     * @param string $metric
     * @return array<int, float>
     */
    private function column(array $pages, string $variant, string $metric): array
    {
        $values = [];
        foreach ($pages as $page) {
            $value = $page[$variant][$metric] ?? null;
            if ($value !== null && $value !== '') {
                $values[] = (float)$value;
            }
        }

        return $values;
    }
}

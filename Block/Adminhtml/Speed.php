<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Block\Adminhtml;

use DuoLabs\LeggerioConnector\Model\Clock;
use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\ConsentGate;
use DuoLabs\LeggerioConnector\Model\ConsentSync;
use DuoLabs\LeggerioConnector\Model\ExperimentOrders;
use DuoLabs\LeggerioConnector\Model\WarmupState;
use DuoLabs\LeggerioReports\Model\BenchmarkRepository;
use DuoLabs\LeggerioReports\Model\BenchmarkSync;
use DuoLabs\LeggerioReports\Model\ExperimentReport;
use DuoLabs\LeggerioReports\Model\FieldReport;
use DuoLabs\LeggerioReports\Model\HostFilter;
use DuoLabs\LeggerioReports\Model\MeasurementParser;
use DuoLabs\LeggerioReports\Model\MeasurementRepository;
use DuoLabs\LeggerioReports\Model\MeasurementSync;
use DuoLabs\LeggerioReports\Model\ReportBuilder;
use DuoLabs\LeggerioReports\Model\RumRepository;
use DuoLabs\LeggerioReports\Model\RumSync;
use DuoLabs\LeggerioReports\Model\RegressionGuard;
use DuoLabs\LeggerioReports\Model\SyncState;
use DuoLabs\LeggerioReports\Model\TrendChart;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\UrlInterface;

/**
 * Page Speed report. Since 0.2.0 it leads with "Real visitors" (field data) when there is any, then the lab
 * measurements (summary tiles, score over time, score by page type, page table, each as "original → optimized
 * copy"), the split test ("Experiment") and the competitor benchmark. Filters come from the query string;
 * everything is rendered on the server.
 *
 * 0.7.9: the top of the page follows the designer's mockup: a toolbar, a summary card (score gauge, main content load
 * time, pages tested by score change), the test history, the page results with a score change filter and the queue and
 * schedule line. The sections that were there before follow below it.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessivePublicCount)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class Speed extends Template
{
    /** 0.7.9: "Last 7 days" added for the toolbar of the redesign. */
    public const PERIODS = [7, 14, 30, 90];
    /** Score change groups of the page results filter (0.7.9), in the order of the summary bar. */
    public const CHANGE_GROUPS = ['higher', 'same', 'lower'];
    /** Core Web Vitals shown per page type (TTFB stays in the main table). */
    public const PAGE_TYPE_METRICS = ['lcp', 'inp', 'cls'];
    public const DEFAULT_PERIOD = 14;
    /** "Last 28 days" of real visitors per device (0.7.6), as Chrome's field data (CrUX) reports them. */
    public const FIELD_OVERVIEW_DAYS = 28;
    /** Measurement rounds listed in "Measurement rounds", newest first. */
    public const ROUNDS_SHOWN = 12;
    /** Page views with LCP and with CLS needed for a Core Web Vitals verdict in "Last 28 days by device". */
    public const MIN_VERDICT_VIEWS = 20;

    /**
     * Divisor, decimals and unit of a difference, as the values are shown.
     */
    private const DIFFERENCE_FORMAT = [
        'score' => [1, 0, 'pts'],
        'lcp_ms' => [1000, 1, 's'],
        'tbt_ms' => [1, 0, 'ms'],
        'cls' => [1, 3, ''],
        'bytes' => [1048576, 2, 'MB'],
        'requests' => [1, 0, ''],
    ];

    /**
     * Lab bands (0.7.4): [good up to, poor above] as Lighthouse colours them. The score is the other way round
     * (higher is better): good from 90, poor below 50. Page weight and requests have no band.
     */
    private const LAB_BANDS = [
        'lcp_ms' => [2500, 4000],
        'tbt_ms' => [200, 600],
        'cls' => [0.1, 0.25],
    ];

    /** @var array<string, mixed>|null */
    private ?array $report = null;
    /** @var array<string, mixed>|null Report of the whole period while one round is shown */
    private ?array $periodReport = null;
    /** @var array<int, string>|null */
    private ?array $sources = null;
    /** @var array{rows: array<int, array<string, mixed>>, hidden: int}|null Rows of the shop's hosts, every source */
    private ?array $labRows = null;
    /** @var array<int, string>|null */
    private ?array $hosts = null;
    /** @var array<string, mixed>|null */
    private ?array $field = null;
    /** @var array<string, array<string, mixed>>|null */
    private ?array $fieldByType = null;
    /** @var array<int, array<string, mixed>>|null Rows of the chosen device and period, fetched once */
    private ?array $rumRows = null;
    /** @var array<string, mixed>|null */
    private ?array $experiment = null;
    /** @var array<int, array<string, mixed>>|null ReportBuilder::rounds() of the chosen device, period and lab */
    private ?array $rounds = null;
    /** @var array<string, array<string, mixed>>|null Device => FieldReport::build() of the last 28 days */
    private ?array $fieldOverview = null;

    /**
     * Constructor.
     *
     * @param Context $context
     * @param MeasurementRepository $repository
     * @param ReportBuilder $reportBuilder
     * @param TrendChart $trendChart
     * @param Clock $clock
     * @param RumRepository $rumRepository
     * @param FieldReport $fieldReport
     * @param ExperimentReport $experimentReport
     * @param ExperimentOrders $experimentOrders
     * @param BenchmarkRepository $benchmarkRepository
     * @param SyncState $syncState
     * @param Config $config
     * @param array<string,mixed> $data
     * @param RegressionGuard|null $regressionGuard
     * @param ConsentSync|null $consentSync Connector 0.8.0: when the consent last changed
     * @param HostFilter|null $hostFilter
     * @param ConsentGate|null $consentGate Whether the field data script waits for the visitor's consent
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        Context $context,
        private readonly MeasurementRepository $repository,
        private readonly ReportBuilder $reportBuilder,
        private readonly TrendChart $trendChart,
        private readonly Clock $clock,
        private readonly RumRepository $rumRepository,
        private readonly FieldReport $fieldReport,
        private readonly ExperimentReport $experimentReport,
        private readonly ExperimentOrders $experimentOrders,
        private readonly BenchmarkRepository $benchmarkRepository,
        private readonly SyncState $syncState,
        private readonly Config $config,
        array $data = [],
        private readonly ?RegressionGuard $regressionGuard = null,
        private readonly ?ConsentSync $consentSync = null,
        private readonly ?HostFilter $hostFilter = null,
        private readonly ?ConsentGate $consentGate = null,
        private readonly ?WarmupState $warmupState = null
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Selected device.
     *
     * @return string mobile|desktop
     */
    public function getDevice(): string
    {
        $device = $this->getRequest()->getParam('device');

        return in_array($device, MeasurementParser::DEVICES, true) ? $device : 'mobile';
    }

    /**
     * Lab sources with measurements of the shop's current addresses for the chosen device, period and store view,
     * the one with the most measurements first (a lone fallback pair of the other lab must not become the default
     * view), then the newest. PageSpeed Insights and the service's own Lighthouse score differently, so the report
     * shows one source at a time.
     *
     * @return array<int, string>
     */
    public function getSourceOptions(): array
    {
        if ($this->sources === null) {
            $stats = [];
            foreach ($this->getLabRows()['rows'] as $row) {
                $source = (string)($row['source'] ?? '');
                if (!in_array($source, MeasurementParser::SOURCES, true)) {
                    continue;
                }
                $stats[$source]['n'] = ($stats[$source]['n'] ?? 0) + 1;
                $stats[$source]['latest'] = max($stats[$source]['latest'] ?? '', (string)$row['measured_at']);
            }
            uksort($stats, static fn (string $a, string $b): int => [$stats[$b]['n'], $stats[$b]['latest']]
                <=> [$stats[$a]['n'], $stats[$a]['latest']]);
            $this->sources = array_keys($stats);
        }

        return $this->sources;
    }

    /**
     * Measurements of the selection on the current domain.
     *
     * Measurements of the chosen device, period and store view (every source) whose URL belongs to the shop's
     * current base URLs, and how many were left out as other domains.
     *
     * @return array{rows: array<int, array<string, mixed>>, hidden: int}
     */
    private function getLabRows(): array
    {
        if ($this->labRows === null) {
            $store = $this->getStoreFilter();
            $this->labRows = $this->filter()->filter(
                $this->repository->fetch(
                    $this->getDevice(),
                    $this->clock->now() - $this->getPeriod() * 86400,
                    $store === 0 ? null : $store
                ),
                $this->getShopHosts()
            );
        }

        return $this->labRows;
    }

    /**
     * Hosts of the chosen store view's base URLs (web, secure and unsecure); of every store view for "all".
     *
     * @return array<int, string> Normalized (HostFilter); empty when no base URL is known
     */
    public function getShopHosts(): array
    {
        if ($this->hosts === null) {
            $filter = $this->getStoreFilter();
            $urls = [];
            foreach ($this->_storeManager->getStores() as $store) {
                if ($filter !== 0 && (int)$store->getId() !== $filter) {
                    continue;
                }
                foreach ([false, true] as $secure) {
                    try {
                        $urls[] = $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, $secure);
                    } catch (\Throwable) {
                        continue;
                    }
                }
            }
            $this->hosts = $this->filter()->hostsOf($urls);
        }

        return $this->hosts;
    }

    /**
     * Number of measurements of other domains that are not shown.
     *
     * @return int Measurements of the period left out because their URL is on another domain (an old address)
     */
    public function getHiddenOtherDomains(): int
    {
        return $this->getLabRows()['hidden'];
    }

    /**
     * Rows of the current domain.
     *
     * @return HostFilter
     */
    private function filter(): HostFilter
    {
        return $this->hostFilter ?? new HostFilter();
    }

    /**
     * Source asked in the request.
     *
     * @return string|null The source the admin chose in the report (null = follow the data)
     */
    public function getAskedSource(): ?string
    {
        $asked = $this->getRequest()->getParam('source');

        return is_string($asked) && in_array($asked, $this->getSourceOptions(), true) ? $asked : null;
    }

    /**
     * Selected measurement source.
     *
     * @return string The asked source when it has measurements, else the one with the most measurements
     */
    public function getSource(): string
    {
        return $this->getAskedSource() ?? ($this->getSourceOptions()[0] ?? MeasurementParser::SOURCE_LOCAL);
    }

    /**
     * Selected period in days.
     *
     * @return int Days
     */
    public function getPeriod(): int
    {
        $period = (int)$this->getRequest()->getParam('period');

        return in_array($period, self::PERIODS, true) ? $period : self::DEFAULT_PERIOD;
    }

    /**
     * Selected store.
     *
     * @return int 0 = every store view
     */
    public function getStoreFilter(): int
    {
        $store = (int)$this->getRequest()->getParam('store');

        return isset($this->getStoreOptions()[$store]) ? $store : 0;
    }

    /**
     * Store options for the filter.
     *
     * @return array<int, string> Store id => name
     */
    public function getStoreOptions(): array
    {
        $options = [];
        foreach ($this->_storeManager->getStores() as $store) {
            $options[(int)$store->getId()] = (string)$store->getName();
        }

        return $options;
    }

    /**
     * Lab report of the selection.
     *
     * @return array<string, mixed> ReportBuilder::build()
     */
    public function getReport(): array
    {
        if ($this->report === null) {
            $round = $this->getRound();
            $this->report = $this->reportBuilder->build(array_values(array_filter(
                $this->getSourceRows(),
                static fn (array $row): bool => $round === null || ($row['round_at'] ?? null) === $round
            )));
        }

        return $this->report;
    }

    /**
     * Lab rows of the chosen device, period, store view and lab.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getSourceRows(): array
    {
        $source = $this->getSource();

        return array_values(array_filter(
            $this->getLabRows()['rows'],
            static fn (array $row): bool => ($row['source'] ?? null) === $source
        ));
    }

    /**
     * Measurement rounds of the selection.
     *
     * Measurement rounds of the chosen device, period, store view and lab, newest first (the report of each
     * planned round).
     *
     * Rounds that started before the period are left out (only part of their pages would be in it).
     *
     * @return array<int, array{round: string, pages: int, paired: int, faster: int, compared: int,
     *     score: array{before: float|null, after: float|null}, lcp_ms: array{before: float|null, after: float|null}}>
     */
    public function getRounds(): array
    {
        if ($this->rounds === null) {
            // A round that started before the period would show only its later pages: left out.
            $start = gmdate('Y-m-d H:i:s', $this->clock->now() - $this->getPeriod() * 86400);
            $this->rounds = array_values(array_filter(
                $this->reportBuilder->rounds($this->getSourceRows()),
                static fn (array $round): bool => $round['round'] >= $start
            ));
        }

        return $this->rounds;
    }

    /**
     * Round the report is limited to.
     *
     * The round the report is limited to (request parameter `round`, a stored round start "Y-m-d H:i:s"), when it
     * is one of the rounds of the selection; null = the whole period.
     *
     * @return string|null
     */
    public function getRound(): ?string
    {
        $asked = $this->getRequest()->getParam('round');
        if (!is_string($asked) || $asked === '') {
            return null;
        }
        foreach ($this->getRounds() as $round) {
            if ($round['round'] === $asked) {
                return $asked;
            }
        }

        return null;
    }

    /**
     * Report URL with the current filters, limited to a round (null: the whole period).
     *
     * @param string|null $round
     * @return string
     */
    public function getRoundUrl(?string $round): string
    {
        $query = [
            'store' => $this->getStoreFilter(),
            'device' => $this->getDevice(),
            'period' => $this->getPeriod(),
        ];
        $source = $this->getAskedSource();
        if ($source !== null) {
            $query['source'] = $source;
        }
        if ($round !== null) {
            $query['round'] = $round;
        }

        return $this->getUrl('greenlight_reports/speed', ['_query' => $query]);
    }

    /**
     * Report URL with the current filters and round, limited to a score change group (0.7.9; 'all' = no limit).
     *
     * @param string $group all|higher|same|lower
     * @return string
     */
    public function getChangeUrl(string $group): string
    {
        $query = [
            'store' => $this->getStoreFilter(),
            'device' => $this->getDevice(),
            'period' => $this->getPeriod(),
        ];
        $source = $this->getAskedSource();
        if ($source !== null) {
            $query['source'] = $source;
        }
        $round = $this->getRound();
        if ($round !== null) {
            $query['round'] = $round;
        }
        if (in_array($group, self::CHANGE_GROUPS, true)) {
            $query['change'] = $group;
        }

        return $this->getUrl('greenlight_reports/speed', ['_query' => $query]);
    }

    /**
     * Selected score change group.
     *
     * @return string The score change group the page results are limited to (request parameter `change`), or 'all'
     */
    public function getChangeFilter(): string
    {
        $asked = $this->getRequest()->getParam('change');

        return is_string($asked) && in_array($asked, self::CHANGE_GROUPS, true) ? $asked : 'all';
    }

    /**
     * Score change of the optimized copy.
     *
     * Score change of the optimized copy against the original as both are shown (rounded like Lighthouse): the group
     * of the filter, the points and the percentage of the original's shown score. Null without both scores.
     *
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     * @return array{group: string, points: int, percent: int|null, text: string, trend: string}|null
     */
    public function getScoreChange(?array $before, ?array $after): ?array
    {
        $original = $this->pairValue($before, 'score');
        $copy = $this->pairValue($after, 'score');
        if ($original === null || $copy === null) {
            return null;
        }
        $original = (int)round($original);
        $points = (int)round($copy) - $original;
        if ($points === 0) {
            return ['group' => 'same', 'points' => 0, 'percent' => 0, 'text' => (string)__('No change'),
                'trend' => 'flat'];
        }
        $percent = $original > 0 ? (int)round($points / $original * 100) : null;
        $text = $this->signed((float)$points, 0) . ' ' . (abs($points) === 1 ? __('pt') : __('pts'));
        if ($percent !== null && $percent !== 0) {
            $text .= ' (' . $this->signed((float)$percent, 0) . ' %)';
        }

        return [
            'group' => $points > 0 ? 'higher' : 'lower',
            'points' => $points,
            'percent' => $percent,
            'text' => $text,
            'trend' => $points > 0 ? 'up' : 'down',
        ];
    }

    /**
     * Pages measured as the original and as the copy, each with its score change (0.7.9 page results).
     *
     * @return array<int, array{url: string, type: string, before: array<string, mixed>, after: array<string, mixed>,
     *     change: array{group: string, points: int, percent: int|null, text: string, trend: string}|null}>
     */
    public function getPairedPages(): array
    {
        $pages = [];
        foreach ($this->getReport()['pages'] as $page) {
            if ($page['before'] === null || $page['after'] === null) {
                continue;
            }
            $page['change'] = $this->getScoreChange($page['before'], $page['after']);
            if ($page['change'] === null) {
                // No score on one side: neither higher, lower nor unchanged (keeps the counts and the filter in step).
                continue;
            }
            $pages[] = $page;
        }

        return $pages;
    }

    /**
     * How many paired pages scored higher, the same and lower as the copy (the summary bar and the filter counts).
     *
     * @return array{higher: int, same: int, lower: int}
     */
    public function getChangeCounts(): array
    {
        $counts = array_fill_keys(self::CHANGE_GROUPS, 0);
        foreach ($this->getPairedPages() as $page) {
            if ($page['change'] !== null) {
                $counts[$page['change']['group']]++;
            }
        }

        return $counts;
    }

    /**
     * Segments of the summary bar.
     *
     * Widths of the summary bar segments in percent (SVG attributes, no inline style), only non-empty groups, in
     * CHANGE_GROUPS order, each starting where the previous ended.
     *
     * @return array<int, array{group: string, count: int, x: float, width: float}>
     */
    public function getChangeBar(): array
    {
        $counts = $this->getChangeCounts();
        $total = array_sum($counts);
        $segments = [];
        $x = 0.0;
        foreach ($counts as $group => $count) {
            if ($count === 0 || $total === 0) {
                continue;
            }
            $width = round($count / $total * 100, 2);
            $segments[] = ['group' => $group, 'count' => $count, 'x' => $x, 'width' => $width];
            $x = round($x + $width, 2);
        }

        return $segments;
    }

    /**
     * Medians of every lab metric.
     *
     * Medians of every lab metric for "All metrics" (0.7.9): the summary of the report plus CLS and requests, over the
     * pages measured both ways.
     *
     * @return array<int, array{metric: string, label: string, unit: string, before: string, after: string,
     *     beforeRating: string, afterRating: string,
     *     difference: array{text: string, direction: string, label: string, title: string, trend: string}|null}>
     */
    public function getAllMetrics(): array
    {
        $labels = [
            'score' => [(string)__('Performance score'), ''],
            'lcp_ms' => [(string)__('Main content load time (LCP)'), (string)__('s')],
            'tbt_ms' => [(string)__('Total Blocking Time'), (string)__('ms')],
            'cls' => [(string)__('Layout shift (CLS)'), ''],
            'bytes' => [(string)__('Page weight'), (string)__('MB')],
            'requests' => [(string)__('Requests'), ''],
        ];
        $paired = $this->getPairedPages();
        $result = [];
        foreach ($labels as $metric => [$label, $unit]) {
            $values = ['before' => [], 'after' => []];
            foreach ($paired as $page) {
                foreach (['before', 'after'] as $side) {
                    $value = $this->pairValue($page[$side], $metric);
                    if ($value !== null) {
                        $values[$side][] = $value;
                    }
                }
            }
            $before = $this->reportBuilder->median($values['before']);
            $after = $this->reportBuilder->median($values['after']);
            $result[] = [
                'metric' => $metric,
                'label' => $label,
                'unit' => $unit,
                'before' => $this->formatMetric($before, $metric),
                'after' => $this->formatMetric($after, $metric),
                'beforeRating' => $this->labRating($before, $metric),
                'afterRating' => $this->labRating($after, $metric),
                'difference' => $this->getPairDifference([$metric => $before], [$metric => $after], $metric),
            ];
        }

        return $result;
    }

    /**
     * Main content load time of the summary.
     *
     * "Main content load time" of the summary: the copy's median LCP in seconds and how much faster or slower it is
     * than the original's (shown values). Null without both medians.
     *
     * @return array{after: string, before: string, text: string, direction: string, trend: string}|null
     */
    public function getLoadTime(): ?array
    {
        $summary = $this->getReport()['summary']['lcp_ms'] ?? [];
        $before = $summary['before'] ?? null;
        $after = $summary['after'] ?? null;
        if ($before === null || $after === null) {
            return null;
        }
        $delta = round(round((float)$after / 1000, 1) - round((float)$before / 1000, 1), 1);
        if ($delta == 0.0) {
            $text = (string)__('No change');
            $direction = 'same';
        } else {
            $seconds = number_format(abs($delta), 1, '.', '');
            $text = (string)($delta < 0 ? __('%1 s faster', $seconds) : __('%1 s slower', $seconds));
            $direction = $delta < 0 ? 'better' : 'worse';
        }

        return [
            'after' => $this->formatSeconds((float)$after),
            'before' => $this->formatSeconds((float)$before),
            'text' => $text,
            'direction' => $direction,
            'trend' => $delta == 0.0 ? 'flat' : ($delta > 0 ? 'up' : 'down'),
        ];
    }

    /**
     * Length of the score gauge's arc (0-100 of a circle with pathLength 100).
     *
     * @param float|null $score
     * @return int
     */
    public function getGaugeLength(?float $score): int
    {
        return $this->barWidth($score);
    }

    /**
     * Host and the rest of a page URL, shown apart in the page results ("localhost:8049" + "/gear.html").
     *
     * @param string $url
     * @return array{host: string, path: string}
     */
    public function splitUrl(string $url): array
    {
        if (!preg_match('~^[a-z][a-z0-9+.-]*://([^/?#]+)(.*)$~i', $url, $match)) {
            return ['host' => '', 'path' => $url];
        }

        return ['host' => $match[1], 'path' => $match[2] === '' ? '/' : $match[2]];
    }

    /**
     * "19 pages queued" (and how many wait for their copy) as of the last sync; null when nothing is in line.
     *
     * @return string|null
     */
    public function getQueuedText(): ?string
    {
        $queue = $this->getQueue();
        $queued = (int)($queue['queued'] ?? 0);
        $waiting = (int)($queue['waiting'] ?? 0);
        if ($queued <= 0 && $waiting <= 0) {
            return null;
        }
        $parts = [];
        if ($queued > 0) {
            $parts[] = (string)($queued === 1 ? __('1 page queued') : __('%1 pages queued', $queued));
        }
        if ($waiting > 0) {
            $parts[] = (string)($waiting === 1
                ? __('1 waiting for its optimized copy')
                : __('%1 waiting for their optimized copy', $waiting));
        }

        return implode(', ', $parts);
    }

    /**
     * "Next scheduled test · Dec 21, 2026" from the service's schedule; null without one or with a date already past.
     *
     * @return string|null
     */
    public function getNextScheduleText(): ?string
    {
        $nextAt = $this->syncState->schedule()['nextAt'] ?? null;
        if ($nextAt === null || $nextAt <= $this->clock->now()) {
            return null;
        }

        return (string)__('Next scheduled test · %1', $this->formatShortDate($nextAt));
    }

    /**
     * Short date, such as Dec 14, 2026.
     *
     * @param int $timestamp
     * @return string "Dec 21, 2026" (UTC)
     */
    public function formatShortDate(int $timestamp): string
    {
        return gmdate('M j, Y', $timestamp);
    }

    /**
     * A stored round start "2026-12-14 03:00:00" as "Dec 14, 2026".
     *
     * @param string $round
     * @return string
     */
    public function formatRoundDate(string $round): string
    {
        $time = strtotime($round . ' UTC');

        return $time === false ? $this->formatRound($round) : $this->formatShortDate($time);
    }

    /**
     * Start of a round for people (UTC), e.g. "2026-12-07".
     *
     * @param string $round Stored round_at "Y-m-d H:i:s"
     * @return string
     */
    public function formatRound(string $round): string
    {
        return substr($round, 0, 10);
    }

    /**
     * Real visitors per device.
     *
     * "Last 28 days" of real visitors per device: p75 of LCP, INP and CLS for mobile and desktop side by
     * side, whatever device and period the filters say, like Chrome's own field data (CrUX) reports a site.
     *
     * @return array<string, array{views: int, originalViews: int, hasOriginal: bool, passes: bool|null,
     *     metrics: array<string, array<string, array<string, mixed>>>}> Device => overview; devices without page
     *     views are left out
     */
    public function getFieldOverview(): array
    {
        if ($this->fieldOverview === null) {
            $rows = $this->rumRepository->fetch(
                gmdate('Y-m-d', $this->clock->now() - (self::FIELD_OVERVIEW_DAYS - 1) * 86400)
            );
            $this->fieldOverview = [];
            foreach (MeasurementParser::DEVICES as $device) {
                $report = $this->fieldReport->build(array_values(array_filter(
                    $rows,
                    static fn (array $row): bool => ($row['device'] ?? null) === $device
                )));
                if ($report['views'] <= 0) {
                    continue;
                }
                $metrics = [];
                foreach (self::PAGE_TYPE_METRICS as $metric) {
                    foreach (FieldReport::VARIANTS as $variant) {
                        $data = $report['variants'][$variant]['metrics'][$metric];
                        $metrics[$metric][$variant] = $data + [
                            'text' => $this->formatField($metric, $data['p75'], $data['above']),
                            'rating' => $this->rating($data['p75'], $metric),
                        ];
                    }
                }
                $this->fieldOverview[$device] = [
                    'views' => (int)$report['variants']['optimized']['views'],
                    'originalViews' => (int)$report['variants']['original']['views'],
                    'hasOriginal' => $report['hasOriginal'],
                    'passes' => $this->passesCoreWebVitals($metrics),
                    'metrics' => $metrics,
                ];
            }
        }

        return $this->fieldOverview;
    }

    /**
     * Core Web Vitals assessment of the optimized copies as Google makes it: passed when the 75th percentile of
     * LCP, INP and CLS is good; without INP data (no interactions) on LCP and CLS alone. Null without LCP or CLS, or
     * with fewer than MIN_VERDICT_VIEWS page views of either.
     *
     * @param array<string,array<string,array<string,mixed>>> $metrics
     * @return bool|null
     */
    private function passesCoreWebVitals(array $metrics): ?bool
    {
        $passes = true;
        foreach (self::PAGE_TYPE_METRICS as $metric) {
            $cell = $metrics[$metric]['optimized'];
            if ($cell['p75'] === null) {
                if ($metric === 'inp') {
                    continue;
                }

                return null;
            }
            // A handful of views says nothing about a site; INP is judged once it has data at all.
            if ($metric !== 'inp' && $cell['count'] < self::MIN_VERDICT_VIEWS) {
                return null;
            }
            $passes = $passes && $cell['rating'] === 'good';
        }

        return $passes;
    }

    /**
     * Trend chart coordinates.
     *
     * @return array<string, mixed> TrendChart::layout()
     */
    public function getChart(): array
    {
        return $this->trendChart->layout($this->getPeriodReport()['trend']);
    }

    /**
     * Whether the trend is by day or by round.
     *
     * @return string ReportBuilder::TREND_BY_* of the trend (the whole period)
     */
    public function getTrendBy(): string
    {
        return (string)$this->getPeriodReport()['trendBy'];
    }

    /**
     * The report of the whole period: the trend shows every round of it, also while the rest shows one round.
     *
     * @return array<string, mixed> ReportBuilder::build()
     */
    private function getPeriodReport(): array
    {
        if ($this->getRound() === null) {
            return $this->getReport();
        }
        $this->periodReport ??= $this->reportBuilder->build($this->getSourceRows());

        return $this->periodReport;
    }

    /**
     * SVG polyline points of a series.
     *
     * @param array<int,array{x:float,y:float}> $points
     * @return string
     */
    public function getPolyline(array $points): string
    {
        return $this->trendChart->polyline($points);
    }

    /**
     * Summary tiles in display order. Since 0.7.4 every value carries its own Lighthouse band (good, ni, poor or
     * '' for the weight), not the colour of its series, and the tile carries the difference of the copy
     * (getPairDifference(), the same as in the Pages table) with the direction of the change (up, down, flat).
     *
     * @return array<int, array{label: string, metric: string, before: string, after: string, unit: string,
     *     note: string, beforeRating: string, afterRating: string,
     *     difference: array{text: string, direction: string, label: string, title: string, trend: string}|null}>
     */
    public function getTiles(): array
    {
        $summary = $this->getReport()['summary'];
        $tiles = [
            'score' => [(string)__('Performance score'), '', (string)__('Good is 90 or more')],
            'lcp_ms' => [(string)__('Largest Contentful Paint'), (string)__('s'), (string)__('Good is 2.5 s or less')],
            'tbt_ms' => [(string)__('Total Blocking Time'), (string)__('ms'), (string)__('Good is 200 ms or less')],
            'bytes' => [(string)__('Page weight'), (string)__('MB'), (string)__('Median transfer size')],
        ];
        $result = [];
        foreach ($tiles as $metric => [$label, $unit, $note]) {
            $before = $summary[$metric]['before'] ?? null;
            $after = $summary[$metric]['after'] ?? null;
            $result[] = [
                'label' => $label,
                'metric' => $metric,
                'before' => $this->formatMetric($before === null ? null : (float)$before, $metric),
                'after' => $this->formatMetric($after === null ? null : (float)$after, $metric),
                'unit' => $unit,
                'note' => $note,
                'beforeRating' => $this->labRating($before, $metric),
                'afterRating' => $this->labRating($after, $metric),
                'difference' => $this->getPairDifference([$metric => $before], [$metric => $after], $metric),
            ];
        }

        return $result;
    }

    /**
     * Metric value for display.
     *
     * @param float|null $value
     * @param string $metric score|lcp_ms|tbt_ms|cls|bytes|requests
     * @return string The value as the report shows it
     */
    private function formatMetric(?float $value, string $metric): string
    {
        return match ($metric) {
            'score' => $this->formatScore($value),
            'lcp_ms' => $this->formatSeconds($value),
            'bytes' => $this->formatMegabytes($value),
            'cls' => $this->formatCls($value),
            default => $this->formatWhole($value),
        };
    }

    /**
     * Lighthouse band of a lab value as it is shown (rounded like formatPair()): the score 0–49 poor, 50–89 ni
     * (needs improvement), 90–100 good; LCP, TBT and CLS by LAB_BANDS. Empty without a value or a band.
     *
     * @param mixed $value
     * @param string $metric score|lcp_ms|tbt_ms|cls|bytes|requests
     * @return string good|ni|poor|''
     */
    public function labRating(mixed $value, string $metric): string
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return '';
        }
        $value = (float)$value;
        if ($metric === 'score') {
            $value = round($value);

            return $value >= 90 ? 'good' : ($value >= 50 ? 'ni' : 'poor');
        }
        if (!isset(self::LAB_BANDS[$metric], self::DIFFERENCE_FORMAT[$metric])) {
            return '';
        }
        [$divisor, $decimals] = self::DIFFERENCE_FORMAT[$metric];
        $value = round($value / $divisor, $decimals) * $divisor;
        [$good, $poor] = self::LAB_BANDS[$metric];

        return $value <= $good ? 'good' : ($value <= $poor ? 'ni' : 'poor');
    }

    /**
     * The two values of a Pages cell, each with its band (0.7.4): formatPair() split, so each side can be coloured.
     *
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     * @param string $metric score|lcp_ms|tbt_ms|cls|bytes|requests
     * @return array{before: array{text: string, rating: string}, after: array{text: string, rating: string}}
     */
    public function getPairCells(?array $before, ?array $after, string $metric): array
    {
        $cells = [];
        foreach (['before' => $before, 'after' => $after] as $side => $row) {
            $value = $this->pairValue($row, $metric);
            $cells[$side] = [
                'text' => $metric === 'score' ? $this->formatWhole($value) : $this->formatMetric($value, $metric),
                'rating' => $this->labRating($value, $metric),
            ];
        }

        return $cells;
    }

    // ---- field data, split test, benchmark (0.2.0) ----

    /**
     * First day (UTC) of the chosen period.
     *
     * @return string
     */
    public function getSinceDay(): string
    {
        return gmdate('Y-m-d', $this->clock->now() - ($this->getPeriod() - 1) * 86400);
    }

    /**
     * Field data report.
     *
     * @return array<string, mixed> FieldReport::build() for the chosen device and period
     */
    public function getField(): array
    {
        if ($this->field === null) {
            $this->field = $this->fieldReport->build($this->getRumRows());
        }

        return $this->field;
    }

    /**
     * Rows of the By page type table.
     *
     * Rows of the "By page type" table: p75 of LCP, INP and CLS per page type, for the copy and (when the original
     * has field data) the original.
     *
     * @return array<int, array{type: string, label: string, views: int, originalViews: int,
     *     cells: array<string, array<string, mixed>>}>
     */
    public function getFieldPageTypeRows(): array
    {
        if ($this->fieldByType === null) {
            $this->fieldByType = $this->fieldReport->byPageType($this->getRumRows());
        }
        $labels = [
            'home' => __('Home page'),
            'category' => __('Category pages'),
            'product' => __('Product pages'),
            'cms' => __('Content pages'),
            'other' => __('Other pages'),
        ];
        $rows = [];
        foreach ($this->fieldByType as $type => $report) {
            $cells = [];
            foreach (self::PAGE_TYPE_METRICS as $metric) {
                foreach (FieldReport::VARIANTS as $variant) {
                    $data = $report['variants'][$variant]['metrics'][$metric];
                    $cells[$metric][$variant] = $data + [
                        'text' => $this->formatField($metric, $data['p75'], $data['above']),
                    ];
                }
            }
            $rows[] = [
                'type' => (string)$type,
                'label' => (string)($labels[$type] ?? $type),
                'views' => (int)$report['variants']['optimized']['views'],
                'originalViews' => (int)$report['variants']['original']['views'],
                'cells' => $cells,
            ];
        }

        return $rows;
    }

    /**
     * Why "Real visitors" is empty, when it is: null when there is field data or the plan lacks it (said elsewhere).
     *
     * @return string|null off (switched off here) | inactive (connector off or not connected, nothing is collected) |
     *     rum_off (the service does not collect yet) | not_synced (no successful pull yet) | sync_error (the last pull
     *     failed) | waiting (pulled, no page views in the period)
     */
    public function getFieldEmptyReason(): ?string
    {
        $status = $this->getSyncStatus(SyncState::RUM);
        if ($this->hasFieldData() || $status === SyncState::PLAN_REQUIRED) {
            return null;
        }
        if (!$this->config->isRumEnabled()) {
            return 'off';
        }
        if (!$this->config->isRumActive()) {
            return 'inactive';
        }

        return match (true) {
            $status === SyncState::UNSUPPORTED => 'rum_off',
            $status !== SyncState::OK => 'not_synced',
            ($this->syncState->lastError(SyncState::RUM) ?? 0) > ($this->syncState->get(SyncState::RUM)['at'] ?? 0)
                => 'sync_error',
            default => 'waiting',
        };
    }

    /**
     * The field data script waits for the visitor's consent (DuoLabs_CookieConsent with its Leggerio integration).
     *
     * @return bool
     */
    public function isFieldConsentGated(): bool
    {
        try {
            return $this->consentGate?->category() !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the field data script waits for the shop's consent banner.
     *
     * The field data script waits for the consent event of the shop's own banner (Connector 0.8.4, "Field Data Only
     * After Analytics Consent" without DuoLabs_CookieConsent gating it): nothing is measured until the banner sends it.
     *
     * @return bool
     */
    public function isFieldWaitingForBanner(): bool
    {
        return !$this->isFieldConsentGated() && $this->config->isRumWaitForConsent();
    }

    /**
     * Field data rows of the selection.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getRumRows(): array
    {
        if ($this->rumRows === null) {
            $this->rumRows = $this->rumRepository->fetch($this->getSinceDay(), $this->getDevice());
        }

        return $this->rumRows;
    }

    /**
     * Whether there is field data.
     *
     * @return bool
     */
    public function hasFieldData(): bool
    {
        return $this->getField()['views'] > 0;
    }

    /**
     * Rows of the "Real visitors" table: one per metric with the original and the copy.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFieldRows(): array
    {
        $labels = [
            'lcp' => __('Largest Contentful Paint'),
            'inp' => __('Interaction to Next Paint'),
            'cls' => __('Cumulative Layout Shift'),
            'ttfb' => __('Time to First Byte'),
        ];
        $notes = [
            'lcp' => __('Good up to 2.5 s, poor above 4 s'),
            'inp' => __('Good up to 200 ms, poor above 500 ms'),
            'cls' => __('Good up to 0.1, poor above 0.25'),
            'ttfb' => __('Good up to 0.8 s, poor above 1.8 s'),
        ];
        $rows = [];
        foreach (FieldReport::METRICS as $metric) {
            $row = ['metric' => $metric, 'label' => (string)$labels[$metric], 'note' => (string)$notes[$metric]];
            foreach (FieldReport::VARIANTS as $variant) {
                $data = $this->getField()['variants'][$variant]['metrics'][$metric];
                $row[$variant] = $data + ['text' => $this->formatField($metric, $data['p75'], $data['above'])];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Readable p75 value.
     *
     * The p75 for people: seconds for LCP / TTFB, milliseconds for INP, unitless CLS; "> x" for the open last bucket.
     *
     * @param string $metric
     * @param float|null $value
     * @param bool $above
     * @return string
     */
    public function formatField(string $metric, ?float $value, bool $above = false): string
    {
        if ($value === null) {
            return (string)__('no data');
        }
        $text = match ($metric) {
            'lcp', 'ttfb' => number_format($value / 1000, 2, '.', '') . ' ' . __('s'),
            'inp' => (string)(int)round($value) . ' ' . __('ms'),
            default => rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.'),
        };

        return ($above ? '> ' : '≤ ') . $text;
    }

    /**
     * Percentage for display.
     *
     * @param float|null $share 0..1
     * @param int $decimals
     * @return string
     */
    public function formatPercent(?float $share, int $decimals = 0): string
    {
        return $share === null ? '—' : number_format($share * 100, $decimals, '.', '') . ' %';
    }

    /**
     * Status of the last sync of a source (SyncState::OK, UNSUPPORTED, PLAN_REQUIRED, ERROR) or null.
     *
     * @param string $source SyncState::MEASUREMENTS|RUM|BENCHMARK
     * @return string|null
     */
    public function getSyncStatus(string $source): ?string
    {
        return $this->syncState->get($source)['status'];
    }

    /**
     * Why lab measurements are missing, as the service said ("unmeasurable"); null otherwise.
     *
     * @return string|null
     */
    public function getMeasurementNote(): ?string
    {
        $note = $this->syncState->get(SyncState::MEASUREMENTS)['note'];

        return $note === MeasurementSync::NOTE_CONSENT_OFF ? null : $note;
    }

    /**
     * What went wrong in the service's latest measurement round, shown whether or not older
     * measurements exist: the reason of a failed round and its next attempt, or how many pages of a partial round
     * were not measured. Null for a running or finished round, without one, and for an "unmeasurable" failure while
     * the report already shows the service's own note on it (one message, not two). Also null while lab measurements
     * are switched off and for a round that started more than SyncState::ROUND_MAX_AGE_DAYS days ago.
     *
     * @param bool $measurementNoteShown The "cannot measure this site" note of the empty report is on the page
     * @return string|null
     */
    public function getLastRoundNotice(bool $measurementNoteShown = false): ?string
    {
        // Next to "Lab measurements are switched off" a round result is beside the point.
        if ($this->isMeasureConsentOff()) {
            return null;
        }
        $round = $this->syncState->lastRound();
        if ($round === null || ($round['state'] !== 'failed' && $round['state'] !== 'partial')) {
            return null;
        }
        // A round stored long ago (the sync stopped working) is not news any more.
        if ($round['startedAt'] < $this->clock->now() - SyncState::ROUND_MAX_AGE_DAYS * 86400) {
            return null;
        }
        $reason = $round['reason'] ?? 'failed';
        if ($round['state'] === 'failed') {
            if ($reason === 'unmeasurable' && $measurementNoteShown) {
                return null;
            }
            $text = (string)match ($reason) {
                'quota' => __('The last measurement round did not finish: the PageSpeed Insights quota was used up.'),
                'site_unavailable' => __(
                    'The last measurement round did not finish: your site did not respond or returned a server error.'
                ),
                'not_served' => __(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
                    'The last measurement round did not finish: the optimized pages were not served yet (cache was rebuilding).'
                ),
                'refused' => __(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
                    'The last measurement round did not finish: the original pages redirect or are closed to visitors (e.g. maintenance mode).'
                ),
                'unmeasurable' => __(
                    'The service cannot measure this site: it is not reachable for the measuring service.'
                ),
                'cdn_blocked' => __(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
                    "The last measurement round did not finish: the shop's CDN (e.g. Cloudflare) blocks the measuring service and PageSpeed Insights could not measure the pages."
                ),
                default => __('The last measurement round did not finish because of a measurement error.'),
            };
            $next = $round['nextAttemptAt'];
            if ($next !== null) {
                $text .= ' ' . __(
                    'Next attempt: %1.',
                    $next <= $this->clock->now() ? __('soon') : $this->formatUtc($next)
                );
            }

            return $text;
        }
        $label = (string)match ($reason) {
            'quota' => __('PageSpeed Insights quota used up'),
            'site_unavailable' => __('the site did not respond or returned a server error'),
            'not_served' => __('optimized pages not served yet'),
            'refused' => __('original pages redirect or are closed to visitors'),
            'unmeasurable' => __('the site is not reachable for the measuring service'),
            'cdn_blocked' => __("the shop's CDN blocks the measuring service"),
            default => __('measurement error'),
        };
        $text = (string)($round['failed'] === 1
            ? __('1 of %1 pages was not measured in the last round (%2).', $round['pages'], $label)
            : __(
                '%1 of %2 pages were not measured in the last round (%3).',
                $round['failed'],
                $round['pages'],
                $label
            ));
        $nextAt = $this->syncState->schedule()['nextAt'] ?? null;
        if ($nextAt !== null) {
            $text .= ' ' . ($nextAt <= $this->clock->now()
                ? __('They will be measured again in the next round.')
                : __('They will be measured again in the next round on %1.', $this->formatUtc($nextAt)));
        }

        return $text;
    }

    /**
     * First measurement of a new site that could not run (0.9.1, firstLook of GET /measurements).
     *
     * @return string|null
     */
    public function getFirstLookNotice(): ?string
    {
        if ($this->isMeasureConsentOff()) {
            return null;
        }
        $firstLook = $this->syncState->firstLook();
        if ($firstLook === null || $firstLook['done'] || $firstLook['reason'] !== 'cdn_blocked') {
            return null;
        }

        return (string)__(
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
            "The first measurement of your site could not run: the shop's CDN (e.g. Cloudflare) blocks the measuring service, and PageSpeed Insights could not measure the pages either. The optimized pages are served all the same."
        );
    }

    /**
     * Heading of the pages tile (0.9.1): pages with a copy, pages measured and the next round ("coverage" of the
     * service);
     * the number of tested pages with an older service.
     *
     * @param int $paired Pages with an original and a test measurement in the report
     * @return string
     */
    public function getPagesHeading(int $paired): string
    {
        $coverage = $this->syncState->coverage();
        if ($coverage === null) {
            return (string)($paired === 1 ? __('1 page tested') : __('%1 pages tested', $paired));
        }
        $text = (string)($coverage['withCopy'] === 1
            ? __('1 page with a copy, %1 measured', $coverage['measured'])
            : __('%1 pages with a copy, %2 measured', $coverage['withCopy'], $coverage['measured']));
        $next = $coverage['nextRoundAt'];
        if ($next !== null) {
            $text .= ', ' . ($next <= $this->clock->now()
                ? __('next measurement soon')
                : __('next measurement %1', $this->formatUtc($next)));
        }

        return $text;
    }

    /**
     * Progress of the running warm-up with an estimate of the time left (0.9.1); null when none runs.
     *
     * @return string|null
     */
    public function getWarmupProgress(): ?string
    {
        $state = $this->warmupState?->get();
        if ($state === null || !$state['active'] || $state['total'] <= 0) {
            return null;
        }
        $perMinute = max(1, $this->config->getWarmupPagesPerMinute());
        $left = (int)ceil(max(0, $state['total'] - $state['done']) / $perMinute);

        return (string)($left <= 1
            ? __('Optimizing pages: %1 of %2 requested, less than a minute left.', $state['done'], $state['total'])
            : __(
                'Optimizing pages: %1 of %2 requested, about %3 min left.',
                $state['done'],
                $state['total'],
                $left
            ));
    }

    /**
     * The first full measurement round waits for copies of every main page type (0.9.1, coverage.fullRound).
     *
     * @return string|null
     */
    public function getFullRoundNotice(): ?string
    {
        if ($this->isMeasureConsentOff() || ($this->syncState->coverage()['fullRound'] ?? null) !== 'waiting_copies') {
            return null;
        }

        return (string)__(
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
            'The first full measurement starts as soon as the home page, a category, a product and a CMS page have their optimized copies.'
        );
    }

    /**
     * Links of a page row (0.9.1): PageSpeed Insights for the page and the page's optimized copy for one view
     * (Connector 0.9.1 "?__gl_copy=1", see CopyLinkPlugin). Null for an address that is not http(s).
     *
     * @param string $url
     * @return array{pagespeed: string, copy: string}|null
     */
    public function getPageLinks(string $url): ?array
    {
        $url = explode('#', $url, 2)[0];
        if (preg_match('~^https?://[^/?#\s]+~i', $url) !== 1 || preg_match('/[\s\x00-\x1f]/', $url) === 1) {
            return null;
        }

        return [
            'pagespeed' => 'https://pagespeed.web.dev/analysis?url=' . rawurlencode($url),
            'copy' => $url . (str_contains($url, '?') ? '&' : '?') . '__gl_copy=1',
        ];
    }

    /**
     * Notice when this browser sees original pages in the shop (0.9.1): it is in the holdout group of the running
     * split test, or it has one of the off cookies. Only visible when the admin runs on the shop's host (the cookies
     * are the shop's).
     *
     * @return string|null
     */
    public function getHoldoutNotice(): ?string
    {
        $request = $this->getRequest();
        if (!method_exists($request, 'getCookie')) {
            return null;
        }
        foreach ($this->config->getOffCookies() as $name) {
            if ($request->getCookie($name, null) !== null) {
                return (string)__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
                    'Your browser has the cookie "%1" (Original Page for Requests with Cookies), so the shop shows it the original pages. Use a private window to see the optimized copies.',
                    $name
                );
            }
        }
        if ($this->config->isExperimentEnabled() && $request->getCookie('gl_exp', null) === 'h') {
            return (string)__(
                // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
                'Your browser is in the control group of the split test and sees the original pages. "Open copy" next to a page shows its optimized copy without changing the group; to leave the group, delete the cookie gl_exp of the shop.'
            );
        }

        return null;
    }

    /**
     * The client consents to lab measurements here (Connector 0.8.0, greenlight/field/measure_enabled).
     *
     * @return bool
     */
    public function isMeasureEnabled(): bool
    {
        return $this->config->isMeasureEnabled();
    }

    /**
     * Lab measurements are switched off: in this shop's settings, or the service said so at the last measurement
     * sync (switched off in the Leggerio panel and not synced here yet). That note no longer counts when this shop has
     * them on and its consent changed after the note was recorded (switched on since; the next sync clears it).
     *
     * @return bool
     */
    public function isMeasureConsentOff(): bool
    {
        if (!$this->isMeasureEnabled()) {
            return true;
        }
        $state = $this->syncState->get(SyncState::MEASUREMENTS);
        if ($state['note'] !== MeasurementSync::NOTE_CONSENT_OFF) {
            return false;
        }
        try {
            $changed = $this->consentSync?->state()['at'];
        } catch (\Throwable) {
            $changed = null;
        }
        $changedAt = is_string($changed) ? strtotime($changed) : false;

        return $changedAt === false || $state['at'] === null || $changedAt <= (int)$state['at'];
    }

    /**
     * Whether the split test report is enabled.
     *
     * @return bool
     */
    public function isExperimentEnabled(): bool
    {
        return $this->config->isExperimentEnabled();
    }

    /**
     * Split test report.
     *
     * @return array<string, mixed> ExperimentReport::build() for the whole split test so far (0.7.7: all field data
     *     kept, RumSync::RETENTION_DAYS, not the period filter, so orders add up and the days run to today), all
     *     devices, all store views
     */
    public function getExperiment(): array
    {
        if ($this->experiment === null) {
            $now = $this->clock->now();
            $since = gmdate('Y-m-d', $now - (RumSync::RETENTION_DAYS - 1) * 86400);
            $this->experiment = $this->experimentReport->build(
                $this->rumRepository->fetch($since),
                $this->experimentOrders->totals($since),
                $this->getSyncStatus(SyncState::RUM) === SyncState::PLAN_REQUIRED,
                // Days run to today only while the split test runs; switched off, they stop at its last day.
                $this->isExperimentEnabled() ? gmdate('Y-m-d', $now) : null
            );
        }

        return $this->experiment;
    }

    /**
     * Amount in the base currency.
     *
     * @param float|null $amount
     * @return string Amount in the base currency of the default store view
     */
    public function formatMoney(?float $amount): string
    {
        if ($amount === null) {
            return '—';
        }
        try {
            $code = (string)$this->_storeManager->getStore()->getBaseCurrencyCode();
        } catch (\Throwable) {
            $code = '';
        }

        return trim(number_format($amount, 2, '.', ' ') . ' ' . $code);
    }

    /**
     * Competitor benchmark rows of the chosen device: origins with an LCP by p75 LCP (fastest first), then the others
     * (no data in Chrome, not collected yet, request failed) in the service's order, the shop first. Each row gets
     * "state": ok|no_data|pending|error (rows stored before 0.7.2 have no status: no metric at all = no_data).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getBenchmark(): array
    {
        $ranked = [];
        $rest = [];
        foreach ($this->benchmarkRepository->fetch($this->getDevice()) as $row) {
            $row['state'] = $this->benchmarkState($row);
            if ($row['state'] === BenchmarkSync::STATUS_OK && $row['lcp_ms'] !== null && $row['lcp_ms'] !== '') {
                $ranked[] = $row;
            } else {
                $rest[] = $row;
            }
        }
        usort($ranked, static fn (array $a, array $b): int
            => [(int)$a['lcp_ms'], (string)$a['origin']] <=> [(int)$b['lcp_ms'], (string)$b['origin']]);

        return array_merge($ranked, $rest);
    }

    /**
     * State of the competitor benchmark.
     *
     * @param array<string,mixed> $row
     * @return string ok|no_data|pending|error
     */
    private function benchmarkState(array $row): string
    {
        $status = $row['status'] ?? null;
        if (in_array($status, [
            BenchmarkSync::STATUS_OK,
            BenchmarkSync::STATUS_NO_DATA,
            BenchmarkSync::STATUS_PENDING,
            BenchmarkSync::STATUS_ERROR,
        ], true)) {
            return $status;
        }
        foreach (['lcp_ms', 'inp_ms', 'cls'] as $column) {
            if (($row[$column] ?? null) !== null && $row[$column] !== '') {
                return BenchmarkSync::STATUS_OK;
            }
        }

        return BenchmarkSync::STATUS_NO_DATA;
    }

    /**
     * Why a benchmark row has no metrics, shown in their place; null for a row with metrics.
     *
     * @param array<string,mixed> $row A row of getBenchmark()
     * @return string|null
     */
    public function getBenchmarkGap(array $row): ?string
    {
        return match ($row['state'] ?? null) {
            BenchmarkSync::STATUS_NO_DATA => (string)__('Not enough Chrome data for this site'),
            BenchmarkSync::STATUS_PENDING => (string)__('not collected yet'),
            BenchmarkSync::STATUS_ERROR => $this->getBenchmarkRetry($row) ?? (string)__('not collected yet'),
            default => null,
        };
    }

    /**
     * Next try of a failed benchmark pair.
     *
     * "next try 2026-12-11 13:00 UTC" ("next try soon" once past) when the last request for this pair failed (also
     * for a record that keeps its older metrics or its "no data"); null otherwise.
     *
     * @param array<string,mixed> $row
     * @return string|null
     */
    public function getBenchmarkRetry(array $row): ?string
    {
        $retry = $row['retry_at'] ?? null;
        if (empty($row['error']) || !is_string($retry) || $retry === '') {
            return null;
        }
        $time = strtotime($retry . ' UTC');
        if ($time === false) {
            return null;
        }

        // A time already past reads as a missed promise: the service tries on its next run.
        return $time <= $this->clock->now()
            ? (string)__('next try soon')
            : (string)__('next try %1', $this->formatUtc($time));
    }

    /**
     * Next competitor benchmark update.
     *
     * "Next update 2027-01-10 03:00 UTC" ("Next update soon" once past): when the service next asks Chrome UX Report;
     * null when it said none.
     *
     * @return string|null
     */
    public function getBenchmarkNextText(): ?string
    {
        $nextAt = $this->syncState->benchmarkNextAt();

        if ($nextAt === null) {
            return null;
        }

        return $nextAt <= $this->clock->now()
            ? (string)__('Next update soon')
            : (string)__('Next update %1', $this->formatUtc($nextAt));
    }

    /**
     * The service answered 404 benchmark_off (it has no Chrome UX Report key yet).
     *
     * @return bool
     */
    public function isBenchmarkOff(): bool
    {
        $state = $this->syncState->get(SyncState::BENCHMARK);

        return $state['status'] === SyncState::UNSUPPORTED && $state['note'] === BenchmarkSync::NOTE_OFF;
    }

    /**
     * Benchmark value for display.
     *
     * @param mixed $value
     * @param string $metric lcp|inp|cls
     * @return string
     */
    public function formatBenchmark(mixed $value, string $metric): string
    {
        if ($value === null || $value === '') {
            return (string)__('no data');
        }

        return match ($metric) {
            'lcp' => number_format((float)$value / 1000, 2, '.', '') . ' ' . __('s'),
            'inp' => (string)(int)$value . ' ' . __('ms'),
            default => rtrim(rtrim(number_format((float)$value, 3, '.', ''), '0'), '.'),
        };
    }

    /**
     * Core Web Vitals class of a value: good, ni (needs improvement) or poor; empty without a value.
     *
     * @param mixed $value
     * @param string $metric
     * @return string
     */
    public function rating(mixed $value, string $metric): string
    {
        if ($value === null || $value === '' || !isset(FieldReport::THRESHOLDS[$metric])) {
            return '';
        }
        [$good, $poor] = FieldReport::THRESHOLDS[$metric];

        return (float)$value <= $good ? 'good' : ((float)$value <= $poor ? 'ni' : 'poor');
    }

    /**
     * Label of a page type.
     *
     * @param string $type
     * @return string
     */
    public function getTypeLabel(string $type): string
    {
        $labels = [
            'home' => __('Home'),
            'category' => __('Category'),
            'product' => __('Product'),
            'cms' => __('CMS page'),
            'other' => __('Other'),
        ];

        return (string)($labels[$type] ?? $labels['other']);
    }

    /**
     * Value of a pair cell for display.
     *
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     * @param string $metric score|lcp_ms|tbt_ms|cls|bytes|requests
     * @return string "66 → 92"
     */
    public function formatPair(?array $before, ?array $after, string $metric): string
    {
        $format = match ($metric) {
            'lcp_ms' => $this->formatSeconds(...),
            'bytes' => $this->formatMegabytes(...),
            'cls' => $this->formatCls(...),
            default => $this->formatWhole(...),
        };

        return $format($this->pairValue($before, $metric)) . ' → ' . $format($this->pairValue($after, $metric));
    }

    /**
     * Difference of the optimized copy against the original, in the units and precision of formatPair(): the
     * difference of the two shown values, so "66 → 92" reads "+26". The percentage is of the original's raw value
     * (not for the score, which already is out of 100). Null without one of the two values.
     *
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     * @param string $metric score|lcp_ms|tbt_ms|cls|bytes|requests
     * @return array{text: string, direction: string, label: string, title: string, trend: string}|null
     *     direction better|worse|same; trend up|down|flat: where the value went (the arrow, since 0.7.4)
     */
    public function getPairDifference(?array $before, ?array $after, string $metric): ?array
    {
        $original = $this->pairValue($before, $metric);
        $copy = $this->pairValue($after, $metric);
        if ($original === null || $copy === null || !isset(self::DIFFERENCE_FORMAT[$metric])) {
            return null;
        }
        [$divisor, $decimals, $unit] = self::DIFFERENCE_FORMAT[$metric];
        $delta = round(round($copy / $divisor, $decimals) - round($original / $divisor, $decimals), $decimals);
        if ($delta == 0.0) {
            return [
                'text' => '±0' . ($metric === 'score' ? ' ' . __('pts') : ''),
                'direction' => 'same',
                'label' => (string)__('no change'),
                'title' => $this->differenceTitle(
                    (string)__('The optimized copy is the same as the original'),
                    $metric
                ),
                'trend' => 'flat',
            ];
        }
        $unitText = match ($unit) {
            's' => ' ' . __('s'),
            'ms' => ' ' . __('ms'),
            'MB' => ' ' . __('MB'),
            'pts' => ' ' . __('pts'),
            default => '',
        };
        $text = $this->signed($delta, $decimals) . $unitText;
        if ($metric !== 'score' && $original > 0) {
            $percent = (int)round(($copy - $original) / $original * 100);
            if ($percent !== 0) {
                $text .= ' (' . $this->signed((float)$percent, 0) . ' %)';
            }
        }
        $better = $metric === 'score' ? $delta > 0 : $delta < 0;

        return [
            'text' => $text,
            'direction' => $better ? 'better' : 'worse',
            'label' => (string)($better ? __('better') : __('worse')),
            'title' => $this->differenceTitle((string)($better
                ? __('The optimized copy is better than the original')
                : __('The optimized copy is worse than the original')), $metric),
            'trend' => $delta > 0 ? 'up' : 'down',
        ];
    }

    /**
     * Title of a difference badge.
     *
     * @param string $title
     * @param string $metric
     * @return string The score's difference is in Lighthouse points, not a percentage (0.7.4): the title says so
     */
    private function differenceTitle(string $title, string $metric): string
    {
        return $metric === 'score' ? $title . ' (' . __('change in Lighthouse points') . ')' : $title;
    }

    /**
     * Number with its sign.
     *
     * @param float $value
     * @param int $decimals
     * @return string "+26", "−3.2" (real minus sign)
     */
    private function signed(float $value, int $decimals): string
    {
        return ($value < 0 ? '−' : '+') . number_format(abs($value), $decimals, '.', '');
    }

    /**
     * Value of a metric in a pair.
     *
     * @param array<string,mixed>|null $row
     * @param string $metric
     * @return float|null
     */
    private function pairValue(?array $row, string $metric): ?float
    {
        return isset($row[$metric]) && $row[$metric] !== '' && is_numeric($row[$metric])
            ? (float)$row[$metric]
            : null;
    }

    /**
     * CLS value for display.
     *
     * @param float|null $cls
     * @return string CLS is unitless: three decimals, "0.120"
     */
    public function formatCls(?float $cls): string
    {
        return $cls === null ? '—' : number_format($cls, 3, '.', '');
    }

    /**
     * Performance score for display.
     *
     * @param float|null $score
     * @return string
     */
    public function formatScore(?float $score): string
    {
        // Rounded like Lighthouse and the pages table (0.7.4; it was rounded down, so 89.6 read 89 on a tile, 90 in
        // the table).
        return $score === null ? '—' : (string)(int)round($score);
    }

    /**
     * Whole number for display.
     *
     * @param float|null $value
     * @return string
     */
    public function formatWhole(?float $value): string
    {
        return $value === null ? '—' : (string)(int)round($value);
    }

    /**
     * Seconds for display.
     *
     * @param float|null $milliseconds
     * @return string
     */
    public function formatSeconds(?float $milliseconds): string
    {
        return $milliseconds === null ? '—' : number_format($milliseconds / 1000, 1, '.', '');
    }

    /**
     * Megabytes for display.
     *
     * @param float|null $bytes
     * @return string
     */
    public function formatMegabytes(?float $bytes): string
    {
        return $bytes === null ? '—' : number_format($bytes / 1048576, 2, '.', '');
    }

    /**
     * Bar width in percent.
     *
     * @param float|null $score
     * @return int Bar width in percent
     */
    public function barWidth(?float $score): int
    {
        return $score === null ? 0 : (int)max(0, min(100, round($score)));
    }

    /**
     * URL of the filter form.
     *
     * @return string
     */
    public function getFilterUrl(): string
    {
        return $this->getUrl('greenlight_reports/speed');
    }

    /**
     * URL of the Measure again action.
     *
     * @return string
     */
    public function getMeasureUrl(): string
    {
        return $this->getUrl('greenlight_reports/speed/measure');
    }

    /**
     * Copies withdrawn because they measured slower than the original, newest first.
     *
     * A withdrawal is shown only while the page has no later measurement of its copy on this device and lab
     * (0.8.1): once the new copy was measured, the old "68 → 52" no longer says anything about the page. Nothing
     * is deleted; the stored withdrawals stay as they are.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getWithdrawn(): array
    {
        // Same addresses, lab and device as the report: a withdrawal of an old domain says nothing about the shop
        // now. Withdrawals made before 0.7.0 carry no source; they were all compared by the service's Lighthouse.
        $source = $this->getSource();
        $device = $this->getDevice();
        $entries = array_filter(
            $this->regressionGuard?->recent() ?? [],
            static fn (array $w): bool => ($w['device'] ?? null) === $device
                && ($w['source'] ?? MeasurementParser::SOURCE_LOCAL) === $source
        );
        $entries = $this->filter()->filter(array_values($entries), $this->getShopHosts())['rows'];
        if ($entries === []) {
            return [];
        }
        $times = array_map(static fn (array $w): string => self::withdrawnMeasuredAt($w), $entries);
        $urls = array_map(static fn (array $w): string => (string)($w['url'] ?? ''), $entries);
        $latest = $this->repository->latestCopyMeasuredAt($device, $source, $urls, min($times));

        return self::withoutLaterCopies($entries, $latest);
    }

    /**
     * Withdrawals whose page has no measurement of its copy after the withdrawn one.
     *
     * @param array<int, array<string, mixed>> $entries Withdrawals of one device and lab
     * @param array<string, string> $latest URL => newest measured_at of its copy (UTC "Y-m-d H:i:s")
     * @return array<int, array<string, mixed>> In the given order
     */
    public static function withoutLaterCopies(array $entries, array $latest): array
    {
        return array_values(array_filter(
            $entries,
            static function (array $w) use ($latest): bool {
                $newest = $latest[(string)($w['url'] ?? '')] ?? null;

                return $newest === null || $newest <= self::withdrawnMeasuredAt($w);
            }
        ));
    }

    /**
     * Time the withdrawn copy was measured (UTC "Y-m-d H:i:s").
     *
     * The measurement's own time; the time of the withdrawal for an entry that has none.
     *
     * @param array<string, mixed> $withdrawal
     * @return string
     */
    private static function withdrawnMeasuredAt(array $withdrawal): string
    {
        $at = $withdrawal['measured_at'] ?? null;
        if (is_string($at) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at)) {
            return $at;
        }

        return gmdate('Y-m-d H:i:s', is_numeric($withdrawal['at'] ?? null) ? (int)$withdrawal['at'] : 0);
    }

    /**
     * Measurement schedule for the report header.
     *
     * The service's measurement schedule for the report header, e.g. "Measured once a month (plan Start). Next
     * measurement: 2027-01-05 03:00 UTC." Null when the service sent none: the module does not decide it.
     *
     * @param bool $withNext Add the next measurement (0.7.9: the footer shows it apart)
     * @return string|null
     */
    public function getScheduleText(bool $withNext = true): ?string
    {
        $schedule = $this->syncState->schedule();
        if ($schedule === null) {
            return null;
        }
        $days = $schedule['everyDays'];
        $plan = $schedule['plan'] === null ? null : $this->getPlanLabel($schedule['plan']);
        if ($days >= 28 && $days <= 31) {
            $text = $plan === null ? __('Measured once a month.') : __('Measured once a month (plan %1).', $plan);
        } elseif ($days === 7) {
            $text = $plan === null ? __('Measured once a week.') : __('Measured once a week (plan %1).', $plan);
        } elseif ($days === 1) {
            $text = $plan === null ? __('Measured every day.') : __('Measured every day (plan %1).', $plan);
        } else {
            $text = $plan === null
                ? __('Measured every %1 days.', $days)
                : __('Measured every %1 days (plan %2).', $days, $plan);
        }
        $text = (string)$text;
        // A date in the past (the service has not started the round yet) would read as a missed promise: left out.
        if ($withNext && $schedule['nextAt'] !== null && $schedule['nextAt'] > $this->clock->now()) {
            $text .= ' ' . __('Next measurement: %1.', $this->formatUtc($schedule['nextAt']));
        }

        return $text;
    }

    /**
     * Label of the plan.
     *
     * @param string $plan Plan code of the service
     * @return string
     */
    public function getPlanLabel(string $plan): string
    {
        $labels = ['start' => __('Start'), 'growth' => __('Growth'), 'scale' => __('Scale')];

        return isset($labels[$plan]) ? (string)$labels[$plan] : ucfirst(str_replace('_', ' ', $plan));
    }

    /**
     * What the service still has to measure, as of the last sync.
     *
     * @return array{queued: int|null, waiting: int|null, at: int|null}
     */
    public function getQueue(): array
    {
        return $this->syncState->queue();
    }

    /**
     * UTC date and time for display.
     *
     * @param int|null $timestamp
     * @return string
     */
    public function formatUtc(?int $timestamp): string
    {
        return $timestamp === null ? '' : gmdate('Y-m-d H:i', $timestamp) . ' UTC';
    }

    /**
     * Whether the admin user may start a measurement.
     *
     * @return bool
     */
    public function canMeasure(): bool
    {
        return $this->_authorization->isAllowed('DuoLabs_LeggerioReports::measure');
    }
}

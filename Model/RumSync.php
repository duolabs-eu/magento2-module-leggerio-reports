<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Clock;
use Psr\Log\LoggerInterface;

/**
 * Copies field data rows (GET /__gl/api/rum) into greenlight_report_rum, once an hour.
 *
 * Each sync asks from the day before the newest stored day: the service's rows of today (and of yesterday until
 * its last write) still grow, and the stored copy of them is replaced. The bucket edges come with every answer
 * and are stored with each row, so a later change of the service's edges never mixes counts of different buckets.
 */
class RumSync
{
    public const RETENTION_DAYS = 180;
    public const METRICS = ['lcp', 'inp', 'cls', 'ttfb'];
    public const DEVICES = ['mobile', 'desktop'];
    public const VARIANTS = ['original', 'optimized'];
    public const GROUPS = ['o', 'h'];
    private const PAGE_TYPE_PATTERN = '/^[a-z0-9_-]{1,32}$/';

    /**
     * Constructor.
     *
     * @param ApiClientInterface $apiClient
     * @param RumRepository $repository
     * @param SyncState $syncState
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly RumRepository $repository,
        private readonly SyncState $syncState,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Pull the data from the service and store it.
     *
     * @return array{imported: int, error: string|null, status: string}
     */
    public function run(): array
    {
        $now = $this->clock->now();
        $latest = $this->repository->latestDay();
        $since = $latest === null ? null : gmdate('Y-m-d', (int)strtotime($latest . ' 00:00:00 UTC') - 86400);
        $result = $this->apiClient->rum($since);
        $status = SyncState::statusOf($result);
        $this->syncState->record(SyncState::RUM, $status, null, $now);
        if ($status !== SyncState::OK) {
            return ['imported' => 0, 'error' => $result->getError() ?? 'request failed', 'status' => $status];
        }
        $data = $result->getData();
        $edges = $this->edges($data['buckets'] ?? null);
        $rows = [];
        $dropped = 0;
        foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $item) {
            $row = $this->parseRow($item, $edges);
            if ($row === null) {
                $dropped++;
                continue;
            }
            $rows[] = $row;
        }
        if ($dropped > 0) {
            $this->logger->warning(
                sprintf('Leggerio Reports: %d field data rows were not usable and were skipped.', $dropped)
            );
        }
        $imported = $this->repository->replace($rows);
        $this->repository->deleteBefore(gmdate('Y-m-d', $now - self::RETENTION_DAYS * 86400));

        return ['imported' => $imported, 'error' => null, 'status' => $status];
    }

    /**
     * One service row as a table row; null when it is not usable.
     *
     * @param mixed $item
     * @param array<string,array<int,float>> $edges Valid edges per metric
     * @return array<string, mixed>|null
     */
    public function parseRow(mixed $item, array $edges): ?array
    {
        if (!is_array($item)) {
            return null;
        }
        $day = $item['date'] ?? null;
        $pageType = is_string($item['pageType'] ?? null) ? strtolower($item['pageType']) : '';
        $group = $item['group'] ?? null;
        if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)
            || !in_array($item['device'] ?? null, self::DEVICES, true)
            || !in_array($item['variant'] ?? null, self::VARIANTS, true)
            || ($group !== null && !in_array($group, self::GROUPS, true))
        ) {
            return null;
        }
        $histograms = [];
        $rowEdges = [];
        foreach (self::METRICS as $metric) {
            $counts = $item[$metric] ?? null;
            if (!isset($edges[$metric]) || !is_array($counts) || count($counts) !== count($edges[$metric]) + 1) {
                continue;
            }
            $clean = [];
            foreach ($counts as $count) {
                if (!is_int($count) && !(is_float($count) && floor($count) === $count)) {
                    continue 2;
                }
                $clean[] = max(0, (int)$count);
            }
            $histograms[$metric] = $clean;
            $rowEdges[$metric] = $edges[$metric];
        }

        return [
            'day' => $day,
            'page_type' => preg_match(self::PAGE_TYPE_PATTERN, $pageType) ? $pageType : 'other',
            'device' => $item['device'],
            'variant' => $item['variant'],
            'exp_group' => $group ?? '',
            'sessions' => max(0, (int)($item['sessions'] ?? 0)),
            'views' => max(0, (int)($item['views'] ?? 0)),
            'histograms' => json_encode($histograms, JSON_THROW_ON_ERROR),
            'edges' => json_encode($rowEdges, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Bucket edges per metric: ascending numbers; a metric with anything else is left out.
     *
     * @param mixed $buckets
     * @return array<string, array<int, float>>
     */
    public function edges(mixed $buckets): array
    {
        $edges = [];
        if (!is_array($buckets)) {
            return $edges;
        }
        foreach (self::METRICS as $metric) {
            $list = $buckets[$metric] ?? null;
            if (!is_array($list) || $list === []) {
                continue;
            }
            $clean = [];
            foreach ($list as $edge) {
                if ((!is_int($edge) && !is_float($edge)) || ($clean !== [] && $edge <= end($clean))) {
                    continue 2;
                }
                $clean[] = $edge;
            }
            $edges[$metric] = $clean;
        }

        return $edges;
    }
}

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
 * Copies the competitor benchmark (GET /__gl/api/benchmark) once a day. The
 * service refreshes it monthly. Every origin + device pair is stored as one row: an answer of Chrome UX Report
 * (status ok, or no_data when Chrome has too few visits) or, since 0.7.2, a pair the service has no answer for yet
 * (missing[]: pending, or error with the reason and the next try). An old service without status/missing/schedule
 * gives the rows it gave before.
 */
class BenchmarkSync
{
    public const DEVICES = ['mobile', 'desktop'];
    public const STATUS_OK = 'ok';
    public const STATUS_NO_DATA = 'no_data';
    public const STATUS_PENDING = 'pending';
    public const STATUS_ERROR = 'error';
    public const ERRORS = ['quota', 'key_refused', 'invalid_origin', 'failed'];
    /** Reasons after which the service waits long anyway: the module asks it at most every 6 hours then. */
    public const SLOW_ERRORS = ['quota', 'key_refused'];
    /** The cron runs hourly; a pull is due once a day, or when the service's next update has passed. */
    public const MIN_GAP = 3600;
    public const SLOW_GAP = 21600;
    public const DAY = 86400;
    /** 404 {"error": "benchmark_off"}: the service has no Chrome UX Report key (note of SyncState::BENCHMARK). */
    public const NOTE_OFF = 'benchmark_off';

    /**
     * Constructor.
     *
     * @param ApiClientInterface $apiClient
     * @param BenchmarkRepository $repository
     * @param SyncState $syncState
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly BenchmarkRepository $repository,
        private readonly SyncState $syncState,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Whether the hourly cron should pull now: never twice within an hour (also after a failed pull; 6 hours when
     * every pair without a record waits for quota or a refused key), then when the last answer is a day old, the
     * last pull failed, or the service's "next update" time has passed.
     *
     * @return bool
     */
    public function isDue(): bool
    {
        $now = $this->clock->now();
        $state = $this->syncState->get(SyncState::BENCHMARK);
        $lastError = $this->syncState->lastError(SyncState::BENCHMARK);
        $lastAttempt = max((int)$state['at'], (int)$lastError);
        if ($lastAttempt === 0) {
            return true;
        }
        $gap = $this->syncState->isBenchmarkSlow() ? self::SLOW_GAP : self::MIN_GAP;
        if ($now - $lastAttempt < $gap) {
            return false;
        }
        if ($state['status'] === null || $state['status'] === SyncState::ERROR || $lastError !== null) {
            return true;
        }
        $nextAt = $this->syncState->benchmarkNextAt();

        return $now - (int)$state['at'] >= self::DAY || ($nextAt !== null && $nextAt <= $now);
    }

    /**
     * Pull the data from the service and store it.
     *
     * @return array{imported: int, error: string|null, status: string}
     */
    public function run(): array
    {
        $result = $this->apiClient->benchmark();
        $status = SyncState::statusOf($result);
        $data = $result->getData();
        $note = $status === SyncState::UNSUPPORTED && ($data['error'] ?? null) === self::NOTE_OFF
            ? self::NOTE_OFF
            : null;
        $this->syncState->record(SyncState::BENCHMARK, $status, $note, $this->clock->now());
        if ($status === SyncState::ERROR) {
            return ['imported' => 0, 'error' => $result->getError() ?? 'request failed', 'status' => $status];
        }
        $rows = [];
        $nextAt = null;
        $slow = false;
        if ($status === SyncState::OK) {
            $seen = [];
            $dropped = 0;
            $lists = [
                [is_array($data['items'] ?? null) ? $data['items'] : [], 'parseItem'],
                [is_array($data['missing'] ?? null) ? $data['missing'] : [], 'parseMissing'],
            ];
            foreach ($lists as [$list, $parser]) {
                foreach ($list as $item) {
                    $row = $this->$parser($item);
                    if ($row === null || isset($seen[$row['origin'] . '|' . $row['device']])) {
                        $dropped++;
                        continue;
                    }
                    $seen[$row['origin'] . '|' . $row['device']] = true;
                    $rows[] = $row;
                }
            }
            if ($dropped > 0) {
                $this->logger->warning(sprintf('Leggerio Reports: %d benchmark items were not usable.', $dropped));
            }
            $schedule = SyncState::validSchedule($data['schedule'] ?? null);
            $nextAt = $schedule === null ? null : $schedule['nextAt'];
            $missing = array_filter($rows, static fn (array $row): bool
                => in_array($row['status'], [self::STATUS_PENDING, self::STATUS_ERROR], true));
            $slow = $missing !== [] && array_filter($missing, static fn (array $row): bool
                => !in_array($row['error'], self::SLOW_ERRORS, true)) === [];
            $rows = $this->withPositions($rows);
        }
        // No schedule (old service, 402, 404) or an invalid one: no "Next update" line.
        $this->syncState->recordBenchmarkNextAt($nextAt, $slow);
        // Not offered or not in the plan: the old list would be stale, so it is cleared as well.
        $imported = $this->repository->replaceAll($rows);

        return [
            'imported' => $imported,
            'error' => $status === SyncState::OK ? null : ($result->getError() ?? $status),
            'status' => $status,
        ];
    }

    /**
     * Benchmark row from a service item.
     *
     * @param mixed $item
     * @return array<string, mixed>|null
     */
    public function parseItem(mixed $item): ?array
    {
        if (!$this->isPair($item)) {
            return null;
        }
        $lcp = $this->number($item['lcp'] ?? null, 0);
        $inp = $this->number($item['inp'] ?? null, 0);
        $cls = $this->number($item['cls'] ?? null, 3);
        $status = $item['status'] ?? null;
        if ($status !== self::STATUS_OK && $status !== self::STATUS_NO_DATA) {
            // Before 0.7.2 (or an unknown value): no_data when Chrome gave no metric at all, as the service derives it.
            $status = $lcp === null && $inp === null && $cls === null ? self::STATUS_NO_DATA : self::STATUS_OK;
        }
        // The last refresh of this (older) record failed: the metrics stay, the reason and the next try are shown. An
        // unknown reason counts as "failed"; without a valid next try there is nothing to show.
        $retryAt = MeasurementParser::isoTime($item['retryAt'] ?? null);
        $error = $retryAt === null
            ? null
            : (in_array($item['error'] ?? null, self::ERRORS, true) ? $item['error'] : self::ERRORS[3]);
        $period = is_string($item['period'] ?? null) && preg_match('/^\d{4}-\d{2}$/', $item['period'])
            ? $item['period']
            : '';
        $collected = is_string($item['collectedAt'] ?? null) ? strtotime($item['collectedAt']) : false;

        return [
            'origin' => strtolower($item['origin']),
            'is_own' => !empty($item['own']) ? 1 : 0,
            'device' => $item['device'],
            'lcp_ms' => $lcp,
            'inp_ms' => $inp,
            'cls' => $cls,
            'period' => $period,
            'collected_at' => $collected === false ? null : gmdate('Y-m-d H:i:s', $collected),
            'status' => $status,
            'error' => $error,
            'retry_at' => $retryAt === null ? null : gmdate('Y-m-d H:i:s', $retryAt),
        ];
    }

    /**
     * A pair of missing[]: no record yet (pending) or the request failed (error, reason, next try).
     *
     * @param mixed $item
     * @return array<string, mixed>|null
     */
    public function parseMissing(mixed $item): ?array
    {
        if (!$this->isPair($item)) {
            return null;
        }
        $status = $item['status'] ?? null;
        if ($status === self::STATUS_PENDING) {
            $error = null;
            $retryAt = null;
        } elseif ($status === self::STATUS_ERROR) {
            // An unknown reason (a newer service) is kept as "failed".
            $error = in_array($item['error'] ?? null, self::ERRORS, true) ? $item['error'] : self::ERRORS[3];
            $retryAt = MeasurementParser::isoTime($item['retryAt'] ?? null);
        } else {
            return null;
        }

        return [
            'origin' => strtolower($item['origin']),
            'is_own' => !empty($item['own']) ? 1 : 0,
            'device' => $item['device'],
            'lcp_ms' => null,
            'inp_ms' => null,
            'cls' => null,
            'period' => '',
            'collected_at' => null,
            'status' => $status,
            'error' => $error,
            'retry_at' => $retryAt === null ? null : gmdate('Y-m-d H:i:s', $retryAt),
        ];
    }

    /**
     * Display order of the origins (column "position"). The service lists "items" and "missing" each in the order of
     * the panel's list, own origin first: an origin only in "missing" goes before the next origin it precedes there
     * that is known already, else after the one it follows there, else last.
     *
     * @param array<int,array<string,mixed>> $rows Items first, then missing pairs
     * @return array<int, array<string, mixed>>
     */
    private function withPositions(array $rows): array
    {
        $order = [];
        $missing = [];
        foreach ($rows as $row) {
            if (!in_array($row['status'], [self::STATUS_PENDING, self::STATUS_ERROR], true)) {
                $order[] = $row['origin'];
            } elseif (!in_array($row['origin'], $missing, true)) {
                $missing[] = $row['origin'];
            }
        }
        $order = array_values(array_unique($order));
        $count = count($missing);
        foreach ($missing as $i => $origin) {
            if (in_array($origin, $order, true)) {
                continue;
            }
            $at = null;
            for ($j = $i + 1; $j < $count && $at === null; $j++) {
                $found = array_search($missing[$j], $order, true);
                $at = $found === false ? null : (int)$found;
            }
            if ($at === null && $i > 0) {
                $at = (int)array_search($missing[$i - 1], $order, true) + 1;
            }
            array_splice($order, $at ?? count($order), 0, [$origin]);
        }
        $positions = array_flip($order);
        foreach ($rows as $i => $row) {
            $rows[$i]['position'] = $positions[$row['origin']];
        }

        return $rows;
    }

    /**
     * Whether the item is a pair of benchmark values.
     *
     * @param mixed $item
     * @return bool An array with a usable origin and device
     */
    private function isPair(mixed $item): bool
    {
        if (!is_array($item)) {
            return false;
        }
        $origin = $item['origin'] ?? null;

        // https and a dotted host only, as the service sends them (and as the WordPress plugin checks).
        return is_string($origin) && strlen($origin) <= 191
            && preg_match('#^https://[A-Za-z0-9\-]+(\.[A-Za-z0-9\-]+)+(:\d+)?$#', $origin) === 1
            && in_array($item['device'] ?? null, self::DEVICES, true);
    }

    /**
     * Rounded number, or null.
     *
     * @param mixed $value
     * @param int $decimals
     * @return int|float|null
     */
    private function number(mixed $value, int $decimals): int|float|null
    {
        if ((!is_int($value) && !is_float($value)) || $value < 0 || !is_finite((float)$value)) {
            return null;
        }

        return $decimals === 0 ? (int)round($value) : round((float)$value, $decimals);
    }
}

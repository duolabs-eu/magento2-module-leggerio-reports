<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

use DuoLabs\LeggerioConnector\Model\ApiClient;
use DuoLabs\LeggerioConnector\Model\ApiResult;
use Magento\Framework\FlagManager;

/**
 * Outcome of the last sync per source (flag greenlight_reports_sync), so the report can say why a section is empty:
 * the service does not offer the feature, the account's plan does not include it, or lab measurement is not
 * possible for the site (the service's "note": "unmeasurable").
 */
class SyncState
{
    public const FLAG = 'greenlight_reports_sync';
    public const MEASUREMENTS = 'measurements';
    public const RUM = 'rum';
    public const BENCHMARK = 'benchmark';
    /** How often the service measures the site, as its plan says (0.7.0, top-level "schedule" of GET /measurements). */
    public const SCHEDULE = 'schedule';
    /** When the service next asks Chrome UX Report (0.7.2, "schedule.nextAt" of GET /benchmark). */
    public const BENCHMARK_NEXT = 'benchmark_next';
    /** Outcome of the service's latest measurement round (0.7.3, "lastRound" of GET /measurements). */
    public const LAST_ROUND = 'last_round';
    public const ROUND_STATES = ['running', 'done', 'partial', 'failed'];
    /** Reasons of a partial or failed round; any other reason counts as "failed". */
    /** A stored round older than this is not shown: the service's rounds are at most 31 days old, plus a margin. */
    public const ROUND_MAX_AGE_DAYS = 35;
    public const ROUND_REASONS = [
        'quota', 'site_unavailable', 'not_served', 'refused', 'unmeasurable', 'cdn_blocked', 'failed',
    ];
    /** First measurement of a new site (0.9.1, "firstLook" of GET /measurements): {done, reason}. */
    public const FIRST_LOOK = 'first_look';
    public const FIRST_LOOK_REASONS = ['cdn_blocked'];
    /** Counts of the report heading (0.9.1, "coverage" of GET /measurements). */
    public const COVERAGE = 'coverage';
    public const FULL_ROUND_STATES = ['waiting_copies', 'started', 'done'];
    public const PLAN_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    public const OK = 'ok';
    public const UNSUPPORTED = 'unsupported';
    public const PLAN_REQUIRED = 'plan_required';
    public const ERROR = 'error';

    /**
     * Constructor.
     *
     * @param FlagManager $flagManager
     */
    public function __construct(private readonly FlagManager $flagManager)
    {
    }

    /**
     * Status of an API answer: ok, unsupported (404), plan_required (402 plan_required) or error.
     *
     * @param ApiResult $result
     * @return string
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure validator, called statically by the sync classes
    public static function statusOf(ApiResult $result): string
    {
        if ($result->isSuccess()) {
            return self::OK;
        }
        $status = $result->getHttpStatus();
        if ($status === 402 && ($result->getData()['error'] ?? null) === ApiClient::ERROR_PLAN_REQUIRED) {
            return self::PLAN_REQUIRED;
        }

        return $status === 404 ? self::UNSUPPORTED : self::ERROR;
    }

    /**
     * Record the outcome of a sync.
     *
     * @param string $source measurements|rum|benchmark
     * @param string $status
     * @param string|null $note Measurements: reason the service cannot measure the site
     * @param int|null $at Unix seconds
     * @return void
     */
    public function record(string $source, string $status, ?string $note = null, ?int $at = null): void
    {
        $all = $this->all();
        $previous = $all[$source] ?? [];
        // A failed request says nothing new about the feature: keep the last known state, note only the error.
        if ($status === self::ERROR && isset($previous['status'])) {
            $previous['lastError'] = $at;
            $all[$source] = $previous;
        } else {
            $all[$source] = ['status' => $status, 'note' => $note, 'at' => $at];
        }
        $this->flagManager->saveFlag(self::FLAG, $all);
    }

    /**
     * Outcome of the last sync of a source.
     *
     * @param string $source
     * @return array{status: string|null, note: string|null, at: int|null}
     */
    public function get(string $source): array
    {
        $entry = $this->all()[$source] ?? [];

        return [
            'status' => isset($entry['status']) && is_string($entry['status']) ? $entry['status'] : null,
            'note' => isset($entry['note']) && is_string($entry['note']) ? $entry['note'] : null,
            'at' => isset($entry['at']) && is_int($entry['at']) ? $entry['at'] : null,
        ];
    }

    /**
     * When a pull of this source last failed after an earlier one had succeeded (record() keeps the known state then).
     *
     * @param string $source
     * @return int|null Unix seconds
     */
    public function lastError(string $source): ?int
    {
        $value = $this->all()[$source]['lastError'] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * What the service still has to measure: pages in line and pages waiting for their copy (null: not reported).
     *
     * @param int|null $queued
     * @param int|null $waiting
     * @param int $at
     * @return void
     */
    public function recordQueue(?int $queued, ?int $waiting, int $at): void
    {
        $all = $this->all();
        $all['queue'] = ['queued' => $queued, 'waiting' => $waiting, 'at' => $at];
        $this->flagManager->saveFlag(self::FLAG, $all);
    }

    /**
     * Pages queued for measurement.
     *
     * @return array{queued: int|null, waiting: int|null, at: int|null}
     */
    public function queue(): array
    {
        $q = $this->all()['queue'] ?? [];

        return [
            'queued' => isset($q['queued']) && is_int($q['queued']) ? $q['queued'] : null,
            'waiting' => isset($q['waiting']) && is_int($q['waiting']) ? $q['waiting'] : null,
            'at' => isset($q['at']) && is_int($q['at']) ? $q['at'] : null,
        ];
    }

    /**
     * Store the service's measurement schedule.
     *
     * Null (the service sent none) forgets the stored one; an invalid value is not stored and the last valid one
     * stays.
     *
     * @param mixed $schedule {everyDays: int 1..365, nextAt: ISO 8601|null, plan: string|null}
     * @param int $at
     * @return bool Stored or cleared
     */
    public function recordSchedule(mixed $schedule, int $at): bool
    {
        if ($schedule === null) {
            $all = $this->all();
            if (isset($all[self::SCHEDULE])) {
                unset($all[self::SCHEDULE]);
                $this->flagManager->saveFlag(self::FLAG, $all);
            }

            return true;
        }
        $valid = self::validSchedule($schedule);
        if ($valid === null) {
            return false;
        }
        $all = $this->all();
        $all[self::SCHEDULE] = $valid + ['at' => $at];
        $this->flagManager->saveFlag(self::FLAG, $all);

        return true;
    }

    /**
     * Measurement schedule of the account.
     *
     * @return array{everyDays: int, nextAt: int|null, plan: string|null}|null Null when the service sent none
     */
    public function schedule(): ?array
    {
        $stored = $this->all()[self::SCHEDULE] ?? null;
        if (!is_array($stored)) {
            return null;
        }
        $everyDays = $stored['everyDays'] ?? null;
        $nextAt = $stored['nextAt'] ?? null;
        $plan = $stored['plan'] ?? null;
        if (!is_int($everyDays) || $everyDays < 1 || $everyDays > 365) {
            return null;
        }

        return [
            'everyDays' => $everyDays,
            'nextAt' => is_int($nextAt) ? $nextAt : null,
            'plan' => is_string($plan) && preg_match(self::PLAN_PATTERN, $plan) ? $plan : null,
        ];
    }

    /**
     * Store the outcome of the service's latest measurement round. Null or absent (an older service, no round yet)
     * and an invalid value forget the stored one, so an outdated failure is never shown. The service's "message" is
     * not kept: the report has its own texts per reason.
     *
     * @param mixed $round {startedAt, state, pairs, pages, failed, reason?, message?, nextAttemptAt?}
     * @param int $at
     * @return bool Stored
     */
    public function recordLastRound(mixed $round, int $at): bool
    {
        $valid = $round === null ? null : self::validLastRound($round);
        $all = $this->all();
        if ($valid === null) {
            if (isset($all[self::LAST_ROUND])) {
                unset($all[self::LAST_ROUND]);
                $this->flagManager->saveFlag(self::FLAG, $all);
            }

            return false;
        }
        $all[self::LAST_ROUND] = $valid + ['at' => $at];
        $this->flagManager->saveFlag(self::FLAG, $all);

        return true;
    }

    /**
     * Last measurement round.
     *
     * @return array{startedAt: int, state: string, pairs: int, pages: int, failed: int, reason: string|null,
     *     nextAttemptAt: int|null}|null
     */
    public function lastRound(): ?array
    {
        $stored = $this->all()[self::LAST_ROUND] ?? null;
        if (!is_array($stored)) {
            return null;
        }
        $round = [
            'startedAt' => $stored['startedAt'] ?? null,
            'state' => $stored['state'] ?? null,
            'pairs' => $stored['pairs'] ?? null,
            'pages' => $stored['pages'] ?? null,
            'failed' => $stored['failed'] ?? null,
            'reason' => $stored['reason'] ?? null,
            'nextAttemptAt' => $stored['nextAttemptAt'] ?? null,
        ];
        foreach (['startedAt', 'pairs', 'pages', 'failed'] as $key) {
            if (!is_int($round[$key]) || $round[$key] < 0) {
                return null;
            }
        }
        if (!in_array($round['state'], self::ROUND_STATES, true) || $round['failed'] > $round['pages']
            || ($round['state'] === 'partial' && ($round['failed'] === 0 || $round['pages'] === 0))
            || ($round['reason'] !== null && !in_array($round['reason'], self::ROUND_REASONS, true))
            || ($round['nextAttemptAt'] !== null && !is_int($round['nextAttemptAt']))
        ) {
            return null;
        }

        return $round;
    }

    /**
     * Last round from the service answer, or null when it is not valid.
     *
     * The startedAt and the counts must be valid, as must the state; failed is at most pages. A partial or failed round
     * always has a reason (unknown or missing: "failed"); running and done have none. nextAttemptAt only for a failed
     * round; an invalid one is left out.
     *
     * @param mixed $round
     * @return array{startedAt: int, state: string, pairs: int, pages: int, failed: int, reason: string|null,
     *     nextAttemptAt: int|null}|null Null when not valid
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure validator, called statically by the sync classes
    public static function validLastRound(mixed $round): ?array
    {
        if (!is_array($round)) {
            return null;
        }
        $startedAt = MeasurementParser::isoTime($round['startedAt'] ?? null);
        $state = $round['state'] ?? null;
        if ($startedAt === null || !is_string($state) || !in_array($state, self::ROUND_STATES, true)) {
            return null;
        }
        $counts = [];
        foreach (['pairs', 'pages', 'failed'] as $key) {
            $counts[$key] = self::wholeCount($round[$key] ?? null);
            if ($counts[$key] === null) {
                return null;
            }
        }
        // A partial round without a page or without a missed page has nothing to report.
        if ($counts['failed'] > $counts['pages']
            || ($state === 'partial' && ($counts['failed'] === 0 || $counts['pages'] === 0))
        ) {
            return null;
        }
        $reason = null;
        if ($state === 'partial' || $state === 'failed') {
            $reason = in_array($round['reason'] ?? null, self::ROUND_REASONS, true) ? $round['reason'] : 'failed';
        }
        $nextAttemptAt = $state === 'failed' ? MeasurementParser::isoTime($round['nextAttemptAt'] ?? null) : null;

        return ['startedAt' => $startedAt, 'state' => $state] + $counts
            + ['reason' => $reason, 'nextAttemptAt' => $nextAttemptAt];
    }

    /**
     * Non-negative whole number, or null.
     *
     * @param mixed $value A whole number 0..100000: 6, 6.0 or "6"
     * @return int|null
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- helper of the static validLastRound()
    private static function wholeCount(mixed $value): ?int
    {
        if (is_int($value)) {
            $count = $value;
        } elseif (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 1e9) {
            $count = (int)$value;
        } elseif (is_string($value) && preg_match('/^\d{1,6}$/', $value)) {
            $count = (int)$value;
        } else {
            return null;
        }

        return $count >= 0 && $count <= 100000 ? $count : null;
    }

    /**
     * Store when the service next collects the benchmark and whether every pair without a record waits for quota or
     * a refused key (then the cron asks at most every 6 hours). Null and false (none sent, not offered, not in the
     * plan) forget it.
     *
     * @param int|null $nextAt Unix seconds
     * @param bool $slow
     * @return void
     */
    public function recordBenchmarkNextAt(?int $nextAt, bool $slow = false): void
    {
        $all = $this->all();
        $value = $nextAt === null && !$slow ? null : ['nextAt' => $nextAt, 'slow' => $slow];
        if (($all[self::BENCHMARK_NEXT] ?? null) === $value) {
            return;
        }
        if ($value === null) {
            unset($all[self::BENCHMARK_NEXT]);
        } else {
            $all[self::BENCHMARK_NEXT] = $value;
        }
        $this->flagManager->saveFlag(self::FLAG, $all);
    }

    /**
     * Time of the next competitor benchmark.
     *
     * @return int|null Unix seconds of the next benchmark collection, null when unknown
     */
    public function benchmarkNextAt(): ?int
    {
        $value = $this->all()[self::BENCHMARK_NEXT]['nextAt'] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * Whether the competitor benchmark is late.
     *
     * @return bool Every benchmark pair without a record waits for quota or a refused key
     */
    public function isBenchmarkSlow(): bool
    {
        return ($this->all()[self::BENCHMARK_NEXT]['slow'] ?? false) === true;
    }

    /**
     * Schedule from the service answer, or null when it is not valid.
     *
     * @param mixed $schedule
     * @return array{everyDays: int, nextAt: int|null, plan: string|null}|null Null when not valid
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure validator, called statically by the sync classes
    public static function validSchedule(mixed $schedule): ?array
    {
        if (!is_array($schedule)) {
            return null;
        }
        $days = $schedule['everyDays'] ?? null;
        // A whole number: 30, 30.0 or "30".
        if (is_int($days)) {
            $everyDays = $days;
        } elseif (is_float($days) && is_finite($days) && floor($days) === $days) {
            $everyDays = (int)$days;
        } elseif (is_string($days) && preg_match('/^\d{1,3}$/', $days)) {
            $everyDays = (int)$days;
        } else {
            return null;
        }
        if ($everyDays < 1 || $everyDays > 365) {
            return null;
        }
        $next = $schedule['nextAt'] ?? null;
        $nextAt = $next === null ? null : MeasurementParser::isoTime($next);
        if ($next !== null && $nextAt === null) {
            return null;
        }
        $plan = $schedule['plan'] ?? null;
        if ($plan !== null && (!is_string($plan) || !preg_match(self::PLAN_PATTERN, $plan))) {
            return null;
        }

        return ['everyDays' => $everyDays, 'nextAt' => $nextAt, 'plan' => $plan];
    }

    /**
     * All stored sync states.
     *
     * @return array<string, mixed>
     */
    /**
     * Store or clear "firstLook" of GET /measurements (0.9.1): {done: bool, reason: string|null}. An unknown reason
     * is kept as null; anything not valid clears it.
     *
     * @param mixed $firstLook
     * @param int $at
     * @return bool Stored
     */
    public function recordFirstLook(mixed $firstLook, int $at): bool
    {
        $valid = null;
        if (is_array($firstLook) && is_bool($firstLook['done'] ?? null)) {
            $reason = $firstLook['reason'] ?? null;
            $valid = [
                'done' => $firstLook['done'],
                'reason' => in_array($reason, self::FIRST_LOOK_REASONS, true) ? $reason : null,
            ];
        }

        return $this->store(self::FIRST_LOOK, $valid === null ? null : $valid + ['at' => $at]);
    }

    /**
     * First measurement of the site.
     *
     * @return array{done: bool, reason: string|null}|null
     */
    public function firstLook(): ?array
    {
        $stored = $this->all()[self::FIRST_LOOK] ?? null;
        if (!is_array($stored) || !is_bool($stored['done'] ?? null)) {
            return null;
        }
        $reason = $stored['reason'] ?? null;

        return [
            'done' => $stored['done'],
            'reason' => in_array($reason, self::FIRST_LOOK_REASONS, true) ? $reason : null,
        ];
    }

    /**
     * Store or clear "coverage" of GET /measurements (0.9.1): {withCopy, measured, nextRoundAt, fullRound}.
     *
     * @param mixed $coverage
     * @param int $at
     * @return bool Stored
     */
    public function recordCoverage(mixed $coverage, int $at): bool
    {
        $valid = null;
        if (is_array($coverage)) {
            $withCopy = self::wholeCount($coverage['withCopy'] ?? null);
            $measured = self::wholeCount($coverage['measured'] ?? null);
            $next = $coverage['nextRoundAt'] ?? null;
            $nextAt = $next === null ? null : MeasurementParser::isoTime($next);
            $fullRound = $coverage['fullRound'] ?? null;
            if ($withCopy !== null && $measured !== null && ($next === null || $nextAt !== null)) {
                $valid = [
                    'withCopy' => $withCopy,
                    'measured' => $measured,
                    'nextRoundAt' => $nextAt,
                    'fullRound' => in_array($fullRound, self::FULL_ROUND_STATES, true) ? $fullRound : null,
                ];
            }
        }

        return $this->store(self::COVERAGE, $valid === null ? null : $valid + ['at' => $at]);
    }

    /**
     * Counts of the report heading; null when the service sent none (older service).
     *
     * @return array{withCopy: int, measured: int, nextRoundAt: int|null, fullRound: string|null}|null
     */
    public function coverage(): ?array
    {
        $stored = $this->all()[self::COVERAGE] ?? null;
        if (!is_array($stored)) {
            return null;
        }
        $withCopy = $stored['withCopy'] ?? null;
        $measured = $stored['measured'] ?? null;
        $next = $stored['nextRoundAt'] ?? null;
        $fullRound = $stored['fullRound'] ?? null;
        if (!is_int($withCopy) || $withCopy < 0 || !is_int($measured) || $measured < 0
            || ($next !== null && !is_int($next))
        ) {
            return null;
        }

        return [
            'withCopy' => $withCopy,
            'measured' => $measured,
            'nextRoundAt' => $next,
            'fullRound' => in_array($fullRound, self::FULL_ROUND_STATES, true) ? $fullRound : null,
        ];
    }

    /**
     * Store one key of the flag, or remove it for null.
     *
     * @param string $key
     * @param array<string, mixed>|null $value
     * @return bool Stored
     */
    private function store(string $key, ?array $value): bool
    {
        $all = $this->all();
        if ($value === null) {
            if (isset($all[$key])) {
                unset($all[$key]);
                $this->flagManager->saveFlag(self::FLAG, $all);
            }

            return false;
        }
        $all[$key] = $value;
        $this->flagManager->saveFlag(self::FLAG, $all);

        return true;
    }

    private function all(): array
    {
        $data = $this->flagManager->getFlagData(self::FLAG);

        return is_array($data) ? $data : [];
    }
}

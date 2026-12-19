<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

/**
 * "Experiment": the split test of optimized copies (group "o") against original pages (holdout group "h").
 * Sessions come from the field data rows (all devices, s = 1 beacons), orders and base-currency
 * revenue from the connector's table greenlight_experiment_order.
 *
 * Conversion = orders / sessions. The difference of the two conversion rates is tested with a two-sided
 * two-proportion z-test (pooled standard error). No verdict below MIN_ORDERS orders in the smaller group or before
 * MIN_DAYS days of data (0.7.7): looking every day at an early lead is how false "wins" are made, and a full week
 * twice evens out weekday and weekend buyers.
 *
 * Since 0.7.7 also:
 *  - 95 % intervals for the difference of the conversion rates (Wald, unpooled) and for the lift (log of the ratio,
 *    delta method), so the size of the effect is shown, not only whether it is significant;
 *  - an estimate of how many more orders (smaller group) and days a verdict needs at the current pace: the larger
 *    of MIN_ORDERS and the orders that detect the observed difference with 80 % power at p < 0.05 (sample size of
 *    two proportions with the current group sizes), and at least the days left to MIN_DAYS. "Unreachable" when the
 *    split test would then run longer than MAX_DAYS (the days of field data the shop keeps), with the reason: the
 *    difference is too small, or the minimum of orders is too far at this pace.
 *
 * The caller passes the whole split test (all field data kept, not the report's period filter) and today's date, so
 * the days run from the first day with group sessions to today and orders add up instead of sliding with a window.
 *
 * Revenue per session gets no verdict: the shop keeps daily sums per group, not the revenue of each order, so its
 * variance and therefore any test of it are unknown.
 */
class ExperimentReport
{
    public const MIN_ORDERS = 100;
    public const MIN_DAYS = 14;
    public const SIGNIFICANCE = 0.05;
    /** Two-sided 95 % (z of 0.975) and 80 % power (z of 0.80). */
    public const Z_95 = 1.959964;
    public const Z_POWER = 0.841621;
    /** Beyond this many days of split test a verdict is called unreachable: the field data kept (RumSync). */
    public const MAX_DAYS = 180;

    public const UNREACHABLE_DIFFERENCE = 'difference';
    public const UNREACHABLE_ORDERS = 'orders';

    public const STATE_NONE = 'none';
    public const STATE_NOT_IN_PLAN = 'not_in_plan';
    public const STATE_COLLECTING = 'collecting';
    public const STATE_RESULT = 'result';

    public const VERDICT_BETTER = 'copy_better';
    public const VERDICT_WORSE = 'copy_worse';
    public const VERDICT_NONE = 'no_difference';

    /**
     * Split test report from field data and orders.
     *
     * @param array<int,array<string,mixed>> $rumRows Rows of RumRepository::fetch() for the period, all devices
     * @param array<string,array{orders:int,revenue:float}> $orders ExperimentOrders::totals()
     * @param bool $rumNotInPlan The service answered 402 plan_required for field data
     * @param string|null $today YYYY-MM-DD (UTC): days are counted up to it; null = up to the last day with data
     * @return array<string, mixed>
     */
    public function build(array $rumRows, array $orders, bool $rumNotInPlan = false, ?string $today = null): array
    {
        $sessions = ['o' => 0, 'h' => 0];
        $rowsWithoutGroup = 0;
        $firstDay = null;
        $lastDay = null;
        foreach ($rumRows as $row) {
            $group = (string)($row['exp_group'] ?? '');
            if (isset($sessions[$group])) {
                $sessions[$group] += (int)$row['sessions'];
                $day = (string)($row['day'] ?? '');
                if ($day !== '' && (int)$row['sessions'] > 0) {
                    $firstDay = $firstDay === null || $day < $firstDay ? $day : $firstDay;
                    $lastDay = $lastDay === null || $day > $lastDay ? $day : $lastDay;
                }
            } else {
                $rowsWithoutGroup++;
            }
        }
        $groups = [];
        foreach (['o', 'h'] as $group) {
            $n = $sessions[$group];
            $x = (int)($orders[$group]['orders'] ?? 0);
            $revenue = (float)($orders[$group]['revenue'] ?? 0.0);
            $groups[$group] = [
                'sessions' => $n,
                'orders' => $x,
                'revenue' => $revenue,
                'conversion' => $n > 0 ? $x / $n : null,
                'revenuePerSession' => $n > 0 ? $revenue / $n : null,
            ];
        }
        $orderCount = $groups['o']['orders'] + $groups['h']['orders'];
        $sessionCount = $sessions['o'] + $sessions['h'];

        $report = [
            'state' => self::STATE_RESULT,
            'groups' => $groups,
            'conversionDiff' => null,
            'conversionLift' => null,
            'revenuePerSessionDiff' => null,
            'z' => null,
            'p' => null,
            'verdict' => null,
            'minOrders' => min($groups['o']['orders'], $groups['h']['orders']),
            'days' => $this->days(
                $firstDay,
                $today !== null && $lastDay !== null && $today > $lastDay ? $today : $lastDay
            ),
            'conversionDiffCi' => null,
            'conversionLiftCi' => null,
            'ordersNeeded' => null,
            'daysNeeded' => null,
            'unreachable' => null,
        ];
        if ($sessionCount === 0 && $orderCount === 0) {
            $report['state'] = $rumNotInPlan ? self::STATE_NOT_IN_PLAN : self::STATE_NONE;

            return $report;
        }
        // Orders carry a group but the service stores none: without the "experiment" feature the service keeps
        // the group of a beacon as null, or field data itself is not in the plan.
        if ($sessionCount === 0 && ($rumNotInPlan || $rowsWithoutGroup > 0)) {
            $report['state'] = self::STATE_NOT_IN_PLAN;

            return $report;
        }
        $o = $groups['o'];
        $h = $groups['h'];
        if ($o['conversion'] !== null && $h['conversion'] !== null) {
            $report['conversionDiff'] = $o['conversion'] - $h['conversion'];
            $report['conversionLift'] = $h['conversion'] > 0 ? $o['conversion'] / $h['conversion'] - 1 : null;
            $report['revenuePerSessionDiff'] = $o['revenuePerSession'] - $h['revenuePerSession'];
            $test = $this->zTest($o['orders'], $o['sessions'], $h['orders'], $h['sessions']);
            $report['z'] = $test['z'];
            $report['p'] = $test['p'];
            $report['conversionDiffCi'] = $this->diffInterval(
                $o['orders'],
                $o['sessions'],
                $h['orders'],
                $h['sessions']
            );
            $report['conversionLiftCi'] = $this->liftInterval(
                $o['orders'],
                $o['sessions'],
                $h['orders'],
                $h['sessions']
            );
        }
        $significant = $report['p'] !== null && $report['p'] < self::SIGNIFICANCE;
        $collecting = $report['minOrders'] < self::MIN_ORDERS
            || $report['days'] < self::MIN_DAYS
            || $report['p'] === null;
        $report = array_merge($report, $this->outlook($groups, $report['minOrders'], $report['days'], $significant));
        if ($collecting) {
            $report['state'] = self::STATE_COLLECTING;

            return $report;
        }
        $report['verdict'] = $significant
            ? ($report['conversionDiff'] > 0 ? self::VERDICT_BETTER : self::VERDICT_WORSE)
            : self::VERDICT_NONE;

        return $report;
    }

    /**
     * Days from the first to the last day with group sessions, both counted; 0 without any.
     *
     * @param string|null $first First day, Y-m-d
     * @param string|null $last Last day, Y-m-d
     * @return int
     */
    private function days(?string $first, ?string $last): int
    {
        if ($first === null || $last === null) {
            return 0;
        }
        $from = strtotime($first . ' 00:00:00 UTC');
        $to = strtotime($last . ' 00:00:00 UTC');
        if ($from === false || $to === false || $to < $from) {
            return 0;
        }

        return (int)round(($to - $from) / 86400) + 1;
    }

    /**
     * 95 % interval of p1 - p2 (Wald, unpooled standard error).
     *
     * @param int $x1 Orders of the first group
     * @param int $n1 Sessions of the first group
     * @param int $x2 Orders of the second group
     * @param int $n2 Sessions of the second group
     * @return array{0: float, 1: float}|null
     */
    public function diffInterval(int $x1, int $n1, int $x2, int $n2): ?array
    {
        // More orders than sessions (sessions sampled or lost) is no proportion: no interval rather than a wrong one.
        if ($n1 <= 0 || $n2 <= 0 || $x1 > $n1 || $x2 > $n2) {
            return null;
        }
        $p1 = min(1.0, $x1 / $n1);
        $p2 = min(1.0, $x2 / $n2);
        $se = sqrt($p1 * (1 - $p1) / $n1 + $p2 * (1 - $p2) / $n2);
        $diff = $p1 - $p2;

        return [$diff - self::Z_95 * $se, $diff + self::Z_95 * $se];
    }

    /**
     * 95 % interval of the lift p1 / p2 - 1: log of the ratio with the delta-method standard error.
     *
     * @param int $x1 Orders of the first group
     * @param int $n1 Sessions of the first group
     * @param int $x2 Orders of the second group
     * @param int $n2 Sessions of the second group
     * @return array{0: float, 1: float}|null Null without orders in a group
     */
    public function liftInterval(int $x1, int $n1, int $x2, int $n2): ?array
    {
        if ($x1 <= 0 || $x2 <= 0 || $n1 <= 0 || $n2 <= 0 || $x1 > $n1 || $x2 > $n2) {
            return null;
        }
        $p1 = min(1.0, $x1 / $n1);
        $p2 = min(1.0, $x2 / $n2);
        $se = sqrt(max(0.0, (1 - $p1) / $x1) + max(0.0, (1 - $p2) / $x2));
        $log = log($p1 / $p2);

        return [exp($log - self::Z_95 * $se) - 1, exp($log + self::Z_95 * $se) - 1];
    }

    /**
     * How many more orders (in the smaller group) and days a verdict needs at the current pace.
     *
     * @param array<string,array<string,mixed>> $groups
     * @param int $minOrders Orders in the smaller group so far
     * @param int $days Days of data so far
     * @param bool $significant The difference is significant: only the minimums are left
     * @return array{ordersNeeded: int|null, daysNeeded: int|null, unreachable: string|null}
     */
    private function outlook(array $groups, int $minOrders, int $days, bool $significant): array
    {
        $target = self::MIN_ORDERS;
        $reason = self::UNREACHABLE_ORDERS;
        if (!$significant) {
            $power = $this->ordersForPower($groups);
            if ($power !== null && $power > $target) {
                $target = $power;
                $reason = self::UNREACHABLE_DIFFERENCE;
            }
        }
        $orders = max(0, $target - $minOrders);
        $daysLeft = max(0, self::MIN_DAYS - $days);
        if ($orders > 0) {
            if ($days <= 0 || $minOrders <= 0) {
                return ['ordersNeeded' => $orders, 'daysNeeded' => null, 'unreachable' => null];
            }
            $daysLeft = max($daysLeft, (int)ceil($orders / ($minOrders / $days)));
        }
        if ($orders === 0 && $daysLeft === 0) {
            return ['ordersNeeded' => null, 'daysNeeded' => null, 'unreachable' => null];
        }

        return [
            'ordersNeeded' => $orders,
            'daysNeeded' => $daysLeft,
            'unreachable' => $days + $daysLeft > self::MAX_DAYS ? ($orders > 0 ? $reason : null) : null,
        ];
    }

    /**
     * Orders a verdict needs for 80 % power.
     *
     * Orders in the smaller group at which the observed difference would be detected with 80 % power (two-sided,
     * p < 0.05), keeping the current ratio of the group sizes.
     *
     * @param array<string,array<string,mixed>> $groups
     * @return int|null Null without sessions or orders in a group, or without a difference
     */
    public function ordersForPower(array $groups): ?int
    {
        $no = (int)$groups['o']['sessions'];
        $nh = (int)$groups['h']['sessions'];
        $xo = (int)$groups['o']['orders'];
        $xh = (int)$groups['h']['orders'];
        if ($no <= 0 || $nh <= 0 || $xo <= 0 || $xh <= 0) {
            return null;
        }
        $po = min(1.0, $xo / $no);
        $ph = min(1.0, $xh / $nh);
        $d = $po - $ph;
        if (abs($d) < 1e-12) {
            return null;
        }
        // Sessions of the holdout group needed with the copies group k times as large.
        $k = $no / $nh;
        $needH = (self::Z_95 + self::Z_POWER) ** 2 * ($po * (1 - $po) / $k + $ph * (1 - $ph)) / ($d * $d);
        $scale = $needH / $nh;

        return (int)ceil(min($xo, $xh) * $scale);
    }

    /**
     * Two-proportion z-test, two-sided.
     *
     * @param int $x1 Successes (orders) of group 1
     * @param int $n1 Trials (sessions) of group 1
     * @param int $x2
     * @param int $n2
     * @return array{z: float|null, p: float|null}
     */
    public function zTest(int $x1, int $n1, int $x2, int $n2): array
    {
        if ($n1 <= 0 || $n2 <= 0) {
            return ['z' => null, 'p' => null];
        }
        // More orders than sessions (sessions sampled or lost) is no proportion; clamp so the test stays defined.
        $p1 = min(1.0, $x1 / $n1);
        $p2 = min(1.0, $x2 / $n2);
        $pooled = min(1.0, ($x1 + $x2) / ($n1 + $n2));
        $se = sqrt($pooled * (1 - $pooled) * (1 / $n1 + 1 / $n2));
        if ($se <= 0.0) {
            return ['z' => null, 'p' => null];
        }
        $z = ($p1 - $p2) / $se;

        return ['z' => $z, 'p' => 2 * (1 - $this->normalCdf(abs($z)))];
    }

    /**
     * Standard normal CDF (Abramowitz and Stegun 26.2.17, absolute error below 7.5e-8).
     *
     * @param float $x
     * @return float
     */
    public function normalCdf(float $x): float
    {
        if ($x < 0) {
            return 1 - $this->normalCdf(-$x);
        }
        $t = 1 / (1 + 0.2316419 * $x);
        $poly = $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));

        return 1 - exp(-$x * $x / 2) / sqrt(2 * M_PI) * $poly;
    }
}

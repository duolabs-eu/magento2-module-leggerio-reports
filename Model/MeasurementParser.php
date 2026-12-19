<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

/**
 * Turns one measurement as the service (or an import file) gives it into a table row.
 *
 * Item: {id?, url, device, variant, score, lcp?, tbt?, cls?, bytes?, requests?, measuredAt, pageType?, source?,
 * round?};
 * lcp and tbt are milliseconds, measuredAt is ISO 8601 or unix seconds. source is "psi" (PageSpeed Insights) or
 * "local" (Lighthouse on the service); missing means local, as every measurement before the service sent it. Since
 * 0.7.0 any other source is not usable: scores of an unknown lab must not be shown as the service's Lighthouse.
 * round (0.7.0) is the ISO 8601 start of the measurement round the item belongs to; missing, not strict ISO 8601 or
 * not within 31 days before to 1 hour after measuredAt = null (the row then counts per day in the trend).
 * An item that cannot be trusted (unknown device, variant or source, score out of range, no time) is dropped as a
 * whole: a report built on half a measurement would lie.
 */
class MeasurementParser
{
    public const DEVICES = ['mobile', 'desktop'];
    public const VARIANT_ORIGINAL = 'original';
    public const VARIANT_OPTIMIZED = 'optimized';
    public const VARIANTS = [self::VARIANT_ORIGINAL, self::VARIANT_OPTIMIZED];
    public const PAGE_TYPES = ['home', 'category', 'product', 'cms', 'other'];
    public const SOURCE_LOCAL = 'local';
    public const SOURCE_PSI = 'psi';
    public const SOURCES = [self::SOURCE_LOCAL, self::SOURCE_PSI];
    public const MAX_URL_LENGTH = 2048;
    /** A round starts at most this long before a measurement of it, and not later than this after it (clock skew). */
    public const ROUND_MAX_BEFORE = 31 * 86400;
    public const ROUND_MAX_AFTER = 3600;
    private const ISO_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})T\d{2}:\d{2}'
        . '(?::\d{2}(?:\.\d{1,9})?)?(?:Z|[+-]\d{2}:?\d{2})$/';
    private const MAX_INT = 4294967295;

    /**
     * Measurement row from a service item.
     *
     * @param mixed $item
     * @return array<string, mixed>|null Row for MeasurementRepository::save(), or null when the item is not usable
     */
    public function parse(mixed $item): ?array
    {
        if (!is_array($item)) {
            return null;
        }
        $url = is_string($item['url'] ?? null) ? trim($item['url']) : '';
        $device = $item['device'] ?? null;
        $variant = $item['variant'] ?? null;
        $score = $item['score'] ?? null;
        $measuredAt = $this->time($item['measuredAt'] ?? null);
        if (!preg_match('#^https?://#i', $url)
            || strlen($url) > self::MAX_URL_LENGTH
            || !in_array($device, self::DEVICES, true)
            || !in_array($variant, self::VARIANTS, true)
            || !is_numeric($score) || $score < 0 || $score > 100
            || $measuredAt === null
        ) {
            return null;
        }
        $source = $item['source'] ?? self::SOURCE_LOCAL;
        if (!in_array($source, self::SOURCES, true)) {
            return null;
        }
        $round = self::isoTime($item['round'] ?? null);
        // round == measuredAt: a pair measured outside a round, as the service sent it for a short while;
        // such a pair now has no round. A real round starts before its first measurement ends.
        if ($round !== null && ($round === $measuredAt
            || $round < $measuredAt - self::ROUND_MAX_BEFORE || $round > $measuredAt + self::ROUND_MAX_AFTER)) {
            $round = null;
        }
        $id = $item['id'] ?? null;
        $uid = is_string($id) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id)
            ? $id
            : sha1(
                $url . '|' . $device . '|' . $variant . '|' . $measuredAt
                . ($source === self::SOURCE_PSI ? '|psi' : '')
            );
        $pageType = $item['pageType'] ?? null;
        $cls = $item['cls'] ?? null;

        return [
            'uid' => $uid,
            'url' => $url,
            'url_hash' => sha1($url),
            'store_id' => null,
            'page_type' => in_array($pageType, self::PAGE_TYPES, true) ? $pageType : null,
            'device' => $device,
            'variant' => $variant,
            'score' => (int)round((float)$score),
            'lcp_ms' => $this->whole($item['lcp'] ?? null),
            'tbt_ms' => $this->whole($item['tbt'] ?? null),
            'cls' => is_numeric($cls) && $cls >= 0 && $cls < 1000 ? round((float)$cls, 3) : null,
            'bytes' => $this->whole($item['bytes'] ?? null),
            'requests' => $this->whole($item['requests'] ?? null, 65535),
            'measured_at' => gmdate('Y-m-d H:i:s', $measuredAt),
            'source' => $source,
            'round_at' => $round === null ? null : gmdate('Y-m-d H:i:s', $round),
        ];
    }

    /**
     * Strict ISO 8601 date and time with a zone (Z or offset), seconds and fraction optional; no free text.
     *
     * @param mixed $value
     * @return int|null Unix seconds
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure parser shared statically by SyncState and BenchmarkSync
    public static function isoTime(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match(self::ISO_PATTERN, $value, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        ) {
            return null;
        }
        try {
            $time = (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            return null;
        }

        return $time > 0 ? $time : null;
    }

    /**
     * Whole number within the range, or null.
     *
     * @param mixed $value
     * @param int $max
     * @return int|null
     */
    private function whole(mixed $value, int $max = self::MAX_INT): ?int
    {
        if (!is_numeric($value) || $value < 0) {
            return null;
        }

        return (int)min($max, round((float)$value));
    }

    /**
     * Unix time from a service date, or null.
     *
     * @param mixed $value
     * @return int|null Unix seconds
     */
    private function time(mixed $value): ?int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $time = (int)$value;
        } elseif (is_string($value) && $value !== '') {
            $parsed = strtotime($value);
            $time = $parsed === false ? 0 : $parsed;
        } else {
            return null;
        }

        return $time > 0 ? $time : null;
    }
}

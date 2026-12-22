<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

use DuoLabs\LeggerioConnector\Model\NonHtmlUrl;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Storage of page speed measurements (table greenlight_report_measurement). Times are UTC.
 */
class MeasurementRepository
{
    public const TABLE = 'greenlight_report_measurement';
    private const CHUNK = 200;
    private const UPDATE_FIELDS = [
        'store_id', 'page_type', 'score', 'lcp_ms', 'tbt_ms', 'cls', 'bytes', 'requests', 'measured_at', 'source',
        'round_at',
    ];

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Store measurements; one with a known uid replaces the stored values (a repeated sync changes nothing).
     *
     * @param array<int,array<string,mixed>> $rows Rows of MeasurementParser::parse()
     * @return int Rows given
     */
    public function save(array $rows): int
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->connection()->insertOnDuplicate($this->table(), $chunk, self::UPDATE_FIELDS);
        }

        return count($rows);
    }

    /**
     * Measurements of the period, filtered by store, device and source.
     *
     * @param string $device
     * @param int $since Unix seconds
     * @param int|null $storeId Null = every store
     * @param string|null $source Null = every source (psi and local scores are not comparable: pass one for a report)
     * @return array<int, array<string, mixed>> Oldest first
     */
    public function fetch(string $device, int $since, ?int $storeId = null, ?string $source = null): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(), [
                'url', 'page_type', 'variant', 'score', 'lcp_ms', 'tbt_ms', 'cls', 'bytes', 'requests', 'measured_at',
                'source', 'round_at',
            ])
            ->where('device = ?', $device)
            ->where('measured_at >= ?', gmdate('Y-m-d H:i:s', $since))
            ->order('measured_at ASC');
        if ($storeId !== null) {
            $select->where('store_id = ?', $storeId);
        }
        if ($source !== null) {
            $select->where('source = ?', $source);
        }

        return $connection->fetchAll($select);
    }

    /**
     * Time of the newest stored measurement.
     *
     * @return int|null Unix seconds of the newest stored measurement
     */
    public function latestMeasuredAt(): ?int
    {
        $connection = $this->connection();
        $value = $connection->fetchOne(
            $connection->select()->from($this->table(), ['latest' => 'MAX(measured_at)'])
        );
        if (!is_string($value) || $value === '') {
            return null;
        }
        $time = strtotime($value . ' UTC');

        return $time === false ? null : $time;
    }

    /**
     * Newest measurement of the optimized copy of each given page, after the given time.
     *
     * For the withdrawals of the report (0.8.1): a withdrawal is no longer news once the page's copy was measured
     * again. Only stored rows count, and every stored row has a score: a failed measurement is never stored.
     *
     * @param string $device
     * @param string $source
     * @param array<int, string> $urls
     * @param string $after UTC "Y-m-d H:i:s"; rows measured at this time or before are left out (one bound for
     *     all pages, the oldest withdrawal: the caller compares each page with its own time)
     * @return array<string, string> URL => newest measured_at (UTC "Y-m-d H:i:s"); pages without one are left out
     */
    public function latestCopyMeasuredAt(string $device, string $source, array $urls, string $after): array
    {
        $urls = array_values(array_unique(array_map('strval', $urls)));
        if ($urls === []) {
            return [];
        }
        $connection = $this->connection();
        $latest = [];
        foreach (array_chunk($urls, self::CHUNK) as $chunk) {
            $select = $connection->select()
                ->from($this->table(), ['url', 'latest' => 'MAX(measured_at)'])
                ->where('device = ?', $device)
                ->where('measured_at > ?', $after)
                ->where('variant = ?', MeasurementParser::VARIANT_OPTIMIZED)
                ->where('source = ?', $source)
                ->where('url_hash IN (?)', array_map('sha1', $chunk))
                // By hash first: MySQL groups a TEXT column by its first max_sort_length bytes only.
                ->group(['url_hash', 'url']);
            foreach ($connection->fetchPairs($select) as $url => $at) {
                // The hash narrows the rows; the URL itself decides (a hash names one URL only by chance).
                if (in_array((string)$url, $chunk, true) && is_string($at) && $at !== '') {
                    $latest[(string)$url] = $at;
                }
            }
        }

        return $latest;
    }

    /**
     * Delete measurements older than the given time.
     *
     * @param int $before Unix seconds
     * @return int Rows deleted
     */
    public function deleteOlderThan(int $before): int
    {
        return (int)$this->connection()->delete(
            $this->table(),
            ['measured_at < ?' => gmdate('Y-m-d H:i:s', $before)]
        );
    }

    /**
     * Delete the measurements of links that are files, not pages (NonHtmlUrl: a PDF from the sitemap measured by an
     * older version, 22.12.2026). The distinct URLs are few (one per page), the check is the module's own.
     *
     * @return int Rows deleted
     */
    public function deleteNonHtml(): int
    {
        $connection = $this->connection();
        $urls = $connection->fetchCol($connection->select()->distinct()->from($this->table(), ['url']));
        $files = array_values(array_filter(array_map('strval', $urls), [NonHtmlUrl::class, 'is']));
        $deleted = 0;
        foreach (array_chunk($files, self::CHUNK) as $chunk) {
            $deleted += (int)$connection->delete($this->table(), ['url IN (?)' => $chunk]);
        }

        return $deleted;
    }

    /**
     * Database connection.
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Table name with prefix.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}

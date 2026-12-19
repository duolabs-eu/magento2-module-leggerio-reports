<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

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

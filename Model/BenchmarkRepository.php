<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Competitor benchmark (table greenlight_report_benchmark): the service's current list, replaced as a whole. Since
 * 0.7.2 also the pairs without a record (status pending|error); rows of older versions have status null.
 */
class BenchmarkRepository
{
    public const TABLE = 'greenlight_report_benchmark';

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Replace every row in one transaction (an origin dropped from the panel's list disappears here too).
     *
     * @param array<int,array<string,mixed>> $rows Rows of BenchmarkSync::parseItem()
     * @return int
     */
    public function replaceAll(array $rows): int
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $connection->delete($this->table());
            if ($rows !== []) {
                $connection->insertMultiple($this->table(), $rows);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return count($rows);
    }

    /**
     * Benchmark rows of one device.
     *
     * Rows of one device: the shop first, then the competitors in the service's order (column position; rows of
     * older versions have none and keep the order they were inserted in).
     *
     * @param string $device mobile|desktop
     * @return array<int, array<string, mixed>>
     */
    public function fetch(string $device): array
    {
        $connection = $this->connection();

        return $connection->fetchAll(
            $connection->select()
                ->from($this->table(), [
                    'origin', 'is_own', 'device', 'lcp_ms', 'inp_ms', 'cls', 'period', 'collected_at',
                    'status', 'error', 'retry_at', 'position',
                ])
                ->where('device = ?', $device)
                ->order(['is_own DESC', 'position ASC', 'benchmark_id ASC'])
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

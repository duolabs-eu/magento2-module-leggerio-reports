<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Field data rows (table greenlight_report_rum). Days are UTC dates "YYYY-MM-DD".
 */
class RumRepository
{
    public const TABLE = 'greenlight_report_rum';
    private const CHUNK = 200;
    private const REPLACE_FIELDS = ['sessions', 'views', 'histograms', 'edges'];

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Store field data rows.
     *
     * Store rows; a row with a known (day, page type, device, variant, group) REPLACES the stored counts: the
     * service sends the running totals of a day, so adding them up would count views twice.
     *
     * @param array<int,array<string,mixed>> $rows Rows of RumSync::parseRow()
     * @return int Rows given
     */
    public function replace(array $rows): int
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->connection()->insertOnDuplicate($this->table(), $chunk, self::REPLACE_FIELDS);
        }

        return count($rows);
    }

    /**
     * Field data rows of the period.
     *
     * @param string $sinceDay YYYY-MM-DD, inclusive
     * @param string|null $device mobile|desktop; null = both
     * @return array<int, array<string, mixed>> Rows with histograms / edges decoded
     */
    public function fetch(string $sinceDay, ?string $device = null): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(), [
                'day', 'page_type', 'device', 'variant', 'exp_group', 'sessions', 'views', 'histograms', 'edges',
            ])
            ->where('day >= ?', $sinceDay)
            ->order('day ASC');
        if ($device !== null) {
            $select->where('device = ?', $device);
        }
        $rows = [];
        foreach ($connection->fetchAll($select) as $row) {
            $histograms = json_decode((string)$row['histograms'], true);
            $edges = json_decode((string)$row['edges'], true);
            $row['histograms'] = is_array($histograms) ? $histograms : [];
            $row['edges'] = is_array($edges) ? $edges : [];
            $row['sessions'] = (int)$row['sessions'];
            $row['views'] = (int)$row['views'];
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Newest stored day.
     *
     * @return string|null Newest stored day
     */
    public function latestDay(): ?string
    {
        $connection = $this->connection();
        $value = $connection->fetchOne($connection->select()->from($this->table(), ['latest' => 'MAX(day)']));

        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }

    /**
     * Delete field data before the day.
     *
     * @param string $day YYYY-MM-DD; rows of earlier days are deleted
     * @return int
     */
    public function deleteBefore(string $day): int
    {
        return (int)$this->connection()->delete($this->table(), ['day < ?' => $day]);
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

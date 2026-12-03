<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Rows in mconnect_api_token_audit_log. created_at is written as UTC.
 */
class AuditLog
{
    public const TABLE = 'mconnect_api_token_audit_log';

    /** @var ResourceConnection */
    private $resource;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    public function add(string $action, string $actor, string $detail, int $affected = 0): void
    {
        $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), [
            'action' => substr($action, 0, 32),
            'actor' => substr($actor, 0, 255),
            'detail' => $detail,
            'affected' => max(0, $affected),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecent(int $limit = 20): array
    {
        $connection = $this->resource->getConnection();
        return $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE))
                ->order('entity_id DESC')
                ->limit($limit)
        );
    }

    public function deleteOlderThan(string $beforeUtc, int $batchSize = 1000, int $maxBatches = 500): int
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $deleted = 0;
        for ($i = 0; $i < $maxBatches; $i++) {
            $ids = $connection->fetchCol(
                $connection->select()
                    ->from($table, ['entity_id'])
                    ->where('created_at < ?', $beforeUtc)
                    ->order('entity_id ASC')
                    ->limit($batchSize)
            );
            if (!$ids) {
                break;
            }
            $deleted += (int)$connection->delete($table, ['entity_id IN (?)' => $ids]);
            if (count($ids) < $batchSize) {
                break;
            }
        }
        return $deleted;
    }
}

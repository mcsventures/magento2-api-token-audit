<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Psr\Log\LoggerInterface;

/**
 * Compares integrations, live integration tokens, live stored admin tokens and full-access grants
 * with the previous scan. The first scan only records a baseline.
 */
class Scanner
{
    public const TABLE = 'mconnect_api_token_seen';
    public const BASELINE_FLAG = 'mconnect_api_token_audit_baseline';

    /** @var ResourceConnection */
    private $resource;

    /** @var TokenRepository */
    private $repository;

    /** @var FlagManager */
    private $flagManager;

    /** @var AlertSender */
    private $alertSender;

    /** @var AuditLog */
    private $auditLog;

    /** @var Config */
    private $config;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        ResourceConnection $resource,
        TokenRepository $repository,
        FlagManager $flagManager,
        AlertSender $alertSender,
        AuditLog $auditLog,
        Config $config,
        LoggerInterface $logger
    ) {
        $this->resource = $resource;
        $this->repository = $repository;
        $this->flagManager = $flagManager;
        $this->alertSender = $alertSender;
        $this->auditLog = $auditLog;
        $this->config = $config;
        $this->logger = $logger;
    }

    /**
     * @return string[] lines describing new items (empty on the baseline run)
     */
    public function scan(): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $current = $this->repository->getWatchedItems();

        $seen = [];
        foreach ($connection->fetchAll($connection->select()->from($table, ['entity_id', 'kind', 'ref_id'])) as $row) {
            $seen[(string)$row['kind']][(int)$row['ref_id']] = (int)$row['entity_id'];
        }

        $isBaseline = !$this->flagManager->getFlagData(self::BASELINE_FLAG);
        $now = gmdate('Y-m-d H:i:s');
        $lines = [];
        $insert = [];
        $remove = [];
        foreach ($current as $kind => $items) {
            foreach ($items as $refId => $label) {
                if (!isset($seen[$kind][$refId])) {
                    $insert[] = [
                        'kind' => $kind,
                        'ref_id' => $refId,
                        'label' => mb_substr($label, 0, 255),
                        'first_seen_at' => $now,
                    ];
                    $lines[] = $this->describe($kind, $refId, $label);
                }
            }
            foreach ($seen[$kind] ?? [] as $refId => $entityId) {
                if (!isset($items[$refId])) {
                    $remove[] = $entityId;
                }
            }
        }
        foreach ($seen as $kind => $rows) {
            if (!isset($current[$kind])) {
                $remove = array_merge($remove, array_values($rows));
            }
        }

        foreach (array_chunk($insert, 500) as $chunk) {
            $connection->insertOnDuplicate($table, $chunk, ['label']);
        }
        foreach (array_chunk($remove, 500) as $chunk) {
            $connection->delete($table, ['entity_id IN (?)' => $chunk]);
        }

        if ($isBaseline) {
            $this->flagManager->saveFlag(self::BASELINE_FLAG, ['created_at' => $now]);
            $this->auditLog->add('baseline', 'cron', sprintf('First scan recorded %d existing items', count($insert)), count($insert));
            return [];
        }

        if ($lines) {
            $this->auditLog->add('new_items', 'cron', implode("\n", $lines), count($lines));
            $this->logger->info('New API access found', ['items' => $lines]);
            if ($this->config->isAlertEnabled()) {
                $this->alertSender->sendNewItems($lines);
            }
        }
        return $lines;
    }

    private function describe(string $kind, int $refId, string $label): string
    {
        switch ($kind) {
            case 'integration':
                return sprintf('New integration: %s (integration ID %d)', $label, $refId);
            case 'integration_token':
                return sprintf('New integration access token: %s (token ID %d)', $label, $refId);
            case 'admin_token':
                return sprintf(
                    'New stored admin token: %s (token ID %d). Magento 2.4.4 and later issue JWTs to admins, so a stored admin token is unusual.',
                    $label,
                    $refId
                );
            case 'full_access':
                return sprintf('Integration now has access to all API resources: %s (integration ID %d)', $label, $refId);
            default:
                return sprintf('%s: %s (%d)', $kind, $label, $refId);
        }
    }
}

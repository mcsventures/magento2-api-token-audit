<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Cron;

use Mconnect\ApiTokenAudit\Model\AuditLog;
use Mconnect\ApiTokenAudit\Model\Config;
use Psr\Log\LoggerInterface;

class CleanLog
{
    /** @var Config */
    private $config;

    /** @var AuditLog */
    private $auditLog;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(Config $config, AuditLog $auditLog, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->auditLog = $auditLog;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        try {
            $beforeUtc = gmdate('Y-m-d H:i:s', time() - $this->config->getRetentionDays() * 86400);
            $deleted = $this->auditLog->deleteOlderThan($beforeUtc);
            if ($deleted > 0) {
                $this->logger->info('Old audit log rows removed', ['rows' => $deleted, 'before_utc' => $beforeUtc]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Audit log cleanup failed: ' . $e->getMessage());
        }
    }
}

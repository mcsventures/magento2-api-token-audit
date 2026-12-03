<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Cron;

use Mconnect\ApiTokenAudit\Model\TokenRevoker;
use Psr\Log\LoggerInterface;

/**
 * Works through a queued "revoke all customer tokens" request in batches.
 * Does nothing unless an admin queued that request.
 */
class CustomerRevoke
{
    private const TIME_BUDGET_SECONDS = 40;

    /** @var TokenRevoker */
    private $revoker;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(TokenRevoker $revoker, LoggerInterface $logger)
    {
        $this->revoker = $revoker;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        try {
            $handled = $this->revoker->processCustomerQueue(self::TIME_BUDGET_SECONDS);
            if ($handled > 0) {
                $this->logger->info('Customer token revoke batch done', ['customers' => $handled]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Customer token revoke batch failed: ' . $e->getMessage());
        }
    }
}

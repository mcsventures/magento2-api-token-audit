<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Integration\Api\UserTokenRevokerInterface;
use Magento\Integration\Model\CustomUserContext;
use Psr\Log\LoggerInterface;

/**
 * Stored tokens (oauth_token) are revoked by setting revoked = 1, which the core readers refuse
 * (Magento\Integration\Model\OpaqueToken\Reader, Oauth\Token\Provider, Webapi SoapUserContext).
 * JWT admin and customer tokens are not stored; they are revoked through
 * Magento\Integration\Api\UserTokenRevokerInterface, which writes jwt_auth_revoked.
 */
class TokenRevoker
{
    public const QUEUE_FLAG = 'mconnect_api_token_audit_customer_queue';
    public const BATCH_SIZE = 1000;

    /** @var ResourceConnection */
    private $resource;

    /** @var UserTokenRevokerInterface */
    private $userTokenRevoker;

    /** @var TokenRepository */
    private $repository;

    /** @var FlagManager */
    private $flagManager;

    /** @var AuditLog */
    private $auditLog;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        ResourceConnection $resource,
        UserTokenRevokerInterface $userTokenRevoker,
        TokenRepository $repository,
        FlagManager $flagManager,
        AuditLog $auditLog,
        LoggerInterface $logger
    ) {
        $this->resource = $resource;
        $this->userTokenRevoker = $userTokenRevoker;
        $this->repository = $repository;
        $this->flagManager = $flagManager;
        $this->auditLog = $auditLog;
        $this->logger = $logger;
    }

    /**
     * Marks one oauth_token row as revoked. Returns false when the row does not exist or was already revoked.
     */
    public function revokeToken(int $tokenId, string $actor): bool
    {
        $token = $this->repository->getToken($tokenId);
        if (!$token || (int)$token['revoked'] === 1) {
            return false;
        }
        $affected = (int)$this->resource->getConnection()->update(
            $this->resource->getTableName('oauth_token'),
            ['revoked' => 1],
            ['entity_id = ?' => $tokenId, 'revoked = ?' => 0]
        );
        if ($affected > 0) {
            $detail = sprintf(
                'Token ID %d (%s, %s, owner %s, created %s UTC)',
                $tokenId,
                (string)$token['type'],
                (string)$token['owner_type'],
                (string)$token['owner'],
                (string)$token['created_at']
            );
            $this->auditLog->add('revoke_token', $actor, $detail, $affected);
            $this->logger->info('Token revoked', ['token_id' => $tokenId, 'actor' => $actor]);
        }
        return $affected > 0;
    }

    /**
     * Refuses every admin JWT issued before now and revokes stored admin tokens.
     *
     * @return array{admins: int, failed: int, stored: int}
     */
    public function revokeAllAdmin(string $actor): array
    {
        $admins = 0;
        $failed = 0;
        foreach ($this->repository->getAdminUserIds() as $adminId) {
            try {
                $this->userTokenRevoker->revokeFor(
                    new CustomUserContext($adminId, TokenRepository::USER_TYPE_ADMIN)
                );
                $admins++;
            } catch (\Throwable $e) {
                $failed++;
                $this->logger->error('Admin token revoke failed', ['admin_id' => $adminId, 'error' => $e->getMessage()]);
            }
        }
        $stored = $this->revokeStoredByUserType(TokenRepository::USER_TYPE_ADMIN);
        $this->auditLog->add(
            'revoke_all_admin',
            $actor,
            sprintf('JWT revoked for %d admin users (%d failed), %d stored admin tokens revoked', $admins, $failed, $stored),
            $admins + $stored
        );
        return ['admins' => $admins, 'failed' => $failed, 'stored' => $stored];
    }

    /**
     * Revokes stored customer tokens now and queues JWT revocation for every customer (processed by cron).
     *
     * @return array{stored: int, customers: int}
     */
    public function queueCustomerRevoke(string $actor): array
    {
        $stored = $this->revokeStoredByUserType(TokenRepository::USER_TYPE_CUSTOMER);
        $total = $this->repository->countCustomers();
        $this->flagManager->saveFlag(self::QUEUE_FLAG, [
            'queued_at' => gmdate('Y-m-d H:i:s'),
            'actor' => $actor,
            'last_id' => 0,
            'done' => 0,
            'failed' => 0,
            'total' => $total,
        ]);
        $this->auditLog->add(
            'queue_customer_revoke',
            $actor,
            sprintf('%d stored customer tokens revoked; JWT revocation queued for %d customers', $stored, $total),
            $stored
        );
        return ['stored' => $stored, 'customers' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCustomerQueue(): ?array
    {
        $data = $this->flagManager->getFlagData(self::QUEUE_FLAG);
        return is_array($data) ? $data : null;
    }

    /**
     * Works through the customer queue until it is empty or the time budget is used.
     * Returns the number of customers handled in this call.
     */
    public function processCustomerQueue(int $timeBudgetSeconds): int
    {
        $queue = $this->getCustomerQueue();
        if ($queue === null) {
            return 0;
        }
        $start = microtime(true);
        $handled = 0;
        do {
            $ids = $this->repository->getCustomerIdsAfter((int)$queue['last_id'], self::BATCH_SIZE);
            if (!$ids) {
                $this->flagManager->deleteFlag(self::QUEUE_FLAG);
                $this->auditLog->add(
                    'customer_revoke_done',
                    (string)$queue['actor'],
                    sprintf('JWT revoked for %d customers (%d failed), queued at %s UTC', $queue['done'], $queue['failed'], $queue['queued_at']),
                    (int)$queue['done']
                );
                return $handled;
            }
            foreach ($ids as $customerId) {
                if ($this->revokeCustomerJwt($customerId)) {
                    $queue['done']++;
                } else {
                    $queue['failed']++;
                }
                $queue['last_id'] = $customerId;
                $handled++;
                if (microtime(true) - $start >= $timeBudgetSeconds) {
                    break;
                }
            }
            $this->flagManager->saveFlag(self::QUEUE_FLAG, $queue);
        } while (microtime(true) - $start < $timeBudgetSeconds);
        return $handled;
    }

    /**
     * Revokes every customer token in one run (CLI). Calls $progress(done, total) after each batch.
     *
     * @return array{stored: int, customers: int, failed: int}
     */
    public function revokeAllCustomersNow(string $actor, ?callable $progress = null): array
    {
        $stored = $this->revokeStoredByUserType(TokenRepository::USER_TYPE_CUSTOMER);
        $total = $this->repository->countCustomers();
        $done = 0;
        $failed = 0;
        $lastId = 0;
        while ($ids = $this->repository->getCustomerIdsAfter($lastId, self::BATCH_SIZE)) {
            foreach ($ids as $customerId) {
                if ($this->revokeCustomerJwt($customerId)) {
                    $done++;
                } else {
                    $failed++;
                }
                $lastId = $customerId;
            }
            if ($progress) {
                $progress($done + $failed, $total);
            }
        }
        $this->flagManager->deleteFlag(self::QUEUE_FLAG);
        $this->auditLog->add(
            'revoke_all_customer',
            $actor,
            sprintf('%d stored customer tokens revoked; JWT revoked for %d customers (%d failed)', $stored, $done, $failed),
            $stored + $done
        );
        return ['stored' => $stored, 'customers' => $done, 'failed' => $failed];
    }

    private function revokeCustomerJwt(int $customerId): bool
    {
        try {
            $this->userTokenRevoker->revokeFor(
                new CustomUserContext($customerId, TokenRepository::USER_TYPE_CUSTOMER)
            );
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Customer token revoke failed', ['customer_id' => $customerId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    private function revokeStoredByUserType(int $userType): int
    {
        return (int)$this->resource->getConnection()->update(
            $this->resource->getTableName('oauth_token'),
            ['revoked' => 1],
            ['user_type = ?' => $userType, 'revoked = ?' => 0]
        );
    }
}

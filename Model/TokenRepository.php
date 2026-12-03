<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

/**
 * Read-only queries against the core API tables. Never selects token or secret values.
 *
 * Core tables: integration, oauth_token, oauth_consumer (Magento_Integration),
 * authorization_role, authorization_rule (Magento_Authorization), jwt_auth_revoked (Magento_JwtUserToken),
 * admin_user (Magento_User), customer_entity (Magento_Customer). All timestamps are UTC.
 */
class TokenRepository
{
    public const OWNER_ALL = '';
    public const OWNER_INTEGRATION = 'integration';
    public const OWNER_ADMIN = 'admin';
    public const OWNER_CUSTOMER = 'customer';

    /** Magento\Authorization\Model\UserContextInterface */
    public const USER_TYPE_INTEGRATION = 1;
    public const USER_TYPE_ADMIN = 2;
    public const USER_TYPE_CUSTOMER = 3;

    /** Magento\Integration\Model\Integration */
    public const STATUS_INACTIVE = 0;
    public const STATUS_ACTIVE = 1;
    public const STATUS_RECREATED = 2;

    public const FLAG_FULL_ACCESS = 'Full access';
    public const FLAG_UNKNOWN = 'Not on known list';
    public const FLAG_OLD = 'Old token';
    public const FLAG_REVOKED = 'Revoked';
    public const FLAG_INACTIVE_WITH_TOKEN = 'Inactive with live token';
    public const FLAG_STORED_ADMIN = 'Stored admin token';

    private const ROOT_RESOURCE = 'Magento_Backend::all';

    /** @var ResourceConnection */
    private $resource;

    /** @var Config */
    private $config;

    /** @var bool|null */
    private $jwtTableExists;

    public function __construct(ResourceConnection $resource, Config $config)
    {
        $this->resource = $resource;
        $this->config = $config;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getIntegrations(): array
    {
        $connection = $this->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(
                    $this->table('integration'),
                    ['integration_id', 'name', 'email', 'endpoint', 'status', 'setup_type', 'consumer_id', 'created_at']
                )
                ->order('integration_id ASC')
        );
        $fullAccess = array_flip($this->getFullAccessIntegrationIds());
        $tokens = $this->getIntegrationAccessTokens();
        $known = $this->config->getKnownIntegrations();
        $cutoff = $this->getStaleCutoff();

        $result = [];
        foreach ($rows as $row) {
            $id = (int)$row['integration_id'];
            $consumerId = (int)$row['consumer_id'];
            $token = $consumerId && isset($tokens[$consumerId]) ? $tokens[$consumerId] : null;
            $row['full_access'] = isset($fullAccess[$id]);
            $row['token_id'] = $token ? (int)$token['entity_id'] : null;
            $row['token_created_at'] = $token ? (string)$token['created_at'] : null;
            $row['token_revoked'] = $token ? (bool)$token['revoked'] : false;
            $flags = [];
            if ($row['full_access']) {
                $flags[] = self::FLAG_FULL_ACCESS;
            }
            if (!in_array(mb_strtolower((string)$row['name']), $known, true)) {
                $flags[] = self::FLAG_UNKNOWN;
            }
            if ($token && !$row['token_revoked']) {
                if ((string)$token['created_at'] < $cutoff) {
                    $flags[] = self::FLAG_OLD;
                }
                if ((int)$row['status'] !== self::STATUS_ACTIVE) {
                    $flags[] = self::FLAG_INACTIVE_WITH_TOKEN;
                }
            }
            if ($token && $row['token_revoked']) {
                $flags[] = self::FLAG_REVOKED;
            }
            $row['flags'] = $flags;
            $result[] = $row;
        }
        return $result;
    }

    /**
     * Integration IDs whose ACL role has the root resource allowed.
     *
     * @return int[]
     */
    public function getFullAccessIntegrationIds(): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from(['ro' => $this->table('authorization_role')], ['user_id'])
            ->join(['ru' => $this->table('authorization_rule')], 'ru.role_id = ro.role_id', [])
            ->where('ro.role_type = ?', 'U')
            ->where('ro.user_type = ?', (string)self::USER_TYPE_INTEGRATION)
            ->where('ru.resource_id = ?', self::ROOT_RESOURCE)
            ->where('ru.permission = ?', 'allow');
        return array_map('intval', $connection->fetchCol($select));
    }

    public function countTokens(string $owner): int
    {
        $select = $this->getTokenSelect($owner);
        $select->reset(Select::COLUMNS)->columns(['cnt' => new Expression('COUNT(*)')]);
        return (int)$this->getConnection()->fetchOne($select);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTokens(string $owner, int $page, int $pageSize): array
    {
        $select = $this->getTokenSelect($owner)
            ->order('t.entity_id DESC')
            ->limitPage(max(1, $page), $pageSize);
        $known = $this->config->getKnownIntegrations();
        $cutoff = $this->getStaleCutoff();
        $result = [];
        foreach ($this->getConnection()->fetchAll($select) as $row) {
            $row['owner_type'] = $this->ownerType($row);
            $row['owner'] = $this->ownerLabel($row);
            $flags = [];
            if ((int)$row['revoked'] === 1) {
                $flags[] = self::FLAG_REVOKED;
            } else {
                if ((string)$row['created_at'] < $cutoff) {
                    $flags[] = self::FLAG_OLD;
                }
                if ($row['owner_type'] === self::OWNER_ADMIN) {
                    $flags[] = self::FLAG_STORED_ADMIN;
                }
            }
            if ($row['owner_type'] === self::OWNER_INTEGRATION && $row['integration_name'] !== null
                && !in_array(mb_strtolower((string)$row['integration_name']), $known, true)) {
                $flags[] = self::FLAG_UNKNOWN;
            }
            $row['flags'] = $flags;
            $result[] = $row;
        }
        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getToken(int $tokenId): ?array
    {
        $select = $this->getTokenSelect(self::OWNER_ALL)->where('t.entity_id = ?', $tokenId);
        $row = $this->getConnection()->fetchRow($select);
        if (!$row) {
            return null;
        }
        $row['owner_type'] = $this->ownerType($row);
        $row['owner'] = $this->ownerLabel($row);
        return $row;
    }

    /**
     * @return array<string, int>
     */
    public function getSummary(): array
    {
        $connection = $this->getConnection();
        $integrations = $this->getIntegrations();
        $flagged = 0;
        $active = 0;
        foreach ($integrations as $row) {
            if ((int)$row['status'] === self::STATUS_ACTIVE) {
                $active++;
            }
            if (array_diff($row['flags'], [self::FLAG_REVOKED])) {
                $flagged++;
            }
        }
        $live = function (string $owner) use ($connection): int {
            $select = $this->getTokenSelect($owner)->where('t.revoked = ?', 0)->where('t.type = ?', 'access');
            $select->reset(Select::COLUMNS)->columns(['cnt' => new Expression('COUNT(*)')]);
            return (int)$connection->fetchOne($select);
        };
        return [
            'integrations' => count($integrations),
            'integrations_active' => $active,
            'integrations_full_access' => count($this->getFullAccessIntegrationIds()),
            'integrations_flagged' => $flagged,
            'live_integration_tokens' => $live(self::OWNER_INTEGRATION),
            'live_admin_tokens' => $live(self::OWNER_ADMIN),
            'live_customer_tokens' => $live(self::OWNER_CUSTOMER),
            'customer_jwt_revoked' => $this->countCustomerJwtRevoked(),
        ];
    }

    /**
     * Admin users with the time before which their JWTs are refused (null = never revoked).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAdminUsers(): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from(['a' => $this->table('admin_user')], ['user_id', 'username', 'is_active', 'logdate'])
            ->order('a.user_id ASC');
        if ($this->jwtTableExists()) {
            $select->joinLeft(
                ['j' => $this->table('jwt_auth_revoked')],
                $connection->quoteInto('j.user_id = a.user_id AND j.user_type_id = ?', self::USER_TYPE_ADMIN),
                ['revoke_before']
            );
        } else {
            $select->columns(['revoke_before' => new Expression('NULL')]);
        }
        return $connection->fetchAll($select);
    }

    /**
     * @return int[]
     */
    public function getAdminUserIds(): array
    {
        $connection = $this->getConnection();
        return array_map('intval', $connection->fetchCol(
            $connection->select()->from($this->table('admin_user'), ['user_id'])
        ));
    }

    /**
     * @return int[]
     */
    public function getCustomerIdsAfter(int $lastId, int $limit): array
    {
        $connection = $this->getConnection();
        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->table('customer_entity'), ['entity_id'])
                ->where('entity_id > ?', $lastId)
                ->order('entity_id ASC')
                ->limit($limit)
        ));
    }

    public function countCustomers(): int
    {
        $connection = $this->getConnection();
        return (int)$connection->fetchOne(
            $connection->select()->from($this->table('customer_entity'), [new Expression('COUNT(*)')])
        );
    }

    public function countCustomerJwtRevoked(): int
    {
        if (!$this->jwtTableExists()) {
            return 0;
        }
        $connection = $this->getConnection();
        return (int)$connection->fetchOne(
            $connection->select()
                ->from($this->table('jwt_auth_revoked'), [new Expression('COUNT(*)')])
                ->where('user_type_id = ?', self::USER_TYPE_CUSTOMER)
        );
    }

    public function jwtTableExists(): bool
    {
        if ($this->jwtTableExists === null) {
            $this->jwtTableExists = (bool)$this->getConnection()->isTableExists($this->table('jwt_auth_revoked'));
        }
        return $this->jwtTableExists;
    }

    /**
     * Current items the scan compares with the last scan: kind => [ref_id => label].
     *
     * @return array<string, array<int, string>>
     */
    public function getWatchedItems(): array
    {
        $connection = $this->getConnection();
        $items = ['integration' => [], 'integration_token' => [], 'admin_token' => [], 'full_access' => []];
        $names = [];
        foreach ($connection->fetchAll(
            $connection->select()->from($this->table('integration'), ['integration_id', 'name', 'consumer_id'])
        ) as $row) {
            $items['integration'][(int)$row['integration_id']] = (string)$row['name'];
            $names[(int)$row['integration_id']] = (string)$row['name'];
        }
        foreach ($connection->fetchAll(
            $this->getTokenSelect(self::OWNER_INTEGRATION)->where('t.type = ?', 'access')->where('t.revoked = ?', 0)
        ) as $row) {
            $items['integration_token'][(int)$row['entity_id']] = (string)($row['integration_name'] ?? ('consumer ' . $row['consumer_id']));
        }
        foreach ($connection->fetchAll(
            $this->getTokenSelect(self::OWNER_ADMIN)->where('t.type = ?', 'access')->where('t.revoked = ?', 0)
        ) as $row) {
            $items['admin_token'][(int)$row['entity_id']] = (string)($row['admin_username'] ?? ('admin ID ' . $row['admin_id']));
        }
        foreach ($this->getFullAccessIntegrationIds() as $id) {
            $items['full_access'][$id] = $names[$id] ?? ('integration ID ' . $id);
        }
        return $items;
    }

    public function getStaleCutoff(): string
    {
        return gmdate('Y-m-d H:i:s', time() - $this->config->getStaleDays() * 86400);
    }

    private function getTokenSelect(string $owner): Select
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from(
                ['t' => $this->table('oauth_token')],
                ['entity_id', 'type', 'user_type', 'admin_id', 'customer_id', 'consumer_id', 'revoked', 'authorized', 'created_at']
            )
            ->joinLeft(['a' => $this->table('admin_user')], 'a.user_id = t.admin_id', ['admin_username' => 'username'])
            ->joinLeft(['c' => $this->table('customer_entity')], 'c.entity_id = t.customer_id', ['customer_email' => 'email'])
            ->joinLeft(['i' => $this->table('integration')], 'i.consumer_id = t.consumer_id', ['integration_name' => 'name']);
        if ($owner === self::OWNER_INTEGRATION) {
            $select->where(
                't.user_type = ' . self::USER_TYPE_INTEGRATION
                . ' OR (t.user_type IS NULL AND t.consumer_id IS NOT NULL)'
            );
        } elseif ($owner === self::OWNER_ADMIN) {
            $select->where('t.user_type = ?', self::USER_TYPE_ADMIN);
        } elseif ($owner === self::OWNER_CUSTOMER) {
            $select->where('t.user_type = ?', self::USER_TYPE_CUSTOMER);
        }
        return $select;
    }

    /**
     * @return array<string, array<string, mixed>> consumer_id => token row
     */
    private function getIntegrationAccessTokens(): array
    {
        $connection = $this->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->table('oauth_token'), ['entity_id', 'consumer_id', 'revoked', 'created_at'])
                ->where('consumer_id IS NOT NULL')
                ->where('type = ?', 'access')
                ->order('entity_id ASC')
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['consumer_id']] = $row;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function ownerType(array $row): string
    {
        $userType = $row['user_type'] === null ? null : (int)$row['user_type'];
        if ($userType === self::USER_TYPE_ADMIN) {
            return self::OWNER_ADMIN;
        }
        if ($userType === self::USER_TYPE_CUSTOMER) {
            return self::OWNER_CUSTOMER;
        }
        return self::OWNER_INTEGRATION;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function ownerLabel(array $row): string
    {
        $type = $this->ownerType($row);
        if ($type === self::OWNER_ADMIN) {
            return $row['admin_username'] !== null ? (string)$row['admin_username'] : ('admin ID ' . $row['admin_id']);
        }
        if ($type === self::OWNER_CUSTOMER) {
            return $row['customer_email'] !== null ? (string)$row['customer_email'] : ('customer ID ' . $row['customer_id']);
        }
        return $row['integration_name'] !== null ? (string)$row['integration_name'] : ('consumer ID ' . $row['consumer_id']);
    }

    private function getConnection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }
}

<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\ViewModel;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Mconnect\ApiTokenAudit\Model\AuditLog;
use Mconnect\ApiTokenAudit\Model\Config;
use Mconnect\ApiTokenAudit\Model\TokenRepository;
use Mconnect\ApiTokenAudit\Model\TokenRevoker;

class Audit implements ArgumentInterface
{
    public const PAGE_SIZE = 50;

    /** @var TokenRepository */
    private $repository;

    /** @var TokenRevoker */
    private $revoker;

    /** @var AuditLog */
    private $auditLog;

    /** @var Config */
    private $config;

    /** @var RequestInterface */
    private $request;

    /** @var UrlInterface */
    private $urlBuilder;

    /** @var TimezoneInterface */
    private $timezone;

    /** @var AuthorizationInterface */
    private $authorization;

    /** @var FormKey */
    private $formKey;

    /** @var int|null */
    private $tokenTotal;

    public function __construct(
        TokenRepository $repository,
        TokenRevoker $revoker,
        AuditLog $auditLog,
        Config $config,
        RequestInterface $request,
        UrlInterface $urlBuilder,
        TimezoneInterface $timezone,
        AuthorizationInterface $authorization,
        FormKey $formKey
    ) {
        $this->repository = $repository;
        $this->revoker = $revoker;
        $this->auditLog = $auditLog;
        $this->config = $config;
        $this->request = $request;
        $this->urlBuilder = $urlBuilder;
        $this->timezone = $timezone;
        $this->authorization = $authorization;
        $this->formKey = $formKey;
    }

    public function isEnabled(): bool
    {
        return $this->config->isEnabled();
    }

    public function isRevokeEnabled(): bool
    {
        return $this->config->isRevokeEnabled();
    }

    public function canRevoke(): bool
    {
        return $this->config->isRevokeEnabled() && $this->authorization->isAllowed('Mconnect_ApiTokenAudit::revoke');
    }

    public function getStaleDays(): int
    {
        return $this->config->getStaleDays();
    }

    /**
     * @return array<string, int>
     */
    public function getSummary(): array
    {
        return $this->repository->getSummary();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getIntegrations(): array
    {
        return $this->repository->getIntegrations();
    }

    public function getOwnerFilter(): string
    {
        $value = (string)$this->request->getParam('owner', '');
        $allowed = [
            TokenRepository::OWNER_INTEGRATION,
            TokenRepository::OWNER_ADMIN,
            TokenRepository::OWNER_CUSTOMER,
        ];
        return in_array($value, $allowed, true) ? $value : TokenRepository::OWNER_ALL;
    }

    /**
     * @return array<string, \Magento\Framework\Phrase>
     */
    public function getOwnerOptions(): array
    {
        return [
            TokenRepository::OWNER_ALL => __('All'),
            TokenRepository::OWNER_INTEGRATION => __('Integrations'),
            TokenRepository::OWNER_ADMIN => __('Admin users'),
            TokenRepository::OWNER_CUSTOMER => __('Customers'),
        ];
    }

    public function getTokenTotal(): int
    {
        if ($this->tokenTotal === null) {
            $this->tokenTotal = $this->repository->countTokens($this->getOwnerFilter());
        }
        return $this->tokenTotal;
    }

    public function getLastPage(): int
    {
        return max(1, (int)ceil($this->getTokenTotal() / self::PAGE_SIZE));
    }

    public function getCurrentPage(): int
    {
        $page = (int)$this->request->getParam('p', 1);
        if ($page < 1) {
            return 1;
        }
        $last = $this->getLastPage();
        return $page > $last ? $last : $page;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTokens(): array
    {
        return $this->repository->getTokens($this->getOwnerFilter(), $this->getCurrentPage(), self::PAGE_SIZE);
    }

    public function getPageUrl(int $page, ?string $owner = null): string
    {
        $owner = $owner === null ? $this->getOwnerFilter() : $owner;
        $params = ['p' => $page];
        if ($owner !== '') {
            $params['owner'] = $owner;
        }
        return $this->urlBuilder->getUrl('mconnect_tokenaudit/audit/index', ['_query' => $params, '_fragment' => 'tokens']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAdminUsers(): array
    {
        return $this->repository->getAdminUsers();
    }

    public function jwtTableExists(): bool
    {
        return $this->repository->jwtTableExists();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCustomerQueue(): ?array
    {
        return $this->revoker->getCustomerQueue();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecentLog(): array
    {
        return $this->auditLog->getRecent(20);
    }

    public function getRevokeUrl(): string
    {
        return $this->urlBuilder->getUrl('mconnect_tokenaudit/audit/revoke');
    }

    public function getRevokeAdminUrl(): string
    {
        return $this->urlBuilder->getUrl('mconnect_tokenaudit/audit/revokeadmin');
    }

    public function getRevokeCustomerUrl(): string
    {
        return $this->urlBuilder->getUrl('mconnect_tokenaudit/audit/revokecustomer');
    }

    public function getConfigUrl(): string
    {
        return $this->urlBuilder->getUrl('adminhtml/system_config/edit', ['section' => 'mconnect_api_token_audit']);
    }

    public function getIntegrationsUrl(): string
    {
        return $this->urlBuilder->getUrl('adminhtml/integration/index');
    }

    public function getFormKey(): string
    {
        return (string)$this->formKey->getFormKey();
    }

    public function getStatusLabel(int $status): string
    {
        if ($status === TokenRepository::STATUS_ACTIVE) {
            return (string)__('Active');
        }
        if ($status === TokenRepository::STATUS_RECREATED) {
            return (string)__('Reset');
        }
        return (string)__('Inactive');
    }

    public function getSetupLabel(int $setupType): string
    {
        return $setupType === 1 ? (string)__('Config file') : (string)__('Admin');
    }

    public function getOwnerTypeLabel(string $ownerType): string
    {
        $options = $this->getOwnerOptions();
        if ($ownerType === TokenRepository::OWNER_INTEGRATION) {
            return (string)__('Integration');
        }
        if ($ownerType === TokenRepository::OWNER_ADMIN) {
            return (string)__('Admin user');
        }
        if ($ownerType === TokenRepository::OWNER_CUSTOMER) {
            return (string)__('Customer');
        }
        return (string)$options[TokenRepository::OWNER_ALL];
    }

    public function isWarningFlag(string $flag): bool
    {
        return $flag !== TokenRepository::FLAG_REVOKED;
    }

    public function formatDate(?string $utc): string
    {
        if (!$utc) {
            return '';
        }
        try {
            return (string)$this->timezone->formatDateTime(
                new \DateTime($utc, new \DateTimeZone('UTC')),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT
            );
        } catch (\Throwable $e) {
            return $utc . ' UTC';
        }
    }

    /**
     * @param int|string|null $timestamp
     */
    public function formatTimestamp($timestamp): string
    {
        if ($timestamp === null || $timestamp === '' || (int)$timestamp <= 0) {
            return '';
        }
        return $this->formatDate(gmdate('Y-m-d H:i:s', (int)$timestamp));
    }
}

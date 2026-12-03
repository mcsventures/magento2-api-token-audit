<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * API tokens are global, so every value is read at default scope.
 */
class Config
{
    private const PREFIX = 'mconnect_api_token_audit/';
    private const XML_PATH_GENERAL_EMAIL = 'trans_email/ident_general/email';

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'general/enabled');
    }

    public function isAlertEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(self::PREFIX . 'alert/enabled');
    }

    public function isRevokeEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'revoke/enabled');
    }

    public function getStaleDays(): int
    {
        return $this->positiveInt('general/stale_days', 180);
    }

    public function getRetentionDays(): int
    {
        return $this->positiveInt('log/retention_days', 365);
    }

    /**
     * @return string[] lower-case names
     */
    public function getKnownIntegrations(): array
    {
        $result = [];
        $lines = preg_split('/[\r\n]+/', (string)$this->scopeConfig->getValue(self::PREFIX . 'general/known_integrations'));
        foreach ($lines ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $result[] = mb_strtolower($line);
            }
        }
        return array_values(array_unique($result));
    }

    public function getSenderIdentity(): string
    {
        $value = trim((string)$this->scopeConfig->getValue(self::PREFIX . 'alert/sender'));
        return $value !== '' ? $value : 'general';
    }

    /**
     * @return string[]
     */
    public function getRecipients(): array
    {
        $result = [];
        foreach (explode(',', (string)$this->scopeConfig->getValue(self::PREFIX . 'alert/recipients')) as $email) {
            $email = trim($email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $result[] = $email;
            }
        }
        if (!$result) {
            $fallback = trim((string)$this->scopeConfig->getValue(self::XML_PATH_GENERAL_EMAIL));
            if ($fallback !== '' && filter_var($fallback, FILTER_VALIDATE_EMAIL)) {
                $result[] = $fallback;
            }
        }
        return array_values(array_unique($result));
    }

    private function positiveInt(string $path, int $default): int
    {
        $value = (int)$this->scopeConfig->getValue(self::PREFIX . $path);
        return $value > 0 ? $value : $default;
    }
}

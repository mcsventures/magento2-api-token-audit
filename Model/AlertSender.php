<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Model;

use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Model\Store;
use Psr\Log\LoggerInterface;

class AlertSender
{
    public const TEMPLATE_NEW_ITEMS = 'mconnect_api_token_audit_new_items';

    /** @var TransportBuilder */
    private $transportBuilder;

    /** @var Config */
    private $config;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(TransportBuilder $transportBuilder, Config $config, LoggerInterface $logger)
    {
        $this->transportBuilder = $transportBuilder;
        $this->config = $config;
        $this->logger = $logger;
    }

    /**
     * @param string[] $lines one line per new item
     */
    public function sendNewItems(array $lines): bool
    {
        $recipients = $this->config->getRecipients();
        if (!$recipients) {
            $this->logger->warning('No alert recipient configured and no General Contact email set');
            return false;
        }
        try {
            $this->transportBuilder
                ->setTemplateIdentifier(self::TEMPLATE_NEW_ITEMS)
                ->setTemplateOptions([
                    'area' => FrontNameResolver::AREA_CODE,
                    'store' => Store::DEFAULT_STORE_ID,
                ])
                ->setTemplateVars([
                    'count' => (string)count($lines),
                    'items' => implode("\n", $lines),
                ])
                ->setFromByScope($this->config->getSenderIdentity(), Store::DEFAULT_STORE_ID);
            foreach ($recipients as $email) {
                $this->transportBuilder->addTo($email);
            }
            $this->transportBuilder->getTransport()->sendMessage();
            $this->logger->info('Alert email sent', ['items' => count($lines), 'to' => implode(',', $recipients)]);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Alert email failed: ' . $e->getMessage());
            return false;
        }
    }
}

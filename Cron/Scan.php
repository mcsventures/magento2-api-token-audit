<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Cron;

use Mconnect\ApiTokenAudit\Model\Config;
use Mconnect\ApiTokenAudit\Model\Scanner;
use Psr\Log\LoggerInterface;

class Scan
{
    /** @var Config */
    private $config;

    /** @var Scanner */
    private $scanner;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(Config $config, Scanner $scanner, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->scanner = $scanner;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }
        try {
            $this->scanner->scan();
        } catch (\Throwable $e) {
            $this->logger->error('API token scan failed: ' . $e->getMessage());
        }
    }
}

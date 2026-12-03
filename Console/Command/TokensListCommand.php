<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Console\Command;

use Magento\Framework\Console\Cli;
use Mconnect\ApiTokenAudit\Model\TokenRepository;
use Mconnect\ApiTokenAudit\Model\TokenRevoker;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * bin/magento mconnect:tokens:list [--owner=] [--format=table|json] [--revoke-token=ID] [--revoke-admin] [--revoke-customers] [--force]
 *
 * Without a revoke option it only reads. Revoke options ask for confirmation unless --force is given.
 */
class TokensListCommand extends Command
{
    private const OPTION_FORMAT = 'format';
    private const OPTION_OWNER = 'owner';
    private const OPTION_LIMIT = 'limit';
    private const OPTION_REVOKE_TOKEN = 'revoke-token';
    private const OPTION_REVOKE_ADMIN = 'revoke-admin';
    private const OPTION_REVOKE_CUSTOMERS = 'revoke-customers';
    private const OPTION_FORCE = 'force';

    /** @var TokenRepository */
    private $repository;

    /** @var TokenRevoker */
    private $revoker;

    public function __construct(TokenRepository $repository, TokenRevoker $revoker, ?string $name = null)
    {
        $this->repository = $repository;
        $this->revoker = $revoker;
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('mconnect:tokens:list')
            ->setDescription('Lists API integrations and stored OAuth tokens with flags; can revoke admin, customer or single tokens.')
            ->addOption(self::OPTION_FORMAT, null, InputOption::VALUE_REQUIRED, 'Output format: table or json', 'table')
            ->addOption(self::OPTION_OWNER, null, InputOption::VALUE_REQUIRED, 'Stored tokens owner: all, integration, admin or customer', 'all')
            ->addOption(self::OPTION_LIMIT, null, InputOption::VALUE_REQUIRED, 'Maximum stored tokens to list', '200')
            ->addOption(self::OPTION_REVOKE_TOKEN, null, InputOption::VALUE_REQUIRED, 'Revoke one stored token by its oauth_token ID')
            ->addOption(self::OPTION_REVOKE_ADMIN, null, InputOption::VALUE_NONE, 'Revoke every admin API token (JWT and stored)')
            ->addOption(self::OPTION_REVOKE_CUSTOMERS, null, InputOption::VALUE_NONE, 'Revoke every customer API token (JWT and stored), runs to the end')
            ->addOption(self::OPTION_FORCE, 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $revokeToken = (int)$input->getOption(self::OPTION_REVOKE_TOKEN);
        $revokeAdmin = (bool)$input->getOption(self::OPTION_REVOKE_ADMIN);
        $revokeCustomers = (bool)$input->getOption(self::OPTION_REVOKE_CUSTOMERS);
        if ($revokeToken > 0 || $revokeAdmin || $revokeCustomers) {
            return $this->runRevoke($input, $output, $revokeToken, $revokeAdmin, $revokeCustomers);
        }

        $format = strtolower((string)$input->getOption(self::OPTION_FORMAT));
        if (!in_array($format, ['table', 'json'], true)) {
            $output->writeln('<error>Unknown format "' . $format . '". Use table or json.</error>');
            return Cli::RETURN_FAILURE;
        }
        $owner = strtolower((string)$input->getOption(self::OPTION_OWNER));
        if ($owner === 'all') {
            $owner = TokenRepository::OWNER_ALL;
        }
        $owners = [
            TokenRepository::OWNER_ALL,
            TokenRepository::OWNER_INTEGRATION,
            TokenRepository::OWNER_ADMIN,
            TokenRepository::OWNER_CUSTOMER,
        ];
        if (!in_array($owner, $owners, true)) {
            $output->writeln('<error>Unknown owner. Use all, integration, admin or customer.</error>');
            return Cli::RETURN_FAILURE;
        }
        $limit = max(1, (int)$input->getOption(self::OPTION_LIMIT));

        $summary = $this->repository->getSummary();
        $integrations = $this->repository->getIntegrations();
        $tokens = $this->repository->getTokens($owner, 1, $limit);
        $tokenTotal = $this->repository->countTokens($owner);
        $admins = $this->repository->getAdminUsers();

        if ($format === 'json') {
            $output->writeln((string)json_encode([
                'summary' => $summary,
                'integrations' => $integrations,
                'stored_tokens_total' => $tokenTotal,
                'stored_tokens' => $tokens,
                'admin_jwt_revoked_before' => $admins,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return Cli::RETURN_SUCCESS;
        }

        $output->writeln('<info>Integrations</info>');
        $table = new Table($output);
        $table->setHeaders(['ID', 'Name', 'Status', 'Created (UTC)', 'Endpoint', 'Token ID', 'Token created (UTC)', 'Flags']);
        foreach ($integrations as $row) {
            $table->addRow([
                $row['integration_id'],
                $row['name'],
                $this->statusLabel((int)$row['status']),
                $row['created_at'],
                (string)$row['endpoint'],
                (string)$row['token_id'],
                (string)$row['token_created_at'],
                implode(', ', $row['flags']),
            ]);
        }
        $table->render();

        $output->writeln('');
        $output->writeln(sprintf('<info>Stored tokens (oauth_token), showing %d of %d</info>', count($tokens), $tokenTotal));
        $table = new Table($output);
        $table->setHeaders(['Token ID', 'Type', 'Owner type', 'Owner', 'Created (UTC)', 'Flags']);
        foreach ($tokens as $row) {
            $table->addRow([
                $row['entity_id'],
                $row['type'],
                $row['owner_type'],
                $row['owner'],
                $row['created_at'],
                implode(', ', $row['flags']),
            ]);
        }
        $table->render();

        $output->writeln('');
        $output->writeln('<info>Admin JWTs (not stored; Magento refuses tokens issued before the time shown)</info>');
        $table = new Table($output);
        $table->setHeaders(['Admin ID', 'Username', 'Active', 'Refused if issued before (UTC)']);
        foreach ($admins as $row) {
            $table->addRow([
                $row['user_id'],
                $row['username'],
                (int)$row['is_active'] === 1 ? 'yes' : 'no',
                $row['revoke_before'] ? gmdate('Y-m-d H:i:s', (int)$row['revoke_before']) : 'never revoked',
            ]);
        }
        $table->render();
        $output->writeln(sprintf(
            'Integrations: %d (%d full access, %d flagged). Live stored tokens: %d integration, %d admin, %d customer. Customers with a JWT revoke time: %d.',
            $summary['integrations'],
            $summary['integrations_full_access'],
            $summary['integrations_flagged'],
            $summary['live_integration_tokens'],
            $summary['live_admin_tokens'],
            $summary['live_customer_tokens'],
            $summary['customer_jwt_revoked']
        ));
        return Cli::RETURN_SUCCESS;
    }

    private function runRevoke(
        InputInterface $input,
        OutputInterface $output,
        int $tokenId,
        bool $admin,
        bool $customers
    ): int {
        $what = [];
        if ($tokenId > 0) {
            $what[] = 'stored token ID ' . $tokenId;
        }
        if ($admin) {
            $what[] = 'every admin API token';
        }
        if ($customers) {
            $what[] = 'every customer API token';
        }
        if (!$input->getOption(self::OPTION_FORCE)) {
            $helper = $this->getHelper('question');
            $question = new ConfirmationQuestion(
                'Revoke ' . implode(', ', $what) . '? Systems that use these tokens stop working. [y/N] ',
                false
            );
            if (!$helper->ask($input, $output, $question)) {
                $output->writeln('Nothing revoked.');
                return Cli::RETURN_FAILURE;
            }
        }

        $result = Cli::RETURN_SUCCESS;
        if ($tokenId > 0) {
            if ($this->revoker->revokeToken($tokenId, 'cli')) {
                $output->writeln(sprintf('<info>Token ID %d revoked.</info>', $tokenId));
            } else {
                $output->writeln(sprintf('<comment>Token ID %d does not exist or was already revoked.</comment>', $tokenId));
                $result = Cli::RETURN_FAILURE;
            }
        }
        if ($admin) {
            $counts = $this->revoker->revokeAllAdmin('cli');
            $output->writeln(sprintf(
                '<info>Admin tokens revoked: JWTs for %d admin users (%d failed), %d stored admin tokens.</info>',
                $counts['admins'],
                $counts['failed'],
                $counts['stored']
            ));
            if ($counts['failed'] > 0) {
                $result = Cli::RETURN_FAILURE;
            }
        }
        if ($customers) {
            $counts = $this->revoker->revokeAllCustomersNow('cli', function (int $done, int $total) use ($output): void {
                $output->writeln(sprintf('  %d of %d customers', $done, $total));
            });
            $output->writeln(sprintf(
                '<info>Customer tokens revoked: %d stored tokens, JWTs for %d customers (%d failed).</info>',
                $counts['stored'],
                $counts['customers'],
                $counts['failed']
            ));
            if ($counts['failed'] > 0) {
                $result = Cli::RETURN_FAILURE;
            }
        }
        return $result;
    }

    private function statusLabel(int $status): string
    {
        if ($status === TokenRepository::STATUS_ACTIVE) {
            return 'Active';
        }
        if ($status === TokenRepository::STATUS_RECREATED) {
            return 'Reset';
        }
        return 'Inactive';
    }
}

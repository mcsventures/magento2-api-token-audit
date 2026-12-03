<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Controller\Adminhtml\Audit;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Mconnect\ApiTokenAudit\Model\Config;
use Mconnect\ApiTokenAudit\Model\TokenRevoker;

/**
 * POST only. The backend validates the form key for every POST (Magento\Backend\App\AbstractAction::_processUrlKeys);
 * it is checked again here. Revoke actions also need the Revoke Actions setting.
 */
abstract class AbstractRevoke extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Mconnect_ApiTokenAudit::revoke';

    /** @var Config */
    protected $config;

    /** @var TokenRevoker */
    protected $revoker;

    public function __construct(Context $context, Config $config, TokenRevoker $revoker)
    {
        parent::__construct($context);
        $this->config = $config;
        $this->revoker = $revoker;
    }

    public function execute(): ResultInterface
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $redirect->setPath('*/*/index');
        if (!$this->_formKeyValidator->validate($this->getRequest())) {
            $this->messageManager->addErrorMessage(__('Invalid form key. Reload the page and try again.'));
            return $redirect;
        }
        if (!$this->config->isRevokeEnabled()) {
            $this->messageManager->addErrorMessage(
                __('Revoke actions are off. Turn them on in Stores > Configuration > M-Connect Media > API Token Audit > Revoke Actions.')
            );
            return $redirect;
        }
        try {
            $this->revoke();
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('Revoke failed: %1', $e->getMessage()));
        }
        return $redirect;
    }

    abstract protected function revoke(): void;

    protected function getActor(): string
    {
        $user = $this->_auth->getUser();
        return $user ? 'admin:' . (string)$user->getUserName() : 'admin';
    }
}

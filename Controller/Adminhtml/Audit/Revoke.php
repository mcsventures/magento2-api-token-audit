<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Controller\Adminhtml\Audit;

class Revoke extends AbstractRevoke
{
    protected function revoke(): void
    {
        $tokenId = (int)$this->getRequest()->getParam('token_id');
        if ($tokenId <= 0) {
            $this->messageManager->addErrorMessage(__('No token selected.'));
            return;
        }
        if ($this->revoker->revokeToken($tokenId, $this->getActor())) {
            $this->messageManager->addSuccessMessage(__('Token ID %1 is revoked. Calls that use it are now refused.', $tokenId));
        } else {
            $this->messageManager->addNoticeMessage(__('Token ID %1 does not exist or was already revoked.', $tokenId));
        }
    }
}

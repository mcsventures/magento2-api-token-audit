<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Controller\Adminhtml\Audit;

class RevokeCustomer extends AbstractRevoke
{
    protected function revoke(): void
    {
        if ($this->revoker->getCustomerQueue() !== null) {
            $this->messageManager->addNoticeMessage(__('A customer token revoke is already running. Wait for it to finish.'));
            return;
        }
        $result = $this->revoker->queueCustomerRevoke($this->getActor());
        $this->messageManager->addSuccessMessage(__(
            '%1 stored customer tokens revoked. JWT revocation for %2 customers is queued and runs in cron batches every 5 minutes.',
            $result['stored'],
            $result['customers']
        ));
    }
}

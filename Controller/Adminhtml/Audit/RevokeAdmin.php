<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Controller\Adminhtml\Audit;

class RevokeAdmin extends AbstractRevoke
{
    protected function revoke(): void
    {
        $result = $this->revoker->revokeAllAdmin($this->getActor());
        $this->messageManager->addSuccessMessage(__(
            'Admin API tokens revoked: JWTs for %1 admin users, %2 stored admin tokens. Admin panel sessions are not affected.',
            $result['admins'],
            $result['stored']
        ));
        if ($result['failed'] > 0) {
            $this->messageManager->addErrorMessage(__(
                '%1 admin users could not be revoked. See var/log/api_token_audit.log.',
                $result['failed']
            ));
        }
    }
}

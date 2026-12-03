<?php
declare(strict_types=1);

namespace Mconnect\ApiTokenAudit\Controller\Adminhtml\Audit;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Mconnect_ApiTokenAudit::audit';

    public function execute(): ResultInterface
    {
        /** @var \Magento\Backend\Model\View\Result\Page $resultPage */
        $resultPage = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $resultPage->setActiveMenu('Mconnect_ApiTokenAudit::audit');
        $resultPage->getConfig()->getTitle()->prepend(__('API Token Audit'));
        return $resultPage;
    }
}

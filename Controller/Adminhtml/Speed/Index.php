<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Controller\Adminhtml\Speed;

use DuoLabs\LeggerioConnector\Model\ConsentSync;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;

/**
 * Duo Labs > Leggerio > Page Speed (also Reports > Leggerio > Page Speed).
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'DuoLabs_LeggerioReports::speed';

    /**
     * Constructor.
     *
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param ConsentSync|null $consentSync Connector 0.8.0: the consent in effect is taken over before the report shows
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly ?ConsentSync $consentSync = null,
        private readonly ?LoggerInterface $logger = null
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Page
    {
        /** @var Page $page */
        try {
            // Like opening the module's settings: at most ConsentSync::ADMIN_TIMEOUT seconds, one call if no answer.
            $this->consentSync?->sync(ConsentSync::ADMIN_TIMEOUT);
        } catch (\Throwable $e) {
            $this->logger?->error('Leggerio Reports: consent not synced: ' . $e->getMessage());
        }
        $page = $this->pageFactory->create();
        $page->setActiveMenu('DuoLabs_LeggerioReports::speed');
        $page->getConfig()->getTitle()->prepend(__('Page Speed'));

        return $page;
    }
}

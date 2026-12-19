<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Controller\Adminhtml\Speed;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\ApiClient;
use DuoLabs\LeggerioReports\Model\MeasurementParser;
use DuoLabs\LeggerioReports\Model\MeasurementSync;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * "Measure again" button of the Page Speed report. POST only; the form key is validated by the backend action
 * base class (CSRF). Asks the service for new measurements and pulls the ones that are already there. Without the
 * client's consent to lab measurements (Connector 0.8.0) nothing is asked and the admin is told where to switch them
 * on.
 */
class Measure extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'DuoLabs_LeggerioReports::measure';

    /**
     * Constructor.
     *
     * @param Context $context
     * @param ApiClientInterface $apiClient
     * @param MeasurementSync $sync
     */
    public function __construct(
        Context $context,
        private readonly ApiClientInterface $apiClient,
        private readonly MeasurementSync $sync
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $result = $this->apiClient->requestMeasurements();
        if ($result->isSuccess()) {
            $data = $result->getData();
            $pages = is_numeric($data['pages'] ?? null) ? (int)$data['pages'] : (int)($data['accepted'] ?? 0);
            $this->messageManager->addSuccessMessage(
                $pages > 0
                    ? __(
                        // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
                        'Measurement of %1 page(s) was requested. Each takes about 2-3 minutes; results appear in the report within 5 minutes after that.',
                        $pages
                    )
                    : __('New measurements were requested. They appear in the report as the service finishes them.')
            );
            try {
                $this->sync->run();
            } catch (\Throwable $e) {
                $this->messageManager->addErrorMessage(
                    __('Stored measurements could not be updated: %1', $e->getMessage())
                );
            }
        } elseif (($result->getData()['error'] ?? null) === ApiClient::ERROR_MEASURE_CONSENT_OFF) {
            // Switched off in this shop (no request sent) or on the service (409, e.g. in the Leggerio dashboard).
            $this->messageManager->addNoticeMessage(
                __(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable phrase, kept whole for i18n
                    'Lab measurements are switched off, so nothing was requested. Switch them on in Stores > Configuration > Leggerio > Page Speed Service > Field Data, Lab Measurements and Split Test > Lab Measurements, or on the site page of the Leggerio dashboard.'
                )
            );
        } elseif ($result->getHttpStatus() === 404) {
            $this->messageManager->addNoticeMessage(
                __('The Leggerio service does not provide measurements for this site yet.')
            );
        } else {
            $this->messageManager->addErrorMessage(
                __('The measurement request failed. Check the service URL and API key; details are in the log.')
            );
        }

        /** @var Redirect $redirect */
        $redirect = $this->resultRedirectFactory->create();

        return $redirect->setPath('greenlight_reports/speed', $this->filters());
    }

    /**
     * Keep the report filters the button was pressed with.
     *
     * @return array<string, string>
     */
    private function filters(): array
    {
        $params = [];
        foreach (['device', 'period', 'store', 'source'] as $name) {
            $value = $this->getRequest()->getParam($name);
            if (!is_string($value) || !preg_match('/^[a-z0-9]{1,16}$/', $value)) {
                continue;
            }
            // Only a known lab: the report must never fall back to another source than the one asked for.
            if ($name === 'source' && !in_array($value, MeasurementParser::SOURCES, true)) {
                continue;
            }
            $params[$name] = $value;
        }

        return $params;
    }
}

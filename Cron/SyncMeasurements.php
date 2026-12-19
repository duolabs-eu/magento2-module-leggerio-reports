<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Cron;

use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioReports\Model\MeasurementSync;
use Psr\Log\LoggerInterface;

/**
 * Hourly: pulls new measurements from the service (cron group "greenlight").
 */
class SyncMeasurements
{
    /**
     * Constructor.
     *
     * @param Config $config
     * @param MeasurementSync $sync
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly MeasurementSync $sync,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Execute.
     *
     * @return void
     */
    public function execute(): void
    {
        if (!$this->config->isEnabled() || !$this->config->isConfigured()) {
            return;
        }
        try {
            $result = $this->sync->run();
            // A service without measurements answers 404 every hour; that is not worth a log line each time.
            if ($result['error'] !== null && !$result['unsupported']) {
                $this->logger->warning('Leggerio Reports: measurements were not synced: ' . $result['error']);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio Reports: sync failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}

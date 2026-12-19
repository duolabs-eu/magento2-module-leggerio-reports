<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Cron;

use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioReports\Model\RumSync;
use DuoLabs\LeggerioReports\Model\SyncState;
use Psr\Log\LoggerInterface;

/**
 * Hourly: pulls field data rows from the service (cron group "greenlight").
 */
class SyncRum
{
    /**
     * Constructor.
     *
     * @param Config $config
     * @param RumSync $sync
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly RumSync $sync,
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
            // "Not offered by the service" (404) and "not in the plan" (402) are states, not errors.
            if ($result['status'] === SyncState::ERROR) {
                $this->logger->warning('Leggerio Reports: field data was not synced: ' . $result['error']);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio Reports: field data sync failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}

<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Cron;

use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioReports\Model\BenchmarkSync;
use DuoLabs\LeggerioReports\Model\SyncState;
use Psr\Log\LoggerInterface;

/**
 * Hourly check (cron group "greenlight"): pulls the competitor benchmark when BenchmarkSync::isDue() (once a day,
 * when the service's next update has passed, or an hour after a failed pull).
 */
class SyncBenchmark
{
    /**
     * Constructor.
     *
     * @param Config $config
     * @param BenchmarkSync $sync
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly BenchmarkSync $sync,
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
            if (!$this->sync->isDue()) {
                return;
            }
            $result = $this->sync->run();
            // "Not offered by the service" (404) and "not in the plan" (402) are states, not errors.
            if ($result['status'] === SyncState::ERROR) {
                $this->logger->warning('Leggerio Reports: benchmark was not synced: ' . $result['error']);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio Reports: benchmark sync failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}

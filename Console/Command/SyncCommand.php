<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Console\Command;

use DuoLabs\LeggerioReports\Model\BenchmarkSync;
use DuoLabs\LeggerioReports\Model\MeasurementSync;
use DuoLabs\LeggerioReports\Model\RumSync;
use DuoLabs\LeggerioReports\Model\SyncState;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:reports:sync — measurements, field data and the competitor benchmark, by hand.
 */
class SyncCommand extends Command
{
    /**
     * Constructor.
     *
     * @param MeasurementSync $sync
     * @param RumSync $rumSync
     * @param BenchmarkSync $benchmarkSync
     * @param string|null $name
     */
    public function __construct(
        private readonly MeasurementSync $sync,
        private readonly RumSync $rumSync,
        private readonly BenchmarkSync $benchmarkSync,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:reports:sync')
            ->setDescription(
                'Pull page speed measurements, field data and the competitor benchmark from the Leggerio service'
            );
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failed = false;
        $result = $this->sync->run();
        $output->writeln(sprintf('measurements: imported %d', $result['imported']));
        if ($result['error'] !== null) {
            $output->writeln($result['unsupported']
                ? '<comment>  The Leggerio service does not provide measurements for this site.</comment>'
                : '<error>  ' . $result['error'] . '</error>');
            $failed = $failed || !$result['unsupported'];
        }
        foreach (['field data' => $this->rumSync, 'benchmark' => $this->benchmarkSync] as $label => $sync) {
            $result = $sync->run();
            $output->writeln(sprintf('%s: imported %d', $label, $result['imported']));
            $message = match ($result['status']) {
                SyncState::UNSUPPORTED => '<comment>  Not offered by this Leggerio service.</comment>',
                SyncState::PLAN_REQUIRED => '<comment>  Not included in your plan.</comment>',
                SyncState::ERROR => '<error>  ' . $result['error'] . '</error>',
                default => null,
            };
            if ($message !== null) {
                $output->writeln($message);
            }
            $failed = $failed || $result['status'] === SyncState::ERROR;
        }

        return $failed ? Cli::RETURN_FAILURE : Cli::RETURN_SUCCESS;
    }
}

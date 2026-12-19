<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Console\Command;

use DuoLabs\LeggerioReports\Model\MeasurementRepository;
use DuoLabs\LeggerioReports\Model\MeasurementSync;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:reports:import <file>
 *
 * Loads measurements from a file: a JSON array, or one JSON object per line. Items have the shape the service
 * sends (see MeasurementParser). For measurements taken outside the service, e.g. a manual Lighthouse run.
 */
class ImportCommand extends Command
{
    private const MAX_FILE_BYTES = 20 * 1024 * 1024;

    /**
     * Constructor.
     *
     * @param MeasurementSync $sync
     * @param MeasurementRepository $repository
     * @param string|null $name
     */
    public function __construct(
        private readonly MeasurementSync $sync,
        private readonly MeasurementRepository $repository,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:reports:import')
            ->setDescription('Import page speed measurements from a JSON or JSON-lines file')
            ->addArgument('file', InputArgument::REQUIRED, 'Path to the file');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string)$input->getArgument('file');
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- a local file named by the operator
        if (!is_file($file) || !is_readable($file) || filesize($file) > self::MAX_FILE_BYTES) {
            $output->writeln('<error>The file is missing, unreadable or larger than 20 MB.</error>');

            return Cli::RETURN_FAILURE;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- a local file named by the operator
        $items = $this->decode((string)file_get_contents($file));
        if ($items === null) {
            $output->writeln('<error>The file is neither a JSON array nor JSON lines.</error>');

            return Cli::RETURN_FAILURE;
        }
        $rows = $this->sync->import($items);
        $this->repository->save($rows);
        $output->writeln(sprintf('imported %d of %d', count($rows), count($items)));

        return Cli::RETURN_SUCCESS;
    }

    /**
     * Decode the JSON file.
     *
     * @param string $text
     * @return array<int, mixed>|null
     */
    public function decode(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        if ($text[0] === '[') {
            $data = json_decode($text, true);

            return is_array($data) ? array_values($data) : null;
        }
        $items = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $item = json_decode($line, true);
            if (!is_array($item)) {
                return null;
            }
            $items[] = $item;
        }

        return $items;
    }
}

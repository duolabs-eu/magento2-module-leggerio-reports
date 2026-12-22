<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Setup\Patch\Data;

use DuoLabs\LeggerioReports\Model\MeasurementRepository;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * 0.8.1: measurements of file links (Connector's NonHtmlUrl, e.g. a PDF from the sitemap shown as a CMS page) stored
 * by older versions are deleted once; the sync no longer stores new ones (MeasurementSync::import()).
 */
class DeleteFileMeasurements implements DataPatchInterface
{
    /**
     * @param MeasurementRepository $repository
     */
    public function __construct(private readonly MeasurementRepository $repository)
    {
    }

    /**
     * Delete the stored measurements of file links.
     *
     * @return $this
     */
    public function apply(): self
    {
        $this->repository->deleteNonHtml();

        return $this;
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases(): array
    {
        return [];
    }
}

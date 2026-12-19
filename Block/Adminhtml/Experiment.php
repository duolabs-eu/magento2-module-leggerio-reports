<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Block\Adminhtml;

use Magento\Backend\Block\Template;

/**
 * The "Experiment" section of the Page Speed report (templates/experiment.phtml, 0.7.7): a child of the Speed block,
 * whose period filter and formatting it uses. The numbers come from Speed::getExperiment() (ExperimentReport).
 */
class Experiment extends Template
{
    /**
     * Page Speed block of the page.
     *
     * @return Speed|null The report page block; null when rendered elsewhere
     */
    public function getSpeed(): ?Speed
    {
        $parent = $this->getParentBlock();

        return $parent instanceof Speed ? $parent : null;
    }

    /**
     * "+0.60 to +1.05 points" for an interval of a difference of rates.
     *
     * @param array{0:float,1:float}|null $interval
     */
    public function formatPointsInterval(?array $interval): string
    {
        if ($interval === null) {
            return '';
        }

        return sprintf('%+.2f', $interval[0] * 100) . ' ' . __('to') . ' ' . sprintf('%+.2f', $interval[1] * 100);
    }

    /**
     * "+5.6 % to +47.9 %" for an interval of a lift.
     *
     * @param array{0:float,1:float}|null $interval
     */
    public function formatLiftInterval(?array $interval): string
    {
        if ($interval === null) {
            return '';
        }

        return sprintf('%+.1f %%', $interval[0] * 100) . ' ' . __('to') . ' ' . sprintf('%+.1f %%', $interval[1] * 100);
    }
}

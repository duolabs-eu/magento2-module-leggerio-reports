<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\FlagManager;
use DuoLabs\LeggerioConnector\Model\CopyPurger;
use Psr\Log\LoggerInterface;

/**
 * A copy measured slower than its original is not served any longer.
 *
 * Each imported pair (the same page, device and time, as original and as optimized copy) is compared. When the copy
 * lost more than the allowed score, or shifts its layout clearly more than the original, the page's copies are
 * deleted: visitors get the original page at once, and the page is optimized again (with whatever the service
 * learned since) and measured again by the next round. A shop on trial thus never shows its customers a page that
 * is slower than without the service.
 *
 * Settings: greenlight/report/withdraw_slower (on by default), withdraw_score_drop (points, default 5: Lighthouse
 * varies by a few points between runs), withdraw_cls_rise (default 0.05). The last withdrawals are kept for the report.
 */
class RegressionGuard
{
    public const FLAG = 'greenlight_reports_withdrawn';
    public const KEEP = 30;
    public const XML_ENABLED = 'greenlight/report/withdraw_slower';
    public const XML_SCORE_DROP = 'greenlight/report/withdraw_score_drop';
    public const XML_CLS_RISE = 'greenlight/report/withdraw_cls_rise';
    public const DEFAULT_SCORE_DROP = 5;
    public const DEFAULT_CLS_RISE = 0.05;

    /**
     * Constructor.
     *
     * @param CopyPurger $copyPurger
     * @param FlagManager $flagManager
     * @param ScopeConfigInterface $scopeConfig
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CopyPurger $copyPurger,
        private readonly FlagManager $flagManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Compare the pairs among freshly imported rows and withdraw the copies that are slower.
     *
     * @param array<int,array<string,mixed>> $rows Parsed measurement rows (MeasurementParser)
     * @param int $now
     * @return array<int, array<string, mixed>> The withdrawals made now
     */
    public function check(array $rows, int $now): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        $pairs = [];
        foreach ($rows as $row) {
            // A pair is one source: psi and local scores are not comparable.
            $key = $row['url'] . '|' . $row['device'] . '|' . $row['measured_at'] . '|' . ($row['source'] ?? 'local');
            $pairs[$key][(string)$row['variant']] = $row;
        }
        $withdrawn = [];
        $urls = [];
        foreach ($pairs as $pair) {
            $before = $pair['original'] ?? null;
            $after = $pair['optimized'] ?? null;
            if ($before === null || $after === null) {
                continue;
            }
            $why = $this->reason($before, $after);
            if ($why === null) {
                continue;
            }
            $url = (string)$after['url'];
            $withdrawn[] = [
                'url' => $url,
                'device' => (string)$after['device'],
                'source' => (string)($after['source'] ?? MeasurementParser::SOURCE_LOCAL),
                'reason' => $why,
                'score_before' => $before['score'],
                'score_after' => $after['score'],
                'cls_before' => $before['cls'] ?? null,
                'cls_after' => $after['cls'] ?? null,
                'measured_at' => (string)$after['measured_at'],
                'at' => $now,
            ];
            $urls[$url] = true;
        }
        if ($withdrawn === []) {
            return [];
        }
        try {
            $this->copyPurger->purgeUrls(array_keys($urls));
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio Reports: slower copies could not be withdrawn: ' . $e->getMessage());

            return [];
        }
        foreach ($withdrawn as $w) {
            $this->logger->warning(sprintf(
                'Leggerio Reports: the optimized copy of %s (%s) was slower than the original (%s); '
                . 'it is not served any more and the page will be optimized and measured again.',
                $w['url'],
                $w['device'],
                $w['reason']
            ));
        }
        $this->remember($withdrawn);

        return $withdrawn;
    }

    /**
     * The latest withdrawals, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recent(): array
    {
        $data = $this->flagManager->getFlagData(self::FLAG);

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    /**
     * Why the copy counts as slower, or null.
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @return string|null
     */
    public function reason(array $before, array $after): ?string
    {
        $drop = $this->number(self::XML_SCORE_DROP, self::DEFAULT_SCORE_DROP);
        if (is_numeric($before['score'] ?? null) && is_numeric($after['score'] ?? null)
            && (float)$after['score'] < (float)$before['score'] - $drop
        ) {
            return sprintf('score %d → %d', (int)$before['score'], (int)$after['score']);
        }
        $rise = $this->number(self::XML_CLS_RISE, self::DEFAULT_CLS_RISE);
        $clsBefore = is_numeric($before['cls'] ?? null) ? (float)$before['cls'] : null;
        $clsAfter = is_numeric($after['cls'] ?? null) ? (float)$after['cls'] : null;
        // Above the "good" limit of 0.1 only: a rise from 0.001 to 0.06 is noise a visitor does not see.
        if ($clsBefore !== null && $clsAfter !== null && $clsAfter > 0.1 && $clsAfter > $clsBefore + $rise) {
            return sprintf('layout shift %.3f → %.3f', $clsBefore, $clsAfter);
        }

        return null;
    }

    /**
     * Whether the regression guard is enabled.
     *
     * @return bool
     */
    private function isEnabled(): bool
    {
        $value = $this->scopeConfig->getValue(self::XML_ENABLED);

        return $value === null || $value === '' || (bool)(int)$value;
    }

    /**
     * Number from the configuration, or the default.
     *
     * @param string $path
     * @param float $default
     * @return float
     */
    private function number(string $path, float $default): float
    {
        $value = $this->scopeConfig->getValue($path);

        return is_numeric($value) && (float)$value >= 0 ? (float)$value : $default;
    }

    /**
     * Remember the withdrawn pages.
     *
     * @param array<int,array<string,mixed>> $withdrawn
     * @return void
     */
    private function remember(array $withdrawn): void
    {
        $all = array_merge(array_reverse($withdrawn), $this->recent());
        $this->flagManager->saveFlag(self::FLAG, array_slice($all, 0, self::KEEP));
    }
}

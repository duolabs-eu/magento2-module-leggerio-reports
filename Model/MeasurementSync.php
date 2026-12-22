<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Clock;
use DuoLabs\LeggerioConnector\Model\NonHtmlUrl;
use DuoLabs\LeggerioConnector\Model\PageRepository;
use Psr\Log\LoggerInterface;

/**
 * Copies new measurements from the Greenlight service into the shop's table and drops the ones past retention.
 *
 * The service measures a page twice (original and optimized copy) and knows nothing about store views; the store
 * and, when the service did not send one, the page type are taken from the connector's page list by URL.
 */
class MeasurementSync
{
    public const PAGE_SIZE = 500;
    public const MAX_PAGES = 10;
    public const RETENTION_DAYS = 180;
    /** note of GET /measurements while the client has not consented to lab measurements (service with consent). */
    public const NOTE_CONSENT_OFF = 'measure_consent_off';

    /** @var string|null Newest measured time of the last import(), file links included (the cursor) */
    private ?string $newestSeen = null;

    /**
     * Constructor.
     *
     * @param ApiClientInterface $apiClient
     * @param MeasurementParser $parser
     * @param MeasurementRepository $repository
     * @param PageRepository $pageRepository
     * @param Clock $clock
     * @param LoggerInterface $logger
     * @param SyncState $syncState
     * @param RegressionGuard|null $regressionGuard
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly MeasurementParser $parser,
        private readonly MeasurementRepository $repository,
        private readonly PageRepository $pageRepository,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly SyncState $syncState,
        private readonly ?RegressionGuard $regressionGuard = null
    ) {
    }

    /**
     * Pull the data from the service and store it.
     *
     * @return array{imported: int, error: string|null, unsupported: bool}
     */
    public function run(): array
    {
        $imported = 0;
        $latest = $this->repository->latestMeasuredAt();
        $since = $latest === null ? null : gmdate('Y-m-d\TH:i:s\Z', $latest);
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $result = $this->apiClient->measurements($since, self::PAGE_SIZE);
            if (!$result->isSuccess()) {
                $this->syncState->record(
                    SyncState::MEASUREMENTS,
                    SyncState::statusOf($result),
                    null,
                    $this->clock->now()
                );

                return [
                    'imported' => $imported,
                    'error' => $result->getError() ?? 'request failed',
                    'unsupported' => $result->getHttpStatus() === 404,
                ];
            }
            $data = $result->getData();
            if ($page === 0) {
                // The service cannot measure this site (e.g. behind basic auth with the PageSpeed Insights API).
                $note = ($data['note'] ?? null) === 'unmeasurable'
                    ? mb_substr(is_string($data['reason'] ?? null) ? $data['reason'] : 'unmeasurable', 0, 300)
                    : null;
                // The client has not consented to measurements (service with the consent API): earlier results stay.
                $note = ($data['note'] ?? null) === self::NOTE_CONSENT_OFF ? self::NOTE_CONSENT_OFF : $note;
                $this->syncState->record(SyncState::MEASUREMENTS, SyncState::OK, $note, $this->clock->now());
                $this->syncState->recordQueue(
                    is_numeric($data['queued'] ?? null) ? (int)$data['queued'] : null,
                    is_numeric($data['waiting'] ?? null) ? (int)$data['waiting'] : null,
                    $this->clock->now()
                );
                // How often the plan has the site measured (0.7.0); the module only shows it, it decides nothing.
                $this->syncState->recordSchedule($data['schedule'] ?? null, $this->clock->now());
                // Outcome of the latest round (0.7.3): shown even when older measurements exist.
                $this->syncState->recordLastRound($data['lastRound'] ?? null, $this->clock->now());
                // 0.9.1: the first measurement of a new site and the counts of the report heading.
                $this->syncState->recordFirstLook($data['firstLook'] ?? null, $this->clock->now());
                $this->syncState->recordCoverage($data['coverage'] ?? null, $this->clock->now());
            }
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $rows = $this->import($items);
            $imported += $this->repository->save($rows);
            if ($this->regressionGuard !== null && $rows !== []) {
                try {
                    $this->regressionGuard->check($rows, $this->clock->now());
                } catch (\Throwable $e) {
                    // The report must still update; the guard logs its own failures.
                    $this->logger->error('Leggerio Reports: slower-copy check failed: ' . $e->getMessage());
                }
            }
            // Over every usable item, file links included: a page of only files still moves the cursor (review).
            $next = $this->newestSeen;
            if (empty($data['more']) || $next === null || $next === $since) {
                break;
            }
            $since = $next;
        }
        $this->repository->deleteOlderThan($this->clock->now() - self::RETENTION_DAYS * 86400);

        return ['imported' => $imported, 'error' => null, 'unsupported' => false];
    }

    /**
     * Parse items and attach the store and page type known to the shop.
     *
     * @param array<int,mixed> $items
     * @return array<int, array<string, mixed>>
     */
    public function import(array $items): array
    {
        $rows = [];
        $pages = [];
        $dropped = 0;
        $this->newestSeen = null;
        foreach ($items as $item) {
            $row = $this->parser->parse($item);
            if ($row === null) {
                $dropped++;
                continue;
            }
            $url = (string)$row['url'];
            $at = $this->newest([$row]);
            if ($at !== null && ($this->newestSeen === null || $at > $this->newestSeen)) {
                $this->newestSeen = $at;
            }
            if (NonHtmlUrl::is($url)) {
                // 22.12.2026: a file from the sitemap (a PDF) is not a page; its measurement is not shown.
                continue;
            }
            $pages[$url] ??= $this->page($url);
            $row['store_id'] = $pages[$url]['store_id'];
            $row['page_type'] ??= $pages[$url]['page_type'];
            $rows[] = $row;
        }
        if ($dropped > 0) {
            $this->logger->warning(
                sprintf('Leggerio Reports: %d measurements were not usable and were skipped.', $dropped)
            );
        }

        return $rows;
    }

    /**
     * Fetch one page of measurements.
     *
     * @param string $url
     * @return array{store_id: int|null, page_type: string|null}
     */
    private function page(string $url): array
    {
        foreach ($this->pageRepository->findRefsByUrl($url) as $ref) {
            $page = $this->pageRepository->get($ref);
            if ($page !== null) {
                $type = $page['page_type'] ?? null;

                return [
                    'store_id' => isset($page['store_id']) ? (int)$page['store_id'] : null,
                    'page_type' => in_array($type, MeasurementParser::PAGE_TYPES, true) ? $type : null,
                ];
            }
        }

        return ['store_id' => null, 'page_type' => null];
    }

    /**
     * Newest measurement time in the rows.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return string|null ISO 8601 time of the newest row
     */
    private function newest(array $rows): ?string
    {
        $max = null;
        foreach ($rows as $row) {
            $at = (string)$row['measured_at'];
            if ($max === null || $at > $max) {
                $max = $at;
            }
        }

        return $max === null ? null : str_replace(' ', 'T', $max) . 'Z';
    }
}

<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

/**
 * Keeps the measurements of the shop's current addresses (0.7.0).
 *
 * After a domain change the table still holds rows of the old address until retention drops them; mixed into the
 * report they would compare two sites. Hosts are compared lowercased and without a leading "www.". Nothing is
 * deleted: rows of other hosts are only left out of the report and counted.
 */
class HostFilter
{
    /**
     * Normalize a host name.
     *
     * @param string $host
     * @return string Lowercased, without a leading "www." and a trailing dot
     */
    public function normalize(string $host): string
    {
        $host = rtrim(strtolower(trim($host)), '.');

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * Host of a URL.
     *
     * @param string $url
     * @return string|null Normalized host, null when the URL has none
     */
    public function hostOf(string $url): ?string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- only the host is read from a stored URL
        $host = parse_url(trim($url), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $this->normalize($host) : null;
    }

    /**
     * Normalized hosts of base URLs, without duplicates.
     *
     * @param array<int,mixed> $urls
     * @return array<int, string>
     */
    public function hostsOf(array $urls): array
    {
        $hosts = [];
        foreach ($urls as $url) {
            $host = is_string($url) ? $this->hostOf($url) : null;
            if ($host !== null) {
                $hosts[$host] = true;
            }
        }

        return array_keys($hosts);
    }

    /**
     * Rows whose URL is on one of the hosts.
     *
     * @param array<int,array<string,mixed>> $rows Rows with a "url"
     * @param array<int,string> $hosts Normalized hosts; empty = the shop's addresses are unknown, nothing is filtered
     * @return array{rows: array<int, array<string, mixed>>, hidden: int}
     */
    public function filter(array $rows, array $hosts): array
    {
        if ($hosts === []) {
            return ['rows' => array_values($rows), 'hidden' => 0];
        }
        $allowed = array_fill_keys($hosts, true);
        $kept = [];
        $hidden = 0;
        foreach ($rows as $row) {
            $host = is_string($row['url'] ?? null) ? $this->hostOf($row['url']) : null;
            if ($host !== null && isset($allowed[$host])) {
                $kept[] = $row;
            } else {
                $hidden++;
            }
        }

        return ['rows' => $kept, 'hidden' => $hidden];
    }
}

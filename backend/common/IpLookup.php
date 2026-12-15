<?php

declare(strict_types=1);

namespace mbolli\nfsen_ng\common;

/**
 * Utility methods for IP address lookups.
 *
 * Provides Netbox integration for RFC1918 addresses, geolocation for public
 * ones (from the local GeoIP database when NFSEN_GEOIP_DB is set, else a web
 * service), and a helper to detect private/reserved IP ranges. All HTTP calls
 * use file_get_contents() which is coroutine-hooked by OpenSwoole
 * SWOOLE_HOOK_ALL and therefore non-blocking.
 */
final class IpLookup {
    /**
     * Geolocation endpoint used when NFSEN_IPINFO_URL is unset. `{ip}` is
     * replaced with the (URL-encoded) address being looked up.
     */
    public const DEFAULT_GEO_URL = 'https://ipapi.co/{ip}/json/';

    /** `source` of an answer from the local GeoIP database; web answers carry no `source`. */
    public const SOURCE_MAXMIND = 'maxmind';

    /**
     * Returns true if the given IP is a private or reserved address
     * (RFC1918, loopback, link-local, etc.).
     */
    public static function isPrivate(string $ip): bool {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * The regional-indicator emoji flag for a two-letter ISO 3166-1 country code.
     *
     * A flag emoji is the country's two letters shifted into the regional-indicator
     * block (U+1F1E6..U+1F1FF), which is 'A' plus 127397. Returns '' for anything
     * that isn't a plain two-letter code, so callers render no flag rather than a
     * placeholder implying an unknown country.
     */
    public static function countryFlag(string $countryCode): string {
        $code = strtoupper(trim($countryCode));
        if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
            return '';
        }

        return mb_chr(\ord($code[0]) + 127397) . mb_chr(\ord($code[1]) + 127397);
    }

    /**
     * Build the geolocation request URL for an IP from the configured template.
     *
     * `{ip}` is substituted with the URL-encoded address; a template without the
     * placeholder gets the address appended, so a bare base URL such as
     * `https://ipinfo.io/` also works. `{token}` is substituted with
     * NFSEN_IPINFO_TOKEN, which keeps the credential out of the URL: every
     * provider spells its key parameter differently (`?key=`, `?token=`,
     * `?apiKey=`), so the template owns the spelling and the secret stays in its
     * own masked variable. Kept separate from {@see geo()} so the substitution
     * is testable without a network call.
     */
    public static function geoUrl(string $ip): string {
        $template = (string) EnvRegistry::value('NFSEN_IPINFO_URL');
        if ($template === '') {
            $template = self::DEFAULT_GEO_URL;
        }

        $encoded = rawurlencode($ip);
        $url = str_contains($template, '{ip}')
            ? str_replace('{ip}', $encoded, $template)
            : $template . $encoded;

        return str_replace('{token}', rawurlencode((string) EnvRegistry::value('NFSEN_IPINFO_TOKEN')), $url);
    }

    /**
     * Look up geolocation data for a public IP address.
     *
     * With a local GeoIP database the answer comes from it and no request is
     * made. Otherwise the endpoint is configurable via NFSEN_IPINFO_URL because
     * the default (ipapi.co) rate-limits anonymous callers (issue #163). Error
     * bodies are read rather than discarded (`ignore_errors`), so a rate-limit
     * reply reaches the modal as a message instead of an empty table.
     *
     * @return array<string, mixed> the provider's payload, normalized; `error` and `reason` when the lookup failed
     */
    public static function geo(string $ip): array {
        $local = GeoIpDatabase::shared();
        if ($local !== null) {
            return self::localGeo($local, $ip);
        }

        $ctx = stream_context_create([
            'http' => [
                'timeout' => 5,
                'user_agent' => 'nfsen-ng',
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);

        // file_get_contents() populates $http_response_header in this scope; seed it
        // so a non-HTTP wrapper (a misconfigured URL) leaves a defined value behind.
        $http_response_header = [];
        // An empty array means "no lookup was attempted" (the modal renders nothing for a
        // private IP on that basis), so a failure that did happen has to say so instead (#168).
        $json = @file_get_contents(self::geoUrl($ip), false, $ctx);
        if ($json === false) {
            return ['error' => true, 'reason' => 'Could not reach the geolocation service.'];
        }

        $data = json_decode($json, true);
        if (!\is_array($data)) {
            return ['error' => true, 'reason' => 'The geolocation service returned an unreadable response.'];
        }

        /** @var array<string, mixed> $data */
        return self::normalizeGeo($data, $http_response_header);
    }

    /**
     * Query Netbox for an IP address.
     *
     * Calls GET /api/ipam/ip-addresses/?address={ip} on the configured Netbox instance.
     * Returns the first matching IP address object, or null if:
     *  - Netbox is not configured (NFSEN_NETBOX_URL / NFSEN_NETBOX_TOKEN are empty)
     *  - The IP is not found in Netbox
     *  - The request fails or times out
     *
     * @return null|array<string, mixed>
     */
    public static function netbox(string $ip): ?array {
        $url = Config::$settings->netboxUrl;
        $token = Config::$settings->netboxToken;

        if ($url === '' || $token === '') {
            return null;
        }

        $apiUrl = rtrim($url, '/') . '/api/ipam/ip-addresses/?address=' . rawurlencode($ip);
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 5,
                'user_agent' => 'nfsen-ng',
                'header' => 'Authorization: Token ' . $token . "\r\nAccept: application/json\r\n",
            ],
        ]);

        $json = @file_get_contents($apiUrl, false, $ctx);
        if ($json === false) {
            return null;
        }

        $data = json_decode($json, true);
        if (!\is_array($data) || empty($data['results']) || !\is_array($data['results'][0])) {
            return null;
        }

        return $data['results'][0];
    }

    /**
     * The local database's answer under ipapi.co's key names, which normalizeGeo() completes
     * like a web answer, so the modal and the MCP tool read both alike.
     *
     * @return array<string, mixed>
     */
    private static function localGeo(GeoIpDatabase $db, string $ip): array {
        try {
            $row = $db->lookup($ip);
        } catch (\Throwable $e) {
            return ['error' => true, 'reason' => 'The local GeoIP database could not be read: ' . $e->getMessage(), 'source' => self::SOURCE_MAXMIND];
        }
        if ($row === null) {
            return ['error' => true, 'reason' => 'The local GeoIP database has no entry for this address.', 'source' => self::SOURCE_MAXMIND];
        }

        $data = array_filter([
            'ip' => $ip,
            'city' => $row['city'],
            'region' => $row['region'],
            'country_name' => $row['country'],
            'country_code' => $row['countryCode'],
            'latitude' => $row['latitude'],
            'longitude' => $row['longitude'],
            'asn' => $row['asn'],
            'org' => $row['org'],
        ], static fn (mixed $v): bool => $v !== '' && $v !== null);

        return self::normalizeGeo($data, []) + ['source' => self::SOURCE_MAXMIND];
    }

    /**
     * Smooth over the differences between geolocation providers so the modal
     * template doesn't have to know which one answered.
     *
     * - `country_flag` is the rendered emoji, so the modal needs no third-party
     *   flag image and works on an install with no outbound internet access.
     * - `country_name` is the flag's tooltip and accessible name. Only ipapi.co
     *   returns it under that key; elsewhere the full name arrives as `country`
     *   (ip-api.com, ipwho.is) or `countryName` (freeipapi.com).
     * - `country_code` is what the flag needs; providers return the
     *   two-letter code as `country` (ipinfo.io) or `countryCode` (ip-api.com)
     *   instead. `country` is the full name at the latter, hence the
     *   two-letter shape check.
     * - The error branch expects `error` truthy plus a human `reason`. ipinfo.io
     *   nests `{"error": {"title": …, "message": …}}`, IP2Location.io `{"error": {"error_message": …}}`; ipwho.is (`success: false`)
     *   and ip-api.com (`status: "fail"`) report failure in a 200 response body;
     *   others signal it with the HTTP status alone.
     *
     * @param array<string, mixed> $data
     * @param list<string>         $responseHeaders
     *
     * @return array<string, mixed>
     */
    private static function normalizeGeo(array $data, array $responseHeaders): array {
        $data = self::flattenNested($data);

        // Other names for the rows the dialog labels (IP2Location.io, #191).
        foreach (['region_name' => 'region', 'city_name' => 'city', 'zip_code' => 'postal', 'time_zone' => 'timezone', 'as' => 'org'] as $from => $to) {
            if (isset($data[$from]) && !isset($data[$to])) {
                $data[$to] = $data[$from];
                unset($data[$from]);
            }
        }
        if (\is_int($data['asn'] ?? null) || (\is_string($data['asn'] ?? null) && ctype_digit($data['asn']))) {
            $data['asn'] = 'AS' . $data['asn'];
        }

        if (!isset($data['country_code'])) {
            foreach (['country', 'countryCode'] as $key) {
                $candidate = $data[$key] ?? null;
                if (\is_string($candidate) && preg_match('/^[A-Za-z]{2}$/', $candidate) === 1) {
                    $data['country_code'] = $candidate;

                    break;
                }
            }
        }

        if (isset($data['country_code']) && \is_string($data['country_code'])) {
            $data['country_flag'] = self::countryFlag($data['country_code']);
        }

        if (!isset($data['country_name'])) {
            foreach (['country', 'countryName'] as $key) {
                $candidate = $data[$key] ?? null;
                if (\is_string($candidate) && preg_match('/^[A-Za-z]{2}$/', $candidate) !== 1 && trim($candidate) !== '') {
                    $data['country_name'] = $candidate;

                    break;
                }
            }
        }

        if (isset($data['error']) && \is_array($data['error'])) {
            $nested = $data['error'];
            $parts = array_filter(
                [$nested['title'] ?? null, $nested['message'] ?? $nested['error_message'] ?? null],
                static fn ($v): bool => \is_string($v) && $v !== '',
            );
            $data['reason'] ??= $parts === [] ? 'IP lookup failed' : implode(': ', $parts);
            $data['error'] = true;
        }

        if (empty($data['error'])
            && (($data['success'] ?? null) === false || ($data['status'] ?? null) === 'fail')) {
            $message = $data['message'] ?? null;
            $data['error'] = true;
            $data['reason'] ??= \is_string($message) && $message !== '' ? $message : 'IP lookup failed';
        }

        $status = self::httpStatus($responseHeaders);
        if ($status !== null && $status >= 400 && empty($data['error'])) {
            $data['error'] = true;
            $data['reason'] ??= 'IP lookup failed (HTTP ' . $status . ')';
        }

        return $data;
    }

    /**
     * Lift a nested answer onto the flat keys the rest of normalizeGeo() and the modal read.
     * InternetData returns `location`, `asn` and `company` as objects
     * (`{"location": {"country": "US", …}, "asn": {"asn": 15169, "prefix": …}}`), which
     * would otherwise render as JSON and leave the country without a flag.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function flattenNested(array $data): array {
        if (isset($data['location']) && \is_array($data['location'])) {
            $location = $data['location'];
            unset($data['location']);
            $keys = [
                'country' => 'country_code', 'country_name' => 'country_name', 'region' => 'region',
                'city' => 'city', 'postal_code' => 'postal', 'latitude' => 'latitude',
                'longitude' => 'longitude', 'timezone' => 'timezone',
            ];
            foreach ($keys as $from => $to) {
                if (isset($location[$from]) && !isset($data[$to])) {
                    $data[$to] = $location[$from];
                }
            }
        }

        if (isset($data['asn']) && \is_array($data['asn'])) {
            $asn = $data['asn'];
            $company = \is_array($data['company'] ?? null) ? $data['company'] : [];
            unset($data['asn'], $data['company']);
            if (isset($asn['asn'])) {
                $data['asn'] = 'AS' . $asn['asn'];
            }
            $data['network'] ??= $asn['prefix'] ?? null;
            $data['org'] ??= $company['name'] ?? $asn['name'] ?? null;
        }

        // `is_anycast: true` and friends become one row naming the true ones.
        $flags = [];
        foreach ($data as $key => $value) {
            if (\is_bool($value) && str_starts_with((string) $key, 'is_')) {
                unset($data[$key]);
                if ($value) {
                    $flags[] = str_replace('_', ' ', substr((string) $key, 3));
                }
            }
        }
        if ($flags !== []) {
            $data['flags'] ??= implode(', ', $flags);
        }

        if (\is_array($data['abuse'] ?? null) && \is_string($data['abuse']['email'] ?? null)) {
            $data['abuse'] = $data['abuse']['email'];
        }

        return $data;
    }

    /**
     * First status code out of the $http_response_header lines file_get_contents()
     * leaves behind, or null if they don't look like an HTTP response.
     *
     * @param list<string> $responseHeaders
     */
    private static function httpStatus(array $responseHeaders): ?int {
        foreach ($responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }
}

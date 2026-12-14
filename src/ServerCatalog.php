<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The provider's server list, fetched and cached instead of maintained by hand.
 *
 * A hand-written exit list rots: servers come and go, and an operator cannot
 * tell a decommissioned host from a busy one. The provider publishes the list,
 * so the catalog is derived from it and cached on disk:
 *
 * - ONE fetch per TTL (default an hour), with an ETag so an unchanged list is
 *   cheap, and gzip so the full list stays small (measured: 31 KB filtered and
 *   compressed against 23 MB unfiltered).
 * - A FAILED fetch never empties the catalog: the last good snapshot is served
 *   and marked stale. An egress layer must not lose its server list because
 *   the provider's API hiccuped.
 * - Single-flight: one process fetches while the others read the cache, via
 *   an flock-serialised cache file.
 *
 * The transport is injectable so the whole thing is testable offline.
 */
final class ServerCatalog
{
    /** Default endpoint: the provider's public server list. */
    public const DEFAULT_URL = 'https://api.nordvpn.com/v1/servers';

    /**
     * @param array<string, string> $query extra query parameters (e.g. a
     *        technology filter and a field selection) merged into the URL
     * @param (callable(string, ?string, int): array{0: int, 1: string, 2: string})|null $fetcher
     *        url, etag, timeout -> [status, body, etag]; null uses curl
     */
    public function __construct(
        private readonly string $url = self::DEFAULT_URL,
        private readonly string $cacheFile = '',
        private readonly int $ttlSeconds = 3600,
        private readonly array $query = [
            'filters[servers_technologies][identifier]' => 'proxy_ssl',
            'fields[hostname]' => 'hostname',
            'fields[status]' => 'status',
            'fields[load]' => 'load',
            'fields[groups]' => 'groups',
            'fields[specifications]' => 'specifications',
        ],
        private $fetcher = null,
        private readonly float $timeoutSeconds = 30.0,
    ) {
        if ($this->ttlSeconds < 1) {
            throw new \InvalidArgumentException('ttlSeconds must be >= 1');
        }
    }

    /** @param array<string, mixed> $config keys: egress_catalog_url, egress_catalog_cache, egress_catalog_ttl_s */
    public static function fromConfig(array $config): self
    {
        return new self(
            (string)($config['egress_catalog_url'] ?? self::DEFAULT_URL),
            (string)($config['egress_catalog_cache'] ?? ''),
            (int)($config['egress_catalog_ttl_s'] ?? 3600),
            [
                'filters[servers_technologies][identifier]' => 'proxy_ssl',
                'fields[hostname]' => 'hostname',
                'fields[status]' => 'status',
                'fields[load]' => 'load',
                'fields[groups]' => 'groups',
                'fields[specifications]' => 'specifications',
            ],
        );
    }

    /**
     * The catalog rows: hostname => eligibility flags.
     *
     * `dedicated` marks Dedicated IP servers, which refuse the shared
     * service credential with 407 by design; `virtual` marks
     * virtual-location servers, which exit elsewhere than their name
     * claims. Candidate derivations must exclude both.
     *
     * @return array{rows: array<string, array{status: string, load: int, dedicated: bool, virtual: bool}>, stale: bool, fetched_at: int, digest: string}
     */
    public function servers(): array
    {
        $cached = $this->readCache();
        $now = time();
        if ($cached !== null && $now - $cached['fetched_at'] < $this->ttlSeconds) {
            return $cached + ['stale' => false];
        }
        $lock = $this->lock();
        try {
            // Re-read under the lock: another process may have just fetched.
            $cached = $this->readCache();
            if ($cached !== null && time() - $cached['fetched_at'] < $this->ttlSeconds) {
                return $cached + ['stale' => false];
            }
            $fresh = $this->fetch($cached['etag'] ?? null, $cached['fetched_at'] ?? 0);
            if ($fresh !== null && !empty($fresh['not_modified'])) {
                // 304: the provider says nothing changed. The ROWS still come
                // from the cache - returning the empty 304 body as the catalog
                // would silently empty the server list.
                if ($cached === null) {
                    return ['rows' => [], 'fetched_at' => 0, 'digest' => '', 'etag' => $fresh['etag'], 'stale' => true];
                }
                $merged = $cached;
                $merged['fetched_at'] = time();
                $merged['etag'] = $fresh['etag'] ?? $merged['etag'];
                $this->writeCache($merged);
                return $merged + ['stale' => false];
            }
            if ($fresh !== null) {
                $this->writeCache($fresh);
                return $fresh + ['stale' => false];
            }
            if ($cached !== null) {
                return $cached + ['stale' => true];
            }
            return ['rows' => [], 'fetched_at' => 0, 'digest' => '', 'etag' => null, 'stale' => true];
        } finally {
            if (is_resource($lock)) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /**
     * One provider fetch. Null means "keep what we have" (network error,
     * non-2xx, unparsable body).
     *
     * @return array{rows: array<string, array{status: string, load: int}>, fetched_at: int, digest: string, etag: ?string}|null
     */
    private function fetch(?string $etag, int $fetchedAt): ?array
    {
        $url = $this->url . '?' . http_build_query($this->query) . '&limit=0';
        try {
            [$status, $body, $newEtag] = $this->call($url, $etag);
        } catch (\Throwable) {
            return null;
        }
        if ($status === 304 && $etag !== null) {
            return ['rows' => [], 'fetched_at' => $fetchedAt > 0 ? $fetchedAt : time(),
                'digest' => '', 'etag' => $etag, 'not_modified' => true];
        }
        if ($status < 200 || $status >= 300 || trim($body) === '') {
            return null;
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return null;
        }
        $rows = [];
        foreach ($decoded as $server) {
            if (!is_array($server)) {
                continue;
            }
            $host = (string)($server['hostname'] ?? '');
            if ($host === '') {
                continue;
            }
            $groupTitles = [];
            foreach ((array)($server['groups'] ?? []) as $group) {
                if (is_array($group)) {
                    $groupTitles[] = (string)($group['title'] ?? '');
                }
            }
            $specIds = [];
            foreach ((array)($server['specifications'] ?? []) as $spec) {
                if (is_array($spec)) {
                    $specIds[] = (string)($spec['identifier'] ?? '');
                }
            }
            $rows[$host] = [
                'status' => strtolower((string)($server['status'] ?? 'unknown')),
                'load' => (int)($server['load'] ?? 0),
                'dedicated' => in_array('Dedicated IP', $groupTitles, true),
                'virtual' => in_array('virtual_location', $specIds, true),
            ];
        }
        if ($rows === []) {
            return null; // an empty list is a broken answer, not "no servers"
        }
        ksort($rows);
        return [
            'rows' => $rows,
            'fetched_at' => time(),
            'digest' => hash('sha256', (string)json_encode($rows)),
            'etag' => $newEtag !== '' ? $newEtag : null,
        ];
    }

    /**
     * @return array{0: int, 1: string, 2: string} [status, body, etag]
     */
    private function call(string $url, ?string $etag): array
    {
        if ($this->fetcher !== null) {
            return ($this->fetcher)($url, $etag, (int)$this->timeoutSeconds);
        }
        try {
            CurlTransport::acquireTransientHandle();
        } catch (TransportException) {
            throw new EgressException('catalog fetch refused: the single curl handle is live');
        }
        $ch = curl_init($url);
        if ($ch === false) {
            CurlTransport::releaseTransientHandle();
            throw new EgressException('catalog: curl_init failed');
        }
        $headers = ['Accept: application/json', 'Accept-Encoding: gzip'];
        if ($etag !== null && $etag !== '') {
            $headers[] = 'If-None-Match: ' . $etag;
        }
        $respHeaders = [];
        try {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_TIMEOUT => (int)$this->timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$respHeaders): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($line);
                },
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
        } finally {
            curl_close($ch);
            unset($ch);
            $ch = null;
            CurlTransport::releaseTransientHandle();
        }
        if (!is_string($body)) {
            throw new EgressException('catalog fetch failed: ' . $err);
        }
        return [$code, $body, (string)($respHeaders['etag'] ?? '')];
    }

    /** @return array{rows: array<string, array{status: string, load: int}>, fetched_at: int, digest: string, etag: ?string}|null */
    private function readCache(): ?array
    {
        if ($this->cacheFile === '' || !is_file($this->cacheFile)) {
            return null;
        }
        $raw = @file_get_contents($this->cacheFile);
        if ($raw === false) {
            throw new EgressException("catalog: cannot read {$this->cacheFile}");
        }
        if (trim($raw) === '') {
            throw new EgressException("catalog: {$this->cacheFile} is empty (torn write?)");
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_array($data['rows'] ?? null)) {
            // A corrupt cache is not an empty catalog: the last good list
            // must never silently vanish because one write tore.
            throw new EgressException("catalog: {$this->cacheFile} is not valid catalog state");
        }
        return [
            'rows' => $data['rows'],
            'fetched_at' => (int)($data['fetched_at'] ?? 0),
            'digest' => (string)($data['digest'] ?? ''),
            'etag' => isset($data['etag']) ? (string)$data['etag'] : null,
        ];
    }

    /** @param array<string, mixed> $data */
    private function writeCache(array $data): void
    {
        if ($this->cacheFile === '') {
            return;
        }
        $dir = dirname($this->cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $tmp = $this->cacheFile . '.tmp.' . getmypid();
        try {
            $payload = (string)json_encode($data, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new EgressException('catalog: cannot encode cache: ' . $e->getMessage(), 0, $e);
        }
        if (@file_put_contents($tmp, $payload) !== strlen($payload)) {
            @unlink($tmp);
            throw new EgressException("catalog: cannot write {$this->cacheFile}");
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $this->cacheFile)) {
            @unlink($tmp);
            throw new EgressException("catalog: cannot replace {$this->cacheFile}");
        }
    }

    /** @return resource|null */
    private function lock()
    {
        if ($this->cacheFile === '') {
            return null;
        }
        $fh = @fopen($this->cacheFile . '.lock', 'c');
        if ($fh === false) {
            return null;
        }
        @flock($fh, LOCK_EX);
        return $fh;
    }
}

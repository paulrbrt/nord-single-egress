<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * curl-backed transport: one reusable handle, one proxy tunnel.
 *
 * The handle is kept between requests so the TCP/TLS connection to the exit is
 * reused (keep-alive). That is the whole point of the single-device shape: one
 * warmed connection serves many requests instead of every call paying a login.
 */
final class CurlTransport implements Transport
{
    /** @var \CurlHandle|null */
    private $handle = null;

    private ?ExitPath $exit = null;

    private int $opened = 0;

    public function __construct(
        private readonly float $connectTimeoutSeconds = 15.0,
        private readonly float $defaultTimeoutSeconds = 60.0,
        private readonly string $userAgent = 'nord-single-egress/1.0',
    ) {
    }

    public function open(ExitPath $exit): void
    {
        $this->close();
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('curl_init failed');
        }
        $this->handle = $handle;
        $this->exit = $exit;
        $this->opened++;

        curl_setopt_array($handle, [
            CURLOPT_PROXY => $exit->url(),
            CURLOPT_PROXYTYPE => $exit->scheme === 'socks5' ? CURLPROXY_SOCKS5_HOSTNAME : CURLPROXY_HTTP,
            CURLOPT_PROXYUSERPWD => $exit->username . ':' . $exit->password,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int)round($this->connectTimeoutSeconds * 1000),
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
            // The credential is in the proxy URL; never echo it back.
            CURLOPT_VERBOSE => false,
        ]);
    }

    public function close(): void
    {
        if ($this->handle instanceof \CurlHandle) {
            curl_close($this->handle);
        }
        $this->handle = null;
        $this->exit = null;
    }

    public function isOpen(): bool
    {
        return $this->handle instanceof \CurlHandle;
    }

    public function currentExit(): ?ExitPath
    {
        return $this->exit;
    }

    public function openedCount(): int
    {
        return $this->opened;
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?float $timeoutSeconds = null,
    ): Response {
        if (!$this->handle instanceof \CurlHandle) {
            throw new TransportException('transport is not open');
        }
        // No budget passed means "the baseline", not "no limit": a silent
        // unlimited read is the one default a transport must never have.
        $timeoutSeconds ??= $this->defaultTimeoutSeconds;

        $handle = $this->handle;
        $responseHeaders = [];
        $status = 0;
        $started = microtime(true);

        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $this->formatHeaders($headers),
            CURLOPT_TIMEOUT_MS => (int)round($timeoutSeconds * 1000),
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer): int {
                $buffer .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders, &$status): int {
                $trimmed = trim($line);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $m) === 1) {
                    $status = (int)$m[1];
                    $responseHeaders = [];
                } elseif (str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $responseHeaders[trim($name)] = trim($value);
                }
                return strlen($line);
            },
        ]);

        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $buffer = '';
        $ok = curl_exec($handle);
        if ($ok === false) {
            $error = curl_error($handle) ?: 'unknown curl error';
            $errno = curl_errno($handle);
            throw new TransportException("transport failure ({$errno}): {$error}", $errno);
        }

        return new Response($status, $responseHeaders, $buffer, microtime(true) - $started);
    }

    /**
     * @param array<string, string> $headers
     * @return list<string>
     */
    private function formatHeaders(array $headers): array
    {
        $out = ['Expect:'];
        foreach ($headers as $name => $value) {
            $out[] = $name . ': ' . $value;
        }
        return $out;
    }
}

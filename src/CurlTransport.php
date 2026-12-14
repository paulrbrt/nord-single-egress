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

    /** Number of live curl handles across all transports in this process. */
    private static int $liveHandles = 0;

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
        if (self::$liveHandles > 0) {
            throw new TransportException(
                'single-handle invariant: another curl handle is still live'
            );
        }
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('curl_init failed');
        }
        $this->handle = $handle;
        self::$liveHandles++;
        $this->exit = $exit;
        $this->opened++;

        $options = [
            CURLOPT_PROXY => $exit->url(),
            CURLOPT_PROXYTYPE => self::proxyType($exit->scheme),
            CURLOPT_PROXYUSERPWD => $exit->username . ':' . $exit->password,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int)round($this->connectTimeoutSeconds * 1000),
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
            // The credential is in the proxy URL; never echo it back.
            CURLOPT_VERBOSE => false,
        ];

        // Pin the exit address the caller verified: the hostname stays for SNI
        // and certificate checks, the resolver override decides where it
        // connects. Nothing is resolved here; no address, no override.
        if ($exit->address !== null) {
            $options[CURLOPT_RESOLVE] = [$exit->host . ':' . $exit->port . ':' . $exit->address];
        }

        curl_setopt_array($handle, $options);
    }

    /**
     * The libcurl proxy type for an exit scheme.
     *
     * `socks5h` is the one that resolves at the proxy; plain `socks5` resolves
     * locally, and both are SOCKS5, never HTTP.
     */
    private static function proxyType(string $scheme): int
    {
        return match (strtolower($scheme)) {
            'socks5h' => CURLPROXY_SOCKS5_HOSTNAME,
            'socks5' => CURLPROXY_SOCKS5,
            default => CURLPROXY_HTTP,
        };
    }

    public function close(): void
    {
        $handle = $this->handle;
        unset($this->handle);
        $this->handle = null;
        $this->exit = null;
        if ($handle instanceof \CurlHandle) {
            curl_close($handle);
            self::$liveHandles = max(0, self::$liveHandles - 1);
        }
        unset($handle);
    }

    public function __destruct()
    {
        $this->close();
    }

    public static function liveHandles(): int
    {
        return self::$liveHandles;
    }

    /** Register one short-lived handle owned outside a CurlTransport. */
    public static function acquireTransientHandle(): void
    {
        if (self::$liveHandles > 0) {
            throw new TransportException(
                'single-handle invariant: another curl handle is still live'
            );
        }
        self::$liveHandles++;
    }

    /** Release the transient handle slot after close and unset. */
    public static function releaseTransientHandle(): void
    {
        self::$liveHandles = max(0, self::$liveHandles - 1);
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
        array $curlOptions = [],
    ): Response {
        if (!$this->handle instanceof \CurlHandle) {
            throw new TransportException('transport is not open');
        }
        // No budget passed means "the baseline", not "no limit": a silent
        // unlimited read is the one default a transport must never have.
        // A non-positive timeout makes curl wait FOREVER (0 = no limit), and a
        // negative one makes curl_setopt_array fail mid-list so later options
        // (including the write/header callbacks) are silently dropped. Both are
        // caller bugs; the safe read is this transport's own baseline.
        if ($timeoutSeconds === null || $timeoutSeconds <= 0.0) {
            $timeoutSeconds = $this->defaultTimeoutSeconds;
        }

        $handle = $this->handle;
        $responseHeaders = [];
        $seenHeaders = [];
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
                    // Duplicate headers are normal (three Set-Cookie lines are one
            // response). Collapsing them silently drops session cookies, so
            // repeated names are joined; Set-Cookie keeps every value.
            $name = trim($name);
            $value = trim($value);
            $key = strtolower($name);
            if (isset($responseHeaders[$name])) {
                $responseHeaders[$name] .= "\n" . $value;
            } elseif (isset($seenHeaders[$key]) && $seenHeaders[$key] !== $name) {
                $responseHeaders[$seenHeaders[$key]] .= "\n" . $value;
            } else {
                $seenHeaders[$key] = $name;
                $responseHeaders[$name] = $value;
            }
                }
                return strlen($line);
            },
        ]);

        // The handle is reused, and curl keeps the previous request's body
        // until it is told otherwise: a GET after a POST would carry the old
        // payload. Set the option on every request, null meaning "no body",
        // and leave POST mode so no empty Content-Length header is sent either.
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        if ($body === null) {
            curl_setopt($handle, CURLOPT_POST, false);
        }
        // Per-request transport options (TLS fingerprint / protocol
        // constraints) are applied on the one handle immediately before the
        // request; they never open another handle or connection.
        if ($curlOptions !== []) {
            curl_setopt_array($handle, $curlOptions);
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

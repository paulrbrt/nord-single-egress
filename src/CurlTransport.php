<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * curl-backed transport: one persistent multi handle, one proxy tunnel.
 *
 * The multi handle is kept between requests so the TCP/TLS connection to
 * the exit is reused (keep-alive) and, over HTTP/2, later requests open
 * streams on that same connection. That is the whole point of the
 * single-device shape: one warmed connection serves many requests
 * instead of every call paying a login.
 *
 * A request never blocks inside one curl_exec: its easy handle rides the
 * multi in a poll loop; between polls the transport invokes the yield
 * callback the consumer installed (a cooperative scheduler suspends the
 * calling fiber there), so other work runs while this transfer waits on
 * the socket. Easy handles are created per request and closed after it;
 * the connection — the tunnel, the one login — lives in the multi and is
 * destroyed only by close(). Concurrent requests from cooperative fibers
 * therefore overlap as HTTP/2 streams on the one connection whenever the
 * origin speaks HTTP/2, and otherwise still interleave without any fiber
 * freezing the loop inside a transfer. Rotation closes the multi only
 * after every in-flight transfer on it has finished, so one fiber's shed
 * never kills a co-tenant's transfer underneath it.
 */
final class CurlTransport implements Transport
{
    /** One open TCP connection to the exit proxy at any time. */
    public const MAX_PROXY_CONNECTIONS = 1;

    /** @var \CurlMultiHandle|null */
    private $multi = null;

    /** Number of live tunnels across all transports in this process. */
    private static int $liveHandles = 0;

    private ?ExitPath $exit = null;

    /** @var array<int, mixed> proxy/connection options applied to every easy handle */
    private array $baseOptions = [];

    private int $opened = 0;

    /** Bumped by the actual close: a poll loop that observes a change aborts. */
    private int $generation = 0;

    /** Transfers currently riding this multi, across cooperative fibers. */
    private int $inFlight = 0;

    /** close() was requested while transfers are still in flight. */
    private bool $closePending = false;

    /** @var array<int, int> easy-handle id => curl result code, drained from the multi queue */
    private array $completed = [];

    /** @var null|callable(): void */
    private $yieldCallback = null;

    public function __construct(
        private readonly float $connectTimeoutSeconds = 15.0,
        private readonly float $defaultTimeoutSeconds = 60.0,
        private readonly string $userAgent = 'nord-single-egress/1.0',
        private readonly float $lowSpeedBytesPerSecond = 1024.0,
        private readonly float $lowSpeedSeconds = 15.0,
    ) {
    }

    /**
     * Install the cooperative yield invoked between polls of an in-flight
     * request. The callback must return promptly — it is the consumer's
     * scheduler talking, and a slow callback stalls every transfer.
     */
    public function setYieldCallback(?callable $callback): void
    {
        $this->yieldCallback = $callback === null ? null : \Closure::fromCallable($callback);
    }

    /** Invoke the installed yield callback once (the manager's drain wait). */
    public function yieldNow(): void
    {
        if ($this->yieldCallback !== null) {
            ($this->yieldCallback)();
            return;
        }
        // No scheduler to yield to: a short sleep keeps a drain wait from
        // busy-spinning while in-flight transfers finish.
        usleep(1000);
    }

    /** Transfers in flight on this multi right now. */
    public function inFlightRequests(): int
    {
        return $this->inFlight;
    }

    /** True once close() has been requested but in-flight transfers remain. */
    public function isClosing(): bool
    {
        return $this->closePending;
    }

    public function open(ExitPath $exit): void
    {
        $this->close();
        if (self::$liveHandles > 0) {
            throw new TransportException(
                'single-connection invariant: another tunnel is still live'
            );
        }
        $multi = curl_multi_init();
        if ($multi === false) {
            throw new TransportException('curl_multi_init failed');
        }
        curl_multi_setopt($multi, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
        // One TCP connection to the exit, ever. An HTTPS proxy needs a
        // separate CONNECT tunnel per target origin; without this bound
        // concurrent easy handles targeting different origins open a
        // second TCP connection to the same exit while the first is still
        // open, which is a second live proxy login and is refused with 407
        // (measured live 2026-12-16: 58 auth failures in 17 minutes on
        // eligible exits while the warm handle kept serving). One
        // connection serializes origins and still multiplexes HTTP/2
        // streams to the same origin.
        curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, self::MAX_PROXY_CONNECTIONS);
        $this->multi = $multi;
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

        $this->baseOptions = $options;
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
        if ($this->inFlight > 0) {
            // Co-tenant fibers are suspended inside transfers on this
            // multi. Closing now would abort them mid-read; the last
            // finishing transfer performs the actual close.
            $this->closePending = true;
            return;
        }
        $this->closeNow();
    }

    private function closeNow(): void
    {
        $this->generation++;
        $this->closePending = false;
        $this->completed = [];
        $multi = $this->multi;
        $this->multi = null;
        $this->baseOptions = [];
        if ($multi instanceof \CurlMultiHandle) {
            curl_multi_close($multi);
            self::$liveHandles = max(0, self::$liveHandles - 1);
        }
        unset($multi);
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
                'single-connection invariant: another tunnel is still live'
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
        return $this->multi instanceof \CurlMultiHandle;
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
        if (!$this->multi instanceof \CurlMultiHandle) {
            throw new TransportException('transport is not open');
        }
        if ($this->closePending) {
            throw new TransportException('transport is closing');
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

        $generation = $this->generation;
        $multi = $this->multi;
        $responseHeaders = [];
        $seenHeaders = [];
        $status = 0;
        $started = microtime(true);
        $buffer = '';

        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('curl_init failed');
        }
        $ownId = spl_object_id($handle);

        $options = $this->baseOptions;
        $options[CURLOPT_URL] = $url;
        $options[CURLOPT_CUSTOMREQUEST] = strtoupper($method);
        $options[CURLOPT_HTTPHEADER] = $this->formatHeaders($headers);
        $options[CURLOPT_TIMEOUT_MS] = (int)round($timeoutSeconds * 1000);
        $options[CURLOPT_WRITEFUNCTION] = static function ($ch, string $chunk) use (&$buffer): int {
            $buffer .= $chunk;
            return strlen($chunk);
        };
        $options[CURLOPT_HEADERFUNCTION] = static function ($ch, string $line) use (&$responseHeaders, &$status, &$seenHeaders): int {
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
        };
        if ($this->lowSpeedBytesPerSecond > 0.0 && $this->lowSpeedSeconds > 0.0) {
            $options[CURLOPT_LOW_SPEED_LIMIT] = (int)round($this->lowSpeedBytesPerSecond);
            $options[CURLOPT_LOW_SPEED_TIME] = (int)round($this->lowSpeedSeconds);
        }
        curl_setopt_array($handle, $options);

        // The easy handle is created per request, so no previous request's
        // body can leak into this one: set the body (null meaning "no body")
        // and leave POST mode so no empty Content-Length header is sent.
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        if ($body === null) {
            curl_setopt($handle, CURLOPT_POST, false);
        }
        // Per-request transport options (TLS fingerprint / protocol
        // constraints) are applied on the easy handle immediately before the
        // request; they never open another connection.
        if ($curlOptions !== []) {
            curl_setopt_array($handle, $curlOptions);
        }

        curl_multi_add_handle($multi, $handle);
        $this->inFlight++;
        try {
            $active = 0;
            $mrc = CURLM_OK;
            do {
                if ($this->generation !== $generation || $this->multi !== $multi) {
                    throw new TransportException('transport closed during request');
                }
                $mrc = curl_multi_exec($multi, $active);
                if ($mrc !== CURLM_OK) {
                    break;
                }
                // Drain every completion message into the shared map,
                // matched by handle: with co-tenant fibers on one multi,
                // the message for this handle may be read by another
                // fiber's loop, and attributing the first message read to
                // this request scrambles errno across transfers.
                while (($info = curl_multi_info_read($multi)) !== false) {
                    $doneHandle = $info['handle'] ?? null;
                    if ($doneHandle instanceof \CurlHandle && isset($info['result'])) {
                        $this->completed[spl_object_id($doneHandle)] = (int)$info['result'];
                    }
                }
                if (isset($this->completed[$ownId]) || $active === 0) {
                    break;
                }
                if ($active > 0) {
                    curl_multi_select($multi, 0.005);
                    if ($this->yieldCallback !== null) {
                        ($this->yieldCallback)();
                    }
                }
            } while (microtime(true) - $started < $timeoutSeconds + 5.0);

            $errno = 0;
            $error = '';
            if ($mrc === CURLM_OK) {
                if (isset($this->completed[$ownId])) {
                    $errno = (int)$this->completed[$ownId];
                } else {
                    $errno = 28;
                    $error = 'operation timed out';
                }
                if ($errno !== 0) {
                    $handleError = curl_error($handle);
                    if ($handleError !== '') {
                        $error = $handleError;
                    }
                }
            } else {
                $errno = 28;
                $error = 'curl_multi_exec failed (' . $mrc . ')';
            }
        } finally {
            unset($this->completed[$ownId]);
            if ($multi instanceof \CurlMultiHandle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_close($handle);
            unset($handle);
            $this->inFlight--;
            if ($this->closePending && $this->inFlight <= 0) {
                $this->closeNow();
            }
        }

        if ($errno !== 0) {
            throw new TransportException(
                "transport failure ({$errno}): " . ($error !== '' ? $error : 'unknown curl error'),
                $errno,
            );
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

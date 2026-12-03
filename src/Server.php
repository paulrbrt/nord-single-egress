<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The one process that owns the tunnels.
 *
 * It listens on a unix socket and answers JSON lines. Workers do not open
 * their own connections; they ask here. That is the whole single-device shape:
 * one process, one gate, one warm set — however many callers there are.
 *
 * One process serves MANY connections: the loop selects over the listener and
 * every accepted client, so a worker that holds its socket open between calls
 * (that is why it costs no login) never monopolises the server. A request is
 * still handled to completion once its line is read; what the loop removes is
 * the wait on a peer that has nothing to say.
 */
final class Server
{
    /** How long one select may block before the loop re-checks its deadline. */
    private const SELECT_TIMEOUT_SECONDS = 0.2;

    /** Read size per client; keeps one peer from forcing a huge allocation. */
    private const READ_CHUNK_BYTES = 65_536;

    /** @var resource|null */
    private $socket = null;

    /** @var resource|null the process-lifetime lock that owns the socket path */
    private $lock = null;

    private bool $running = false;

    /**
     * @param float $readTimeoutSeconds how long a peer may take to finish one
     *        line once it has started sending it. Idle connections between
     *        calls are not affected: a worker legitimately holds its socket.
     */
    public function __construct(
        private readonly Manager $manager,
        private readonly Config $config,
        private readonly float $readTimeoutSeconds = 30.0,
    ) {
        if ($readTimeoutSeconds <= 0) {
            throw new \InvalidArgumentException('readTimeoutSeconds must be > 0');
        }
    }

    public function __destruct()
    {
        $this->releaseLock();
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    /**
     * True when a server already answers on this socket.
     *
     * Shared hosting has no supervisor: the usual pattern is a cron entry that
     * launches the server and must NOT unlink the live socket of an already
     * running instance. Callers check this first and exit quietly.
     */
    public static function isServed(string $socketPath, float $timeoutSeconds = 0.5): bool
    {
        if (!file_exists($socketPath)) {
            return false;
        }
        $probe = @stream_socket_client('unix://' . $socketPath, $errno, $errstr, $timeoutSeconds);
        if ($probe === false) {
            return false;
        }
        @fclose($probe);
        return true;
    }

    /**
     * Bind the socket and start serving.
     *
     * @param int $runtimeSeconds stop after this many seconds (0 = forever).
     *        On shared hosting a cron entry runs the server with a short
     *        runtime so the host's process cap can never kill it mid-request.
     * @throws AlreadyServed when another process owns the socket path
     */
    public function serve(int $runtimeSeconds = 0): void
    {
        $deadline = $runtimeSeconds > 0 ? microtime(true) + $runtimeSeconds : null;
        $this->bind();
        $this->running = true;
        if (!is_resource($this->socket)) {
            throw new EgressException('server has no socket');
        }
        stream_set_blocking($this->socket, false);

        /** @var array<int, array{stream: resource, buffer: string, out: string, partial_since: float, closing: bool}> $clients */
        $clients = [];
        try {
            // Heartbeat interval: a third of the lease keeps idle warm tunnels
            // counted by the concurrent gate (a lease that expires under an
            // OPEN tunnel would let another process exceed the cap).
            $heartbeatS = 0.0;
            $leaseS = $this->config->sessionLeaseSeconds;
            if ($this->config->maxConcurrentSessions > 0) {
                $heartbeatS = max(1.0, $leaseS / 3.0);
            }
            $lastHeartbeat = 0.0;
            while ($this->running) {
                $now = microtime(true);
                if ($deadline !== null && $now >= $deadline) {
                    break;
                }
                if ($heartbeatS > 0.0 && $now - $lastHeartbeat >= $heartbeatS) {
                    $lastHeartbeat = $now;
                    try {
                        $this->manager->heartbeat();
                    } catch (\Throwable $e) {
                        // Gate trouble must not kill the serving loop.
                    }
                }

                $read = [$this->socket];
                $write = [];
                foreach ($clients as $client) {
                    $read[] = $client['stream'];
                    if ($client['out'] !== '') {
                        $write[] = $client['stream'];
                    }
                }
                $except = null;
                $wait = self::SELECT_TIMEOUT_SECONDS;
                if ($deadline !== null) {
                    $wait = max(0.0, min($wait, $deadline - $now));
                }
                $seconds = (int)$wait;
                $micros = (int)round(($wait - $seconds) * 1_000_000);
                $ready = @stream_select($read, $write, $except, $seconds, $micros);
                if ($ready === false) {
                    // Interrupted by a signal: re-check the deadline and go on.
                    continue;
                }
                foreach ($read as $stream) {
                    if ($stream === $this->socket) {
                        $this->acceptClients($clients);
                        continue;
                    }
                    $this->readClient($clients, $stream);
                }
                foreach ($write as $stream) {
                    $this->flushClient($clients, $stream);
                }
                $this->expirePartialLines($clients);
            }
        } finally {
            foreach (array_keys($clients) as $id) {
                $this->dropClient($clients, $id);
            }
            if (is_resource($this->socket)) {
                @fclose($this->socket);
            }
            $this->socket = null;
            $this->releaseLock();
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /**
     * Take the socket path and listen on it.
     *
     * The path is owned under a lock held for the process lifetime: checking
     * "is it served?" and then unlinking is a race two cron launches in the
     * same second can lose, orphaning a live server. Inside the lock the check
     * is still repeated, because a server from an older build may answer
     * without holding the lock.
     *
     * @throws AlreadyServed when another process owns or serves the path
     */
    public function bind(): void
    {
        $path = $this->config->socketPath;
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new EgressException("cannot create socket dir {$dir}");
        }
        $this->claimLock();
        if (self::isServed($path)) {
            $this->releaseLock();
            throw new AlreadyServed("already served on {$path}");
        }
        if (file_exists($path)) {
            @unlink($path);
        }
        $socket = @stream_socket_server('unix://' . $path, $errno, $errstr);
        if ($socket === false) {
            $this->releaseLock();
            throw new EgressException("cannot bind {$path}: {$errstr} ({$errno})");
        }
        @chmod($path, 0660);
        $this->socket = $socket;
    }

    private function claimLock(): void
    {
        if (is_resource($this->lock)) {
            return;
        }
        $lockPath = $this->config->socketPath . '.lock';
        $fp = @fopen($lockPath, 'c');
        if ($fp === false) {
            throw new EgressException("cannot open socket lock {$lockPath}");
        }
        // Non-blocking on purpose: whoever holds it is a live (or starting)
        // server, and waiting here would only make a cron pile up.
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            throw new AlreadyServed("another server owns {$this->config->socketPath}");
        }
        $this->lock = $fp;
    }

    private function releaseLock(): void
    {
        if (is_resource($this->lock)) {
            @flock($this->lock, LOCK_UN);
            @fclose($this->lock);
        }
        $this->lock = null;
    }

    /**
     * Accept every pending connection: the listener is non-blocking here, so
     * this drains the backlog instead of returning after one client.
     *
     * @param array<int, array{stream: resource, buffer: string, out: string, partial_since: float, closing: bool}> $clients
     */
    private function acceptClients(array &$clients): void
    {
        if (!is_resource($this->socket)) {
            return;
        }
        while (($client = @stream_socket_accept($this->socket, 0.0)) !== false) {
            stream_set_blocking($client, false);
            $clients[(int)$client] = [
                'stream' => $client,
                'buffer' => '',
                'out' => '',
                'partial_since' => 0.0,
                'closing' => false,
            ];
        }
    }

    /**
     * @param array<int, array{stream: resource, buffer: string, out: string, partial_since: float, closing: bool}> $clients
     * @param resource $stream
     */
    private function readClient(array &$clients, $stream): void
    {
        $id = (int)$stream;
        if (!isset($clients[$id])) {
            return;
        }
        $chunk = @fread($stream, self::READ_CHUNK_BYTES);
        if ($chunk === false || ($chunk === '' && feof($stream))) {
            $this->dropClient($clients, $id);
            return;
        }
        if ($chunk === '') {
            return;
        }
        $clients[$id]['buffer'] .= $chunk;

        if (strlen($clients[$id]['buffer']) > Protocol::MAX_LINE_BYTES
            && !str_contains($clients[$id]['buffer'], "\n")) {
            // Over the cap with no newline in sight: say so, then hang up
            // after the error has been flushed.
            $clients[$id]['out'] .= Protocol::encodeError('', sprintf(
                'request line exceeds %d bytes',
                Protocol::MAX_LINE_BYTES,
            ));
            $clients[$id]['buffer'] = '';
            $clients[$id]['closing'] = true;
        }

        while (($pos = strpos($clients[$id]['buffer'], "\n")) !== false) {
            $line = substr($clients[$id]['buffer'], 0, $pos);
            $clients[$id]['buffer'] = substr($clients[$id]['buffer'], $pos + 1);
            $this->queue($clients, $id, $this->handleLine($line));
            if (!isset($clients[$id])) {
                return;
            }
        }

        if ($clients[$id]['buffer'] === '') {
            $clients[$id]['partial_since'] = 0.0;
        } elseif ($clients[$id]['partial_since'] === 0.0) {
            $clients[$id]['partial_since'] = microtime(true);
        }
        $this->flushClient($clients, $stream);
    }

    /**
     * Drop peers that start a line and never finish it.
     *
     * An idle connection is fine (a worker keeps its socket between calls);
     * a half-written line that stops is not, so it is bounded by the read
     * timeout instead of holding a buffer forever.
     *
     * @param array<int, array{stream: resource, buffer: string, out: string, partial_since: float, closing: bool}> $clients
     */
    private function expirePartialLines(array &$clients): void
    {
        $now = microtime(true);
        foreach ($clients as $id => $client) {
            if ($client['partial_since'] > 0.0
                && $now - $client['partial_since'] > $this->readTimeoutSeconds) {
                $this->dropClient($clients, $id);
            }
        }
    }

    /**
     * @param array<int, array{stream: resource, buffer: string, out: string, partial_since: float, closing: bool}> $clients
     */
    private function queue(array &$clients, int $id, string $bytes): void
    {
        if (!isset($clients[$id]) || $bytes === '') {
            return;
        }
        $clients[$id]['out'] .= $bytes;
        $this->flushClient($clients, $clients[$id]['stream']);
    }

    /**
     * @param array<int, array{stream: resource, buffer: string, out: string, partial_since: float, closing: bool}> $clients
     * @param resource $stream
     */
    private function flushClient(array &$clients, $stream): void
    {
        $id = (int)$stream;
        if (!isset($clients[$id])) {
            return;
        }
        if ($clients[$id]['out'] !== '') {
            $written = @fwrite($stream, $clients[$id]['out']);
            if ($written === false) {
                $this->dropClient($clients, $id);
                return;
            }
            $clients[$id]['out'] = substr($clients[$id]['out'], $written);
        }
        if ($clients[$id]['out'] === '' && $clients[$id]['closing']) {
            $this->dropClient($clients, $id);
        }
    }

    /**
     * @param array<int, array{stream: resource, buffer: string, out: string, partial_since: float, closing: bool}> $clients
     */
    private function dropClient(array &$clients, int $id): void
    {
        if (!isset($clients[$id])) {
            return;
        }
        @fclose($clients[$id]['stream']);
        unset($clients[$id]);
    }

    /** Decode, dispatch and encode one request line; never throws. */
    private function handleLine(string $line): string
    {
        if (trim($line) === '') {
            return '';
        }
        $id = '';
        try {
            $request = Protocol::decodeRequest($line);
            $id = $request['id'];
            $reply = $this->dispatch($request['op'], $request['args']);
            return Protocol::encodeReply($id, $reply);
        } catch (GateBusy $e) {
            return Protocol::encodeError($id, $e->getMessage(), 'gate');
        } catch (TransportException $e) {
            return Protocol::encodeError($id, $e->getMessage(), 'transport');
        } catch (\Throwable $e) {
            return Protocol::encodeError($id, $e->getMessage(), 'error');
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function dispatch(string $op, array $args): array
    {
        return match ($op) {
            'request' => $this->doRequest($args),
            'stats' => $this->manager->stats(),
            // A handoff closes every tunnel: keeping the socket would leave
            // the lane served by a cold process and block the successor with
            // AlreadyServed. The reply is written first, then the loop stops.
            'handoff' => $this->handoffAndStop(),
            'rotate' => [
                'rotated' => $this->manager->rotate((string)($args['reason'] ?? 'requested')),
                'stats' => $this->manager->stats(),
            ],
            'pressure' => [
                'rotated' => $this->manager->reportPressure(
                    (string)($args['origin'] ?? ''),
                    (string)($args['kind'] ?? 'empty'),
                ),
                'stats' => $this->manager->stats(),
            ],
            default => throw new EgressException("unknown op: {$op}"),
        };
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    /**
     * Close every tunnel, report the warm-up cost, then let the loop exit so a
     * successor can bind the socket.
     *
     * @return array<string, mixed>
     */
    private function handoffAndStop(): array
    {
        $handoff = $this->manager->handoff();
        $this->stop();
        return $handoff->toArray();
    }

    private function doRequest(array $args): array
    {
        foreach (['origin', 'url'] as $required) {
            if (!is_string($args[$required] ?? null) || $args[$required] === '') {
                throw new EgressException("request: {$required} is required");
            }
        }
        $headers = is_array($args['headers'] ?? null) ? $args['headers'] : [];
        $cleanHeaders = [];
        foreach ($headers as $name => $value) {
            $cleanHeaders[(string)$name] = (string)$value;
        }
        $response = $this->manager->request(
            (string)$args['origin'],
            (string)($args['method'] ?? 'GET'),
            (string)$args['url'],
            $cleanHeaders,
            isset($args['body']) ? (string)$args['body'] : null,
            isset($args['timeout']) ? (float)$args['timeout'] : null,
        );
        return $response->toArray();
    }
}

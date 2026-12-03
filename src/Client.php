<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * A worker's handle on the egress process.
 *
 * Nothing here opens a tunnel: every call is a line on the unix socket, so a
 * caller can be restarted freely without costing a login.
 */
final class Client
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private readonly string $socketPath,
        private readonly float $timeoutSeconds = 30.0,
    ) {
    }

    /**
     * @param array<string, string> $headers
     * @throws EgressException
     */
    public function request(
        string $origin,
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?float $timeoutSeconds = null,
    ): Response {
        $args = [
            'origin' => $origin,
            'method' => strtoupper($method),
            'url' => $url,
            'headers' => $headers,
        ];
        if ($body !== null) {
            $args['body'] = $body;
        }
        if ($timeoutSeconds !== null) {
            $args['timeout'] = $timeoutSeconds;
        }
        $result = $this->call('request', $args);
        $responseHeaders = [];
        foreach ((array)($result['headers'] ?? []) as $name => $value) {
            $responseHeaders[(string)$name] = (string)$value;
        }
        return new Response(
            (int)($result['status'] ?? 0),
            $responseHeaders,
            (string)($result['body'] ?? ''),
            (float)($result['seconds'] ?? 0.0),
        );
    }

    /** @return array<string, mixed> */
    public function stats(): array
    {
        return $this->call('stats', []);
    }

    /** @return array<string, mixed> */
    public function handoff(): array
    {
        return $this->call('handoff', []);
    }

    /** @return array<string, mixed> */
    public function rotate(string $reason = 'requested'): array
    {
        return $this->call('rotate', ['reason' => $reason]);
    }

    /**
     * Tell the process that an exit answered nothing.
     *
     * The library never inspects the answer itself: the caller decides what an
     * empty answer means and says so here. `kind` is the caller's own label.
     *
     * @return array<string, mixed> the rotation verdict and fresh stats
     */
    public function reportPressure(string $origin, string $kind = 'empty'): array
    {
        return $this->call('pressure', ['origin' => $origin, 'kind' => $kind]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws EgressException
     */
    /** Ops that cannot cause a side effect at the origin, so a lost reply is
     *  safe to replay. Everything else (a request, a handoff, a rotation) is
     *  executed by the server exactly once from this client's point of view. */
    private const REPLAYABLE_OPS = ['stats'];

    private function call(string $op, array $args): array
    {
        // A REUSED SOCKET CAN BE CLOSED BETWEEN CALLS; A REQUEST THAT WAS
        // WRITTEN AND LOST MUST NOT BE REPLAYED. The server executes a request
        // synchronously, so "peer closed after the write" and "read timed out"
        // both mean the origin may have acted already. Only a failed CONNECT
        // (nothing was sent) and a read-only op may retry.
        $replayable = in_array($op, self::REPLAYABLE_OPS, true);
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->callOnce($op, $args, $replayable);
            } catch (ConnectionLost $e) {
                $this->close();
                // A read-only op is safe to replay even when the outcome is
                // unknown; anything else only retries a failed CONNECT.
                if ($attempt >= 2 || (!$e->mayRetry() && !$replayable)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callOnce(string $op, array $args, bool $replayable = false): array
    {
        $socket = $this->connect();
        $id = Protocol::newId();
        $line = Protocol::encodeRequest($id, $op, $args);
        $written = @fwrite($socket, $line);
        if ($written === false || $written !== strlen($line)) {
            $this->close();
            throw new ConnectionLost(
                "egress: short write on {$this->socketPath}",
                // Nothing usable reached the server: a connect-level failure.
                true
            );
        }
        $replyLine = Protocol::readLine($socket);
        try {
            $reply = Protocol::decodeReply($replyLine);
        } catch (\JsonException $e) {
            $this->close();
            throw new ConnectionLost("egress: malformed reply from {$this->socketPath}: {$e->getMessage()}");
        }
        if ($reply['id'] !== $id) {
            $this->close();
            throw new ConnectionLost(
                "egress: reply id mismatch on {$this->socketPath}",
                $replayable
            );
        }
        if (!$reply['ok']) {
            $message = $reply['error'] ?? 'unknown egress error';
            throw match ($reply['kind']) {
                'gate' => new GateBusy($message),
                'transport' => new TransportException($message),
                default => new EgressException($message),
            };
        }
        return $reply['result'];
    }

    /** @return resource */
    private function connect()
    {
        if (is_resource($this->socket)) {
            return $this->socket;
        }
        $socket = @stream_socket_client(
            'unix://' . $this->socketPath,
            $errno,
            $errstr,
            $this->timeoutSeconds,
        );
        if ($socket === false) {
            // Nothing was sent: a fresh socket can fix this, whatever the op.
            throw new ConnectionLost(
                "egress: cannot connect to {$this->socketPath}: {$errstr} ({$errno})",
                true
            );
        }
        // A read timeout, not only a connect timeout: the server answers
        // synchronously, so a wedged tunnel must fail this caller instead of
        // hanging every worker that shares the socket.
        stream_set_timeout(
            $socket,
            (int)$this->timeoutSeconds,
            (int)round(($this->timeoutSeconds - (int)$this->timeoutSeconds) * 1_000_000),
        );
        $this->socket = $socket;
        return $socket;
    }

    private function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }
}

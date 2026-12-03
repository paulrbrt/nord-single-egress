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
    private function call(string $op, array $args): array
    {
        // A reused socket can be closed by the peer between calls (a server
        // restart or a handoff). Retry once on a fresh connection: that costs
        // nothing at the gate, because this client opens no tunnel itself.
        // Retry what a fresh socket can fix (write failed, peer closed, no
        // usable reply) and hand back everything else: a server-reported error
        // is the answer, not a connection problem.
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->callOnce($op, $args);
            } catch (ConnectionLost $e) {
                $this->close();
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callOnce(string $op, array $args): array
    {
        $socket = $this->connect();
        $id = Protocol::newId();
        $line = Protocol::encodeRequest($id, $op, $args);
        $written = @fwrite($socket, $line);
        if ($written === false || $written !== strlen($line)) {
            $this->close();
            throw new ConnectionLost("egress: short write on {$this->socketPath}");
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
            throw new ConnectionLost("egress: reply id mismatch on {$this->socketPath}");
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
            throw new EgressException(
                "egress: cannot connect to {$this->socketPath}: {$errstr} ({$errno})"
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

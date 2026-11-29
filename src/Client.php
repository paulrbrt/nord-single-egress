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
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws EgressException
     */
    private function call(string $op, array $args): array
    {
        // A reused socket can be closed by the peer between calls (a server
        // restart or a handoff). Retry once on a fresh connection: that costs
        // nothing at the gate, because this client opens no tunnel itself.
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->callOnce($op, $args);
            } catch (EgressException $e) {
                $this->close();
                if ($attempt >= 2 || !str_contains($e->getMessage(), 'write failed')) {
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
        if (@fwrite($socket, $line) === false) {
            $this->close();
            throw new EgressException("egress: write failed on {$this->socketPath}");
        }
        $replyLine = fgets($socket, Protocol::MAX_LINE_BYTES);
        if ($replyLine === false) {
            $this->close();
            throw new EgressException("egress: no reply on {$this->socketPath}");
        }
        $reply = Protocol::decodeReply($replyLine);
        if ($reply['id'] !== $id) {
            $this->close();
            throw new EgressException('egress: reply id mismatch');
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

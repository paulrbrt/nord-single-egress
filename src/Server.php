<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The one process that owns the tunnels.
 *
 * It listens on a unix socket and answers JSON lines. Workers do not open
 * their own connections; they ask here. That is the whole single-device shape:
 * one process, one gate, one warm set — however many callers there are.
 */
final class Server
{
    /** @var resource|null */
    private $socket = null;

    private bool $running = false;

    public function __construct(
        private readonly Manager $manager,
        private readonly Config $config,
    ) {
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
     */
    public function serve(int $runtimeSeconds = 0): void
    {
        $deadline = $runtimeSeconds > 0 ? microtime(true) + $runtimeSeconds : null;
        $this->bind();
        $this->running = true;
        while ($this->running) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }
            $client = @stream_socket_accept($this->socket, 5.0);
            if ($client === false) {
                continue;
            }
            try {
                $this->handle($client);
            } finally {
                @fclose($client);
            }
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    public function bind(): void
    {
        $path = $this->config->socketPath;
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new EgressException("cannot create socket dir {$dir}");
        }
        if (file_exists($path)) {
            @unlink($path);
        }
        $socket = @stream_socket_server('unix://' . $path, $errno, $errstr);
        if ($socket === false) {
            throw new EgressException("cannot bind {$path}: {$errstr} ({$errno})");
        }
        @chmod($path, 0660);
        $this->socket = $socket;
    }

    /**
     * Serve one connection until the peer closes it.
     *
     * A client keeps its socket for the life of its process (that is why it
     * costs no login), so the connection must carry MANY requests, not one.
     *
     * @param resource $client
     */
    private function handle($client): void
    {
        while (true) {
            $line = fgets($client, Protocol::MAX_LINE_BYTES);
            if ($line === false || trim($line) === '') {
                return;
            }
            $id = '';
            try {
                $request = Protocol::decodeRequest($line);
                $id = $request['id'];
                $reply = $this->dispatch($request['op'], $request['args']);
                $encoded = Protocol::encodeReply($id, $reply);
            } catch (GateBusy $e) {
                $encoded = Protocol::encodeError($id, $e->getMessage(), 'gate');
            } catch (TransportException $e) {
                $encoded = Protocol::encodeError($id, $e->getMessage(), 'transport');
            } catch (\Throwable $e) {
                $encoded = Protocol::encodeError($id, $e->getMessage(), 'error');
            }
            if (@fwrite($client, $encoded) === false) {
                return;
            }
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
            'handoff' => $this->manager->handoff()->toArray(),
            'rotate' => [
                'rotated' => $this->manager->rotate((string)($args['reason'] ?? 'requested')),
                'stats' => $this->manager->stats(),
            ],
            default => throw new EgressException("unknown op: {$op}"),
        };
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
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

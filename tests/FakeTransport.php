<?php

declare(strict_types=1);

namespace NordSingleEgress\Tests;

use NordSingleEgress\ExitPath;
use NordSingleEgress\Response;
use NordSingleEgress\Transport;
use NordSingleEgress\TransportException;

/**
 * In-memory transport: no socket, no VPN, fully deterministic.
 *
 * It records opens and requests so the tests can assert the manager's
 * admission and reuse behaviour, and it can be told to fail on demand.
 */
final class FakeTransport implements Transport
{
    /** @var list<string> exits opened, in order */
    public array $opened = [];

    /** @var list<array{method: string, url: string, body: ?string}> */
    public array $requests = [];

    public bool $open = false;

    public ?ExitPath $exit = null;

    /** @var list<Response> queued answers; empty means a generic 200 */
    public array $queue = [];

    /** @var int how many calls to fail before behaving */
    public int $failures = 0;

    private static int $counter = 0;

    public function open(ExitPath $exit): void
    {
        $this->open = true;
        $this->exit = $exit;
        $this->opened[] = $exit->id;
    }

    public function close(): void
    {
        $this->open = false;
        $this->exit = null;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function currentExit(): ?ExitPath
    {
        return $this->exit;
    }

    public function openedCount(): int
    {
        return count($this->opened);
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?float $timeoutSeconds = null,
    ): Response {
        if (!$this->open) {
            throw new TransportException('fake transport is closed');
        }
        if ($this->failures > 0) {
            $this->failures--;
            throw new TransportException('fake transport failure');
        }
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];
        if ($this->queue !== []) {
            return array_shift($this->queue);
        }
        self::$counter++;
        return new Response(200, ['Content-Type' => 'application/json'], '{"n":' . self::$counter . '}', 0.01);
    }
}

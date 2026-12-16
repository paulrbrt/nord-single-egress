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
 * It records opens, requests and a global open/close event log so the tests
 * can assert the manager's one-handle invariants directly: at most one
 * transport open at any instant, and the old handle closed before its
 * replacement opens. It can be told to fail on demand, fail to open, throw
 * on close, or die mid-request.
 */
final class FakeTransport implements Transport
{
    /** @var list<string> exits opened, in order */
    public array $opened = [];

    /** @var list<array{method: string, url: string, body: ?string}> */
    public array $requests = [];

    public bool $open = false;

    public ?ExitPath $exit = null;

    /** @var int how many calls to fail before behaving */
    public int $failures = 0;

    /** message for failed requests (default: generic fake failure) */
    public ?string $failureMessage = null;

    /** @var int how many open() calls to fail before behaving */
    public int $openFailures = 0;

    /** close() throws (after marking itself closed) when true */
    public bool $closeThrows = false;

    /** a failed request also closes the transport, like a dead tunnel */
    public bool $dieOnFailure = false;

    private static int $counter = 0;

    /** transports open right now, across all instances */
    public static int $liveOpen = 0;

    /** high-water mark of simultaneously open transports */
    public static int $maxLive = 0;

    /** @var list<array{0: string, 1: string, 2: int}> [kind, exit id, live count after] */
    public static array $events = [];

    public static function reset(): void
    {
        self::$liveOpen = 0;
        self::$maxLive = 0;
        self::$events = [];
        self::$counter = 0;
    }

    public function open(ExitPath $exit): void
    {
        if ($this->open) {
            throw new \LogicException('double open on one transport');
        }
        if ($this->openFailures > 0) {
            $this->openFailures--;
            throw new TransportException('fake open failure');
        }
        $this->open = true;
        $this->exit = $exit;
        $this->opened[] = $exit->id;
        self::$liveOpen++;
        self::$maxLive = max(self::$maxLive, self::$liveOpen);
        self::$events[] = ['open', $exit->id, self::$liveOpen];
    }

    public function close(): void
    {
        $exitId = $this->exit?->id ?? '';
        if ($this->open) {
            self::$liveOpen = max(0, self::$liveOpen - 1);
        }
        self::$events[] = ['close', $exitId, self::$liveOpen];
        $this->open = false;
        $this->exit = null;
        if ($this->closeThrows) {
            throw new TransportException('fake close failure');
        }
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
        array $curlOptions = [],
    ): Response {
        if (!$this->open) {
            throw new TransportException('fake transport is closed');
        }
        if ($this->failures > 0) {
            $this->failures--;
            if ($this->dieOnFailure) {
                $exitId = $this->exit?->id ?? '';
                self::$liveOpen = max(0, self::$liveOpen - 1);
                self::$events[] = ['close', $exitId, self::$liveOpen];
                $this->open = false;
                $this->exit = null;
            }
            throw new TransportException($this->failureMessage ?? 'fake transport failure');
        }
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];
        self::$counter++;
        return new Response(200, ['Content-Type' => 'application/json'], '{"n":' . self::$counter . '}', 0.01);
    }
}

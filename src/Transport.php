<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The seam between the manager and the network.
 *
 * A transport opens ONE tunnel — one proxy connection with its credential —
 * and routes every request through it. Swapping it for a fake is how the test
 * suite runs offline: it proves the manager's admission, reuse and rotation
 * logic without a VPN.
 */
interface Transport
{
    /** Open the tunnel for an exit. A fresh tunnel costs a login. */
    public function open(ExitPath $exit): void;

    public function close(): void;

    public function isOpen(): bool;

    /** The exit this transport is currently tunnelled through, if any. */
    public function currentExit(): ?ExitPath;

    /**
     * @param array<string, string> $headers
     * @throws TransportException on a transport-level failure
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?float $timeoutSeconds = null,
        array $curlOptions = [],
    ): Response;

    /** Number of tunnels opened in this process's lifetime (observability). */
    public function openedCount(): int;
}

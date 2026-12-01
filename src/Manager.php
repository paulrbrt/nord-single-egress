<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The single owner of every tunnel in one host.
 *
 * Everything else asks this object for a request; nobody else opens a
 * connection to the provider. That is what keeps a single-device account
 * inside its session cap: N warm tunnels at most, one login behind each, all
 * of them metered by the shared {@see LoginGate}.
 *
 * ## What it guarantees
 *
 * - **Reuse first.** A request to an origin that already holds a warm tunnel
 *   rides it; no new login.
 * - **Bounded warm set.** At most `slots` tunnels; the least-recently-used is
 *   closed before a new one is opened.
 * - **One login per warm tunnel**, taken through the gate *before* the tunnel
 *   opens, so a burst of callers cannot spend the budget twice.
 * - **Rotation is pressure-driven and rate-limited.** A dead tunnel or a wave
 *   of empty answers moves the exit, but never more often than the dwell.
 * - **Handoff is explicit.** The process can hand over with a declared warm
 *   budget instead of dying cold.
 */
final class Manager
{
    /** @var array<string, array{transport: Transport, path: ExitPath, opened: float, used: float, strikes: int}> */
    private array $tunnels = [];

    private int $rotations = 0;

    private int $rotationCursor = 0;

    private ?float $lastRotationAt = null;

    /** @var \Closure(): Transport */
    private \Closure $factory;

    /** @var \Closure(): float */
    private \Closure $now;

    public function __construct(
        private readonly Config $config,
        private readonly LoginGate $gate,
        ?callable $factory = null,
        ?\Closure $now = null,
    ) {
        $this->factory = $factory !== null
            ? \Closure::fromCallable($factory)
            : static fn (): Transport => new CurlTransport();
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    /**
     * Route one request through a warm tunnel for this origin.
     *
     * @param array<string, string> $headers
     * @throws TransportException when the tunnel dies twice
     */
    public function request(
        string $origin,
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?float $timeoutSeconds = null,
    ): Response {
        // Three attempts: the first failure is treated as a blip on a warm
        // tunnel and retried on the SAME tunnel (no login spent); a second
        // straight death means the tunnel is gone, so it is dropped, the exit
        // rotates when the dwell allows, and one fresh attempt is made before
        // the caller sees the error.
        $last = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $tunnel = $this->ensureTunnel($origin);
            $this->tunnels[$origin]['used'] = ($this->now)();
            try {
                return $tunnel->request(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $timeoutSeconds ?? $this->config->requestTimeoutSeconds,
                );
            } catch (TransportException $e) {
                $last = $e;
                $this->tunnels[$origin]['strikes']++;
                if ($this->tunnels[$origin]['strikes'] >= 2) {
                    $this->dropTunnel($origin);
                    $this->rotate('transport strikes');
                }
            }
        }

        throw $last ?? new TransportException('unreachable');
    }

    /** The warm tunnel for an origin, opening one if needed. */
    private function ensureTunnel(string $origin): Transport
    {
        if (isset($this->tunnels[$origin]) && $this->tunnels[$origin]['transport']->isOpen()) {
            return $this->tunnels[$origin]['transport'];
        }
        unset($this->tunnels[$origin]);

        if (count($this->tunnels) >= $this->config->slots) {
            $this->evictLeastRecentlyUsed();
        }

        // The login is paid BEFORE the tunnel opens: a failure to open still
        // spent the provider's budget, and the gate must reflect that.
        $this->gate->acquire($origin);

        $transport = ($this->factory)();
        $exit = $this->nextExit($origin);
        $transport->open($exit);

        $this->tunnels[$origin] = [
            'transport' => $transport,
            'path' => $exit,
            'opened' => ($this->now)(),
            'used' => ($this->now)(),
            'strikes' => 0,
        ];

        return $transport;
    }

    /** Which exit a new tunnel should use. */
    private function nextExit(string $origin): ExitPath
    {
        $paths = $this->config->paths;
        if (count($paths) === 1) {
            return $paths[0];
        }
        // Spread origins across the map rather than pinning every one to the
        // preferred exit; the pin only decides where the FIRST one lands.
        $count = count($paths);
        // The rotation cursor advances on every rotate(), so a rotation really
        // moves the exit even when the map has one pinned path: without it the
        // emptied warm set fell straight back to preferredPath() and rotate()
        // changed nothing. It also spreads origins round-robin instead of by
        // warm-tunnel count, which could hand an in-use exit to a second origin.
        $index = ($this->rotationCursor + count($this->tunnels)) % $count;
        if ($this->tunnels === []) {
            $preferred = $this->config->preferredPath();
            $index = ((int)array_search($preferred, $paths, true)
                + $this->rotationCursor) % $count;
        }
        return $paths[$index];
    }

    private function evictLeastRecentlyUsed(): void
    {
        $oldestKey = null;
        $oldest = INF;
        foreach ($this->tunnels as $origin => $row) {
            if ($row['used'] < $oldest) {
                $oldest = $row['used'];
                $oldestKey = $origin;
            }
        }
        if ($oldestKey !== null) {
            $this->dropTunnel($oldestKey);
        }
    }

    private function dropTunnel(string $origin): void
    {
        if (isset($this->tunnels[$origin])) {
            $this->tunnels[$origin]['transport']->close();
            unset($this->tunnels[$origin]);
        }
    }

    /**
     * Move the exit: close every tunnel and let the next request re-open.
     *
     * Rate-limited by `rotationDwellSeconds`; a rotation inside the dwell is
     * refused and reported instead of fighting the provider every second.
     */
    public function rotate(string $reason = 'manual'): bool
    {
        $now = ($this->now)();
        if ($this->lastRotationAt !== null
            && $now - $this->lastRotationAt < $this->config->rotationDwellSeconds) {
            return false;
        }
        foreach (array_keys($this->tunnels) as $origin) {
            $this->dropTunnel($origin);
        }
        $this->rotationCursor++;
        $this->rotations++;
        $this->lastRotationAt = $now;
        return true;
    }

    /**
     * Close everything and report what the successor will have to warm.
     *
     * The record is the honest cost of a handoff: one login per warm origin,
     * spent at the gate's rate, not instantly.
     */
    public function handoff(): Handoff
    {
        $warm = [];
        foreach ($this->tunnels as $origin => $row) {
            $warm[] = ['origin' => $origin, 'exit' => $row['path']->label()];
        }
        foreach (array_keys($this->tunnels) as $origin) {
            $this->dropTunnel($origin);
        }
        return new Handoff($warm, $this->config->loginWindowSeconds);
    }

    /** @return array<string, mixed> */
    public function stats(): array
    {
        $warm = [];
        foreach ($this->tunnels as $origin => $row) {
            $warm[] = [
                'origin' => $origin,
                'exit' => $row['path']->label(),
                'age_s' => round(($this->now)() - $row['opened'], 1),
                'strikes' => $row['strikes'],
            ];
        }
        return [
            'warm' => $warm,
            'warm_count' => count($warm),
            'slots' => $this->config->slots,
            'rotations' => $this->rotations,
            'last_rotation_at' => $this->lastRotationAt,
            'gate_wait_s' => round($this->gate->remaining(), 3),
            'paths' => array_map(static fn (ExitPath $p): array => $p->toArray(), $this->config->paths),
        ];
    }

    /** Warm origins, for tests and status output. @return list<string> */
    public function warmOrigins(): array
    {
        return array_keys($this->tunnels);
    }
}

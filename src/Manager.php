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
 *   opens, so a burst of callers cannot spend the budget twice. The gate is
 *   metered per credential, not per origin: ten origins are still one account.
 * - **Rotation is pressure-driven and rate-limited.** A dead tunnel or a wave
 *   of empty answers moves the exit, but never more often than the dwell.
 * - **A pressured exit rests.** After a pressure report its cooldown keeps it
 *   out of new tunnels until it expires, so a wave rotates once and stays off
 *   the bad exit instead of bouncing back to it.
 * - **Handoff is explicit.** The process can hand over with a declared warm
 *   budget instead of dying cold.
 */
final class Manager
{
    /** @var array<string, array{transport: Transport, path: ExitPath, opened: float, used: float, strikes: int, lease: ?string}> */
    private array $tunnels = [];

    /** @var array<string, array{pressure: int, cooling_until: ?float}> keyed by exit id */
    private array $exitPressure = [];

    private int $rotations = 0;

    private int $rotationCursor = 0;

    private ?float $lastRotationAt = null;

    /** @var \Closure(): Transport */
    private \Closure $factory;

    /** @var \Closure(): float */
    private \Closure $now;

    private ?SessionGate $sessionGate;

    /** Release attempts that failed (the lease is reaped by expiry). */
    private int $releaseFailures = 0;

    public function __construct(
        private readonly Config $config,
        private readonly LoginGate $gate,
        ?callable $factory = null,
        ?\Closure $now = null,
        ?SessionGate $sessionGate = null,
    ) {
        // THE CONCURRENT CAP IS THE REAL SINGLE-DEVICE SHAPE. When it is
        // configured, a tunnel takes a lease before it opens and gives it back
        // when it closes, so healthy churn (reconnects, rotations, restarts)
        // never spends a login budget the account never had.
        $this->sessionGate = $sessionGate;
        if ($this->sessionGate === null && $this->config->maxConcurrentSessions > 0) {
            // FAIL FAST at the cap: this manager is called from a
            // single-threaded server, so a multi-second gate wait would freeze
            // every other client. One evict-and-retry is the only queue; the
            // caller decides whether to retry later. A gate that cannot be
            // built fails construction loudly: a cap silently off is not a
            // degraded mode, it is an unbounded tunnel owner.
            try {
                $this->sessionGate = new SessionGate(
                    $this->config->stateDir,
                    $this->config->maxConcurrentSessions,
                    $this->config->sessionLeaseSeconds,
                    0,
                );
            } catch (\Throwable $e) {
                throw new EgressException(
                    'session gate required by maxConcurrentSessions could not be built: '
                    . $e->getMessage(),
                    0,
                    $e,
                );
            }
        }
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
        // ONLY IDEMPOTENT METHODS MAY BE REPLAYED. A POST that reached the
        // origin and lost its reply looks identical to one that never arrived,
        // and re-sending it can apply the same action twice.
        $method = strtoupper($method);
        $attempts = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) ? 3 : 1;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $tunnel = $this->ensureTunnel($origin);
            $this->tunnels[$origin]['used'] = ($this->now)();
            try {
                $response = $tunnel->request(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $timeoutSeconds ?? $this->config->requestTimeoutSeconds,
                );
                // A served request clears the strike count: only two STRAIGHT
                // deaths may drop a healthy tunnel.
                $this->tunnels[$origin]['strikes'] = 0;
                return $response;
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
        if (isset($this->tunnels[$origin]) && !$this->tunnels[$origin]['transport']->isOpen()) {
            // A transport that closed itself still holds a lease: drop it
            // through the one path that closes and releases.
            $this->dropTunnel($origin);
        }
        if (isset($this->tunnels[$origin]) && $this->tunnels[$origin]['transport']->isOpen()) {
            // A warm tunnel whose lease has expired is NOT counted by the gate
            // any more: reusing it would silently exceed the concurrent cap.
            $lease = $this->tunnels[$origin]['lease'] ?? null;
            if ($lease !== null && $this->sessionGate !== null
                && !$this->sessionGate->touch((string)$lease, $this->config->loginGateKey)) {
                $this->dropTunnel($origin);
            } else {
                return $this->tunnels[$origin]['transport'];
            }
        }
        if (count($this->tunnels) >= $this->config->slots) {
            $this->evictLeastRecentlyUsed();
        }

        // A CONCURRENT LEASE, when the account is limited by open tunnels.
        // It is taken BEFORE the tunnel opens: a failure to open still holds a
        // real session at the provider until it is closed.
        $lease = null;
        if ($this->sessionGate !== null) {
            try {
                $lease = $this->sessionGate->acquire($this->config->loginGateKey);
            } catch (GateBusy $busy) {
                // At the fleet cap: freeing our own least-recently-used tunnel
                // is the first move, before failing the new origin.
                $this->evictLeastRecentlyUsed();
                $lease = $this->sessionGate->acquire($this->config->loginGateKey);
            }
        }
        // A RATE gate only when the caller configured one: loginLimit <= 0
        // means this provider does not rate-limit logins (measured on NordVPN),
        // and a rate gate would only refuse logins the account allows.
        if ($this->config->loginLimit > 0) {
            try {
                $this->gate->acquire($this->config->loginGateKey);
            } catch (\Throwable $e) {
                if ($lease !== null) {
                    $this->sessionGate?->release($lease, $this->config->loginGateKey);
                }
                throw $e;
            }
        }

        $exit = $this->nextExit();
        $transport = null;
        try {
            $transport = ($this->factory)();
            $transport->open($exit);
        } catch (\Throwable $e) {
            // The transport may have reached the provider before it threw:
            // close it, or the lease is freed while a real session stays open.
            if ($transport instanceof Transport) {
                try {
                    $transport->close();
                } catch (\Throwable) {
                }
            }
            if ($lease !== null) {
                $this->sessionGate?->release($lease, $this->config->loginGateKey);
            }
            throw $e;
        }

        $this->tunnels[$origin] = [
            'transport' => $transport,
            'path' => $exit,
            'opened' => ($this->now)(),
            'used' => ($this->now)(),
            'strikes' => 0,
            'lease' => $lease,
        ];

        return $transport;
    }

    /** Which exit a new tunnel should use. */
    private function nextExit(): ExitPath
    {
        $paths = $this->config->paths;
        $count = count($paths);
        if ($count === 1) {
            return $paths[0];
        }

        $now = ($this->now)();
        // A cooling exit is skipped until its cooldown expires. When every
        // exit is cooling the request still has to run, so the one that cools
        // first wins: refusing to open a tunnel would be worse than a bad exit.
        $usable = [];
        foreach ($paths as $index => $path) {
            $until = $this->exitPressure[$path->id]['cooling_until'] ?? null;
            if ($until === null || $until <= $now) {
                $usable[] = $index;
            }
        }
        if ($usable === []) {
            $earliest = 0;
            $earliestUntil = INF;
            foreach ($paths as $index => $path) {
                $until = $this->exitPressure[$path->id]['cooling_until'] ?? 0.0;
                if ($until < $earliestUntil) {
                    $earliestUntil = $until;
                    $earliest = $index;
                }
            }
            $usable = [$earliest];
        }

        // How many warm tunnels already ride each exit: spreading means the
        // least-used usable exit, never one another origin is already on.
        $usage = array_fill(0, $count, 0);
        foreach ($this->tunnels as $row) {
            foreach ($paths as $index => $path) {
                if ($path->id === $row['path']->id) {
                    $usage[$index]++;
                    break;
                }
            }
        }

        // The pin decides where the first tunnel lands; the rotation cursor
        // decides where the next one lands after rotate(). Without the cursor
        // an emptied warm set fell straight back to preferredPath() and a
        // rotation changed nothing.
        $start = (int)array_search($this->config->preferredPath(), $paths, true);
        $best = $usable[0];
        $bestScore = PHP_INT_MAX;
        for ($step = 0; $step < $count; $step++) {
            $index = ($start + $this->rotationCursor + $step) % $count;
            if (!in_array($index, $usable, true)) {
                continue;
            }
            if ($usage[$index] < $bestScore) {
                $bestScore = $usage[$index];
                $best = $index;
            }
        }

        return $paths[$best];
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
        if (!isset($this->tunnels[$origin])) {
            return;
        }
        // Unset BEFORE any I/O or gate call: if close() or release() throws,
        // the tunnel must not stay in the map holding a lease forever.
        $row = $this->tunnels[$origin];
        unset($this->tunnels[$origin]);
        try {
            $row['transport']->close();
        } catch (\Throwable) {
            // A close that throws is still a closed tunnel for our purposes.
        }
        if (($row['lease'] ?? null) !== null) {
            try {
                // The session is really closed: give the concurrent slot back
                // at once rather than waiting for the lease to expire.
                $this->sessionGate?->release((string)$row['lease'], $this->config->loginGateKey);
            } catch (\Throwable $e) {
                // The lease expires on its own; a close path must not throw,
                // but a silent capacity leak is worth a log line.
                ++$this->releaseFailures;
                @error_log('nord-egress: session lease release failed: ' . $e->getMessage());
            }
        }
    }

    public function __destruct()
    {
        try {
            foreach (array_keys($this->tunnels) as $origin) {
                $this->dropTunnel($origin);
            }
        } catch (\Throwable) {
            // Never throw during shutdown.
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
     * Record that an exit answered nothing, and rotate away from it.
     *
     * This is the caller's report, not the library's inference: a request that
     * returned an empty answer is only pressure in the caller's domain, so the
     * caller says "this exit answered nothing" and the library never asks why.
     * `$kind` is the caller's own label, carried into the rotation reason.
     *
     * The exit that served `$origin` is put on cooldown for the rotation dwell,
     * so {@see nextExit()} skips it even when the rotation itself is refused by
     * the dwell. Reports for an origin with no warm tunnel are ignored: there
     * is no exit to attribute them to.
     *
     * @return bool true when the exit actually moved (rotation respects the dwell)
     */
    public function reportPressure(string $origin, string $kind = 'empty'): bool
    {
        if (!isset($this->tunnels[$origin])) {
            return false;
        }
        $exitId = $this->tunnels[$origin]['path']->id;
        $row = $this->exitPressure[$exitId] ?? ['pressure' => 0, 'cooling_until' => null];
        $row['pressure']++;
        $row['cooling_until'] = ($this->now)() + $this->config->rotationDwellSeconds;
        $this->exitPressure[$exitId] = $row;
        $label = trim($kind) === '' ? 'empty' : $kind;
        return $this->rotate('pressure: ' . $label);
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
        $parallel = $this->config->loginLimit < 1;
        return new Handoff($warm, $this->config->loginWindowSeconds, $parallel);
    }

    /** @return array<string, mixed> */
    public function stats(): array
    {
        $now = ($this->now)();
        $warm = [];
        foreach ($this->tunnels as $origin => $row) {
            $warm[] = [
                'origin' => $origin,
                'exit' => $row['path']->label(),
                'age_s' => round($now - $row['opened'], 1),
                'strikes' => $row['strikes'],
            ];
        }
        $pressure = [];
        foreach ($this->config->paths as $path) {
            $row = $this->exitPressure[$path->id] ?? ['pressure' => 0, 'cooling_until' => null];
            $until = $row['cooling_until'];
            $pressure[$path->id] = [
                'pressure' => $row['pressure'],
                'cooling_until' => $until,
                'cooling_s' => $until === null ? 0.0 : round(max(0.0, $until - $now), 3),
            ];
        }
        return [
            'warm' => $warm,
            'warm_count' => count($warm),
            'slots' => $this->config->slots,
            'rotations' => $this->rotations,
            'last_rotation_at' => $this->lastRotationAt,
            'gate_wait_s' => $this->config->loginLimit > 0
                ? round($this->gate->remaining($this->config->loginGateKey), 3)
                : null,
            'sessions' => $this->sessionGate?->status($this->config->loginGateKey),
            'lease_release_failures' => $this->releaseFailures,
            'paths' => array_map(static fn (ExitPath $p): array => $p->toArray(), $this->config->paths),
            'pressure' => $pressure,
        ];
    }

    /**
     * Refresh every live lease, dropping tunnels whose lease was lost.
     *
     * Call this from the serving loop (every lease_seconds/3): a warm tunnel
     * that sits idle between requests must not expire out of the cap, and a
     * lease lost to a crashed sibling must not keep a tunnel in the map.
     *
     * @return int number of tunnels dropped
     */
    public function heartbeat(): int
    {
        if ($this->sessionGate === null) {
            return 0;
        }
        $dropped = 0;
        foreach (array_keys($this->tunnels) as $origin) {
            $lease = $this->tunnels[$origin]['lease'] ?? null;
            if ($lease === null) {
                continue;
            }
            if (!$this->sessionGate->touch((string)$lease, $this->config->loginGateKey)) {
                $this->dropTunnel($origin);
                $dropped++;
            }
        }
        return $dropped;
    }

    /** Warm origins, for tests and status output. @return list<string> */
    public function warmOrigins(): array
    {
        return array_keys($this->tunnels);
    }
}

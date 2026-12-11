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
 * - **A pressured exit is passed over.** After a pressure report new tunnels
 *   prefer exits standing unpressured, so a wave rotates once and stays off
 *   the bad exit instead of bouncing back to it; a successful open on the
 *   pressured exit clears its pressure. Nothing rests on a timer.
 * - **Handoff is explicit.** The process can hand over with a declared warm
 *   budget instead of dying cold.
 *
 * Server selection is the CONSUMER's policy, never the library's: which
 * exits are candidates, which are excluded, and which one a new tunnel (or
 * a standby) uses are the protected hooks candidatePaths(),
 * excludedServerIds(), pickExit() and pickStandby(). The defaults below
 * reproduce the historical behaviour (least-used, then least-pressured,
 * walking from the pin); a consumer that has learned some servers always
 * shed overrides excludedServerIds() from its own ledger and this class
 * never chooses a server on its own initiative beyond those defaults.
 */
class Manager
{
    /** @var array<string, array{transport: Transport, path: ExitPath, opened: float, used: float, strikes: int, lease: ?string}> */
    private array $tunnels = [];

    /** @var array<string, array{pressure: int}> keyed by exit id */
    private array $exitPressure = [];

    /**
     * STANDBY MODE: one pre-opened alternate tunnel PER SERVED ORIGIN,
     * held ready on a different exit so a rotation swaps that origin to
     * it with NO new login and closes only the pressured exit. A curl
     * transport is bound to one proxy endpoint, so alternates are never
     * shared across origins. Empty in single mode.
     *
     * @var array<string, array{transport: Transport, path: ExitPath, lease: ?string, opened: float}>
     */
    private array $standby = [];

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
        // A successful open is the evidence that clears this exit's pressure.
        unset($this->exitPressure[$exit->id]);

        // STANDBY MODE: keep one alternate tunnel per origin pre-opened on
        // a different exit, so a later rotation swaps to it with no new
        // login. Best-effort: a standby that fails to open degrades to
        // single-mode rotation for that origin, never fails the request.
        if ($this->config->rotationMode === 'standby') {
            $this->openStandby($origin);
        }

        return $transport;
    }

    /**
     * Open this origin's standby alternate on the exit pickStandby()
     * chooses (not the serving tunnel's exit, unpressured by default).
     * Best-effort: returns false (no standby) when the cap or the gate
     * refuses — rotation then falls back to the single-mode
     * close-and-reopen for that origin.
     */
    private function openStandby(string $origin): bool
    {
        if (isset($this->standby[$origin])) {
            return true;
        }
        if (!isset($this->tunnels[$origin])) {
            return false;
        }
        // Cap headroom: serving tunnels + all standbys must fit.
        if ($this->config->maxConcurrentSessions > 0
            && count($this->tunnels) + count($this->standby) + 1
                > $this->config->maxConcurrentSessions) {
            return false;
        }
        $servingExit = $this->tunnels[$origin]['path']->id;
        $candidates = $this->candidatePaths();
        if (count($candidates) < 2) {
            return false;
        }
        $pressureById = [];
        foreach ($candidates as $path) {
            $pressureById[$path->id] = (int)($this->exitPressure[$path->id]['pressure'] ?? 0);
        }
        $candidate = $this->pickStandby($candidates, $servingExit, $pressureById);
        if ($candidate === null) {
            return false;
        }
        $lease = null;
        if ($this->sessionGate !== null) {
            try {
                $lease = $this->sessionGate->acquire($this->config->loginGateKey);
            } catch (\Throwable) {
                return false;
            }
        }
        if ($this->config->loginLimit > 0) {
            try {
                $this->gate->acquire($this->config->loginGateKey);
            } catch (\Throwable) {
                if ($lease !== null) {
                    $this->sessionGate?->release($lease, $this->config->loginGateKey);
                }
                return false;
            }
        }
        $transport = null;
        try {
            $transport = ($this->factory)();
            $transport->open($candidate);
        } catch (\Throwable) {
            if ($transport instanceof Transport) {
                try {
                    $transport->close();
                } catch (\Throwable) {
                }
            }
            if ($lease !== null) {
                $this->sessionGate?->release($lease, $this->config->loginGateKey);
            }
            return false;
        }
        unset($this->exitPressure[$candidate->id]);
        $this->standby[$origin] = [
            'transport' => $transport,
            'path' => $candidate,
            'opened' => ($this->now)(),
            'lease' => $lease,
        ];
        return true;
    }

    /** Close one origin's standby tunnel and release its lease. */
    private function dropStandby(string $origin): void
    {
        if (!isset($this->standby[$origin])) {
            return;
        }
        $row = $this->standby[$origin];
        unset($this->standby[$origin]);
        try {
            $row['transport']->close();
        } catch (\Throwable) {
        }
        if (($row['lease'] ?? null) !== null) {
            try {
                $this->sessionGate?->release((string)$row['lease'], $this->config->loginGateKey);
            } catch (\Throwable) {
                ++$this->releaseFailures;
            }
        }
    }

    /** Close every standby tunnel (rotation fallback, handoff, destruct). */
    private function dropAllStandby(): void
    {
        foreach (array_keys($this->standby) as $origin) {
            $this->dropStandby($origin);
        }
    }

    /**
     * The exits new tunnels may use, in preference order: the configured
     * paths minus excludedServerIds(). Consumer-overridable inclusion
     * policy; the default configured set is the historical behaviour.
     *
     * @return list<ExitPath>
     */
    protected function candidatePaths(): array
    {
        $excluded = $this->excludedServerIds();
        if ($excluded === []) {
            return $this->config->paths;
        }
        return array_values(array_filter(
            $this->config->paths,
            static fn (ExitPath $p): bool => !in_array($p->id, $excluded, true),
        ));
    }

    /**
     * Server ids excluded from new tunnels, in the consumer's own terms
     * (for example exits its ledger proves shed every time). The library
     * keeps no such list of its own: exclusion is application knowledge.
     *
     * @return list<string>
     */
    protected function excludedServerIds(): array
    {
        return [];
    }

    /**
     * Which candidate a new tunnel uses. Default: least-used exit, then
     * least-pressured, walking from the pin plus the rotation cursor —
     * spreading means the least-used exit, and a pressured exit is
     * passed over while any exit stands unpressured. When every exit is
     * pressured the least-pressured wins: refusing to open a tunnel
     * would be worse than a bad exit. No timers anywhere. A consumer
     * overrides this to impose its own order (freshest-validated,
     * round-robin, provider-reported health, ...).
     *
     * @param list<ExitPath> $candidates
     * @param array<string, int> $usageById warm tunnels per exit id
     * @param array<string, int> $pressureById pressure reports per exit id
     */
    protected function pickExit(array $candidates, array $usageById, array $pressureById): ?ExitPath
    {
        $count = count($candidates);
        if ($count === 0) {
            return null;
        }
        // The pin decides where the first tunnel lands; the rotation cursor
        // decides where the next one lands after rotate(). Without the cursor
        // an emptied warm set fell straight back to preferredPath() and a
        // rotation changed nothing.
        $start = array_search($this->config->preferredPath(), $candidates, true);
        $start = $start === false ? 0 : (int)$start;
        $best = ($start + $this->rotationCursor) % $count;
        $bestScore = PHP_INT_MAX;
        for ($step = 0; $step < $count; $step++) {
            $index = ($start + $this->rotationCursor + $step) % $count;
            $score = ($usageById[$candidates[$index]->id] ?? 0) * 1000
                + ($pressureById[$candidates[$index]->id] ?? 0);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $index;
            }
        }
        return $candidates[$best];
    }

    /**
     * Which candidate a standby tunnel uses. Default: the first
     * candidate that is not the serving exit and stands unpressured.
     * Consumer-overridable like pickExit().
     *
     * @param list<ExitPath> $candidates
     * @param array<string, int> $pressureById
     */
    protected function pickStandby(array $candidates, string $servingExitId, array $pressureById): ?ExitPath
    {
        foreach ($candidates as $path) {
            if ($path->id === $servingExitId) {
                continue;
            }
            if (($pressureById[$path->id] ?? 0) > 0) {
                continue;
            }
            return $path;
        }
        return null;
    }

    /** Which exit a new tunnel should use. */
    private function nextExit(): ExitPath
    {
        $candidates = $this->candidatePaths();
        if ($candidates === []) {
            // Every configured exit excluded by the consumer: the pin
            // path is the only honest fallback (one login, no spread).
            return $this->config->preferredPath();
        }
        if (count($candidates) === 1) {
            return $candidates[0];
        }
        $usageById = [];
        $pressureById = [];
        foreach ($candidates as $path) {
            $usageById[$path->id] = 0;
            $pressureById[$path->id] = (int)($this->exitPressure[$path->id]['pressure'] ?? 0);
        }
        foreach ($this->tunnels as $row) {
            if (isset($usageById[$row['path']->id])) {
                $usageById[$row['path']->id]++;
            }
        }
        return $this->pickExit($candidates, $usageById, $pressureById) ?? $candidates[0];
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
            $this->dropAllStandby();
            foreach (array_keys($this->tunnels) as $origin) {
                $this->dropTunnel($origin);
            }
        } catch (\Throwable) {
            // Never throw during shutdown.
        }
    }

    /**
     * Move the exit.
     *
     * SINGLE MODE (default): close every tunnel and let the next request
     * re-open — one login per warm origin, spent at the gate's rate.
     *
     * STANDBY MODE: swap to the pre-opened alternate tunnel with NO new
     * login. Only tunnels riding the pressured exit(s) close; tunnels on
     * other exits keep serving. The standby slot refills lazily on the
     * next successful open (see ensureTunnel).
     *
     * Rate-limited by `rotationDwellSeconds` in both modes; a rotation
     * inside the dwell is refused and reported instead of fighting the
     * provider every second.
     */
    public function rotate(string $reason = 'manual'): bool
    {
        $now = ($this->now)();
        if ($this->lastRotationAt !== null
            && $now - $this->lastRotationAt < $this->config->rotationDwellSeconds) {
            return false;
        }
        $hasStandby = false;
        if ($this->config->rotationMode === 'standby') {
            foreach ($this->standby as $sb) {
                if ($sb['transport']->isOpen()) {
                    $hasStandby = true;
                    break;
                }
            }
        }
        if ($hasStandby) {
            $this->rotateToStandby();
            $this->rotations++;
            $this->lastRotationAt = $now;
            // Refill alternates lazily for origins still serving.
            foreach (array_keys($this->tunnels) as $origin) {
                $this->openStandby($origin);
            }
            return true;
        }
        foreach (array_keys($this->tunnels) as $origin) {
            $this->dropTunnel($origin);
        }
        $this->dropAllStandby();
        $this->rotationCursor++;
        $this->rotations++;
        $this->lastRotationAt = $now;
        return true;
    }

    /**
     * Graceful swap: for each origin riding a pressured exit with a
     * standby ready, promote its alternate to serving and close only the
     * pressured tunnel. Origins without a standby (or unpressured) keep
     * serving untouched; the next request on a swapped origin rides the
     * alternate with no new login.
     */
    private function rotateToStandby(): void
    {
        $pressured = [];
        foreach ($this->exitPressure as $exitId => $row) {
            if ((int)($row['pressure'] ?? 0) > 0) {
                $pressured[$exitId] = true;
            }
        }
        foreach (array_keys($this->tunnels) as $origin) {
            $row = $this->tunnels[$origin];
            if (!isset($pressured[$row['path']->id])) {
                continue;
            }
            $sb = $this->standby[$origin] ?? null;
            if ($sb === null || !$sb['transport']->isOpen()) {
                continue;
            }
            unset($this->standby[$origin]);
            $oldLease = $row['lease'];
            try {
                $row['transport']->close();
            } catch (\Throwable) {
            }
            if ($oldLease !== null) {
                $this->sessionGate?->release((string)$oldLease, $this->config->loginGateKey);
            }
            $this->tunnels[$origin] = [
                'transport' => $sb['transport'],
                'path' => $sb['path'],
                'opened' => $row['opened'],
                'used' => ($this->now)(),
                'strikes' => 0,
                'lease' => $sb['lease'],
            ];
        }
        $this->rotationCursor++;
    }

    /**
     * Record that an exit answered nothing, and rotate away from it.
     *
     * This is the caller's report, not the library's inference: a request that
     * returned an empty answer is only pressure in the caller's domain, so the
     * caller says "this exit answered nothing" and the library never asks why.
     * `$kind` is the caller's own label, carried into the rotation reason.
     *
     * The exit that served `$origin` takes the pressure, so
     * {@see nextExit()} passes it over for new tunnels even when the rotation
     * itself is refused by the dwell. A successful open on that exit clears
     * the pressure. Reports for an origin with no warm tunnel are ignored:
     * there is no exit to attribute them to.
     *
     * @return bool true when the exit actually moved (rotation respects the dwell)
     */
    public function reportPressure(string $origin, string $kind = 'empty'): bool
    {
        if (!isset($this->tunnels[$origin])) {
            return false;
        }
        $exitId = $this->tunnels[$origin]['path']->id;
        $row = $this->exitPressure[$exitId] ?? ['pressure' => 0];
        $row['pressure']++;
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
        $this->dropAllStandby();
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
            $row = $this->exitPressure[$path->id] ?? ['pressure' => 0];
            $pressure[$path->id] = ['pressure' => $row['pressure']];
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

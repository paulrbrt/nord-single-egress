<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The single owner of the one tunnel in one host.
 *
 * ONE HANDLE, EVER. This Manager holds at most one transport at any
 * instant: every origin rides the same handle, pounded request after
 * request. A tunnel is minted only when none exists (first use, after a
 * death, after a rotation), and the old handle is DESTROYED — closed and
 * dropped — before a new one is minted, so this process never holds two
 * provider connections at once. That is the single-device shape: one live
 * connection, one login behind it, no churn.
 *
 * ## What it guarantees
 *
 * - **Reuse first.** A live handle serves every origin; no new login.
 * - **Destroy before mint.** Rotation, a dead tunnel, lease loss and
 *   handoff all close the handle completely before anything opens its
 *   replacement. There is never a moment with two live handles.
 * - **Logins paced, never queued.** A mint takes the login gate first
 *   (default 3 per 600 s per credential), fail-fast: a refused mint
 *   surfaces immediately and no request ever waits.
 * - **Rotation is pressure-driven and dwell-limited.** A dead handle or a
 *   caller's pressure report moves the exit, but never more often than
 *   the dwell. The dwell never delays a request: requests ride the live
 *   handle or mint on the landing exit.
 * - **A pressured exit is passed over.** After a pressure report the next
 *   mint prefers exits standing unpressured; a successful open clears
 *   the pressure. Nothing rests on a timer.
 * - **Handoff is explicit** with a paced warm-up budget: the successor
 *   re-logins once, inside the same login rate.
 *
 * Server selection is the CONSUMER's policy, never the library's: which
 * exits are candidates, which are excluded, and which one a new tunnel
 * uses are the protected hooks candidatePaths(), excludedServerIds()
 * and pickExit(). The defaults are least-used, then least-pressured,
 * walking from the pin; a consumer
 * that has learned some servers always shed overrides
 * excludedServerIds() from its own ledger and this class never chooses
 * a server on its own initiative beyond those defaults.
 */
class Manager
{
    /**
     * The one live tunnel, or null between destroy and mint.
     *
     * @var array{transport: Transport, path: ExitPath, opened: float, strikes: int, lease: ?string}|null
     */
    private ?array $live = null;

    /** @var array<string, true> origins the live handle has served since its mint */
    private array $servedOrigins = [];

    private ?string $lastOrigin = null;

    /** @var array<string, array{pressure: int}> keyed by exit id */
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
        // THE CONCURRENT CAP IS THE ACCOUNT'S DEVICE LIMIT. When it is
        // configured, the one tunnel takes a lease before it opens and
        // gives it back when it is destroyed, so healthy churn (reconnects,
        // rotations, restarts) never exceeds the cap from this process.
        $this->sessionGate = $sessionGate;
        if ($this->sessionGate === null && $this->config->maxConcurrentSessions > 0) {
            // FAIL FAST at the cap: this manager is called from a
            // single-threaded server, so a multi-second gate wait would freeze
            // every other client. A gate that cannot be built fails
            // construction loudly: a cap silently off is not a degraded mode,
            // it is an unbounded tunnel owner.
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
     * Route one request through the one live handle.
     *
     * @param array<string, string> $headers
     * @throws TransportException when the handle dies twice
     * @throws GateBusy when the login/session gate refuses a mint (fail-fast)
     * @throws EgressException on gate state failures
     */
    public function request(
        string $origin,
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?float $timeoutSeconds = null,
    ): Response {
        // Three attempts: the first failure is treated as a blip on the live
        // handle and retried on the SAME handle (no login spent); a second
        // straight death means the handle is gone, so it is destroyed
        // completely, the exit rotates when the dwell allows, and one fresh
        // attempt is made before the caller sees the error.
        $last = null;
        // ONLY IDEMPOTENT METHODS MAY BE REPLAYED. A POST that reached the
        // origin and lost its reply looks identical to one that never arrived,
        // and re-sending it can apply the same action twice.
        $method = strtoupper($method);
        $attempts = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) ? 3 : 1;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $transport = $this->ensureTransport();
            $this->servedOrigins[$origin] = true;
            $this->lastOrigin = $origin;
            try {
                $response = $transport->request(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $timeoutSeconds ?? $this->config->requestTimeoutSeconds,
                );
                // A served request clears the strike count: only two STRAIGHT
                // deaths may drop a healthy handle.
                $this->live['strikes'] = 0;
                return $response;
            } catch (TransportException $e) {
                $last = $e;
                if ($this->live !== null) {
                    $this->live['strikes']++;
                    if ($this->live['strikes'] >= 2) {
                        $this->destroyLive();
                        $this->rotate('transport strikes');
                    }
                }
            }
        }

        throw $last ?? new TransportException('unreachable');
    }

    /**
     * The one live handle, minting it if none exists.
     *
     * Mint discipline: the old handle is destroyed completely BEFORE the
     * replacement is opened — close, lease release, state dropped — so at
     * no instant do two provider connections exist in this process.
     */
    private function ensureTransport(): Transport
    {
        if ($this->live !== null) {
            if (!$this->live['transport']->isOpen()) {
                // A transport that closed itself still holds a lease: destroy
                // it through the one path that closes and releases.
                $this->destroyLive();
            } else {
                // A live handle whose lease has expired is NOT counted by the
                // gate any more: reusing it would silently exceed the
                // concurrent cap. Destroy it before re-minting.
                $lease = $this->live['lease'] ?? null;
                if ($lease === null || $this->sessionGate === null
                    || $this->sessionGate->touch((string)$lease, $this->config->loginGateKey)) {
                    return $this->live['transport'];
                }
                $this->destroyLive();
            }
        }

        // A CONCURRENT LEASE, when the account is limited by open tunnels.
        // It is taken BEFORE the handle opens: a failure to open still holds
        // a real session at the provider until it is closed. Fail-fast:
        // the gate is built with wait 0, so a refusal surfaces at once.
        $lease = null;
        if ($this->sessionGate !== null) {
            $lease = $this->sessionGate->acquire($this->config->loginGateKey);
        }
        // The login rate gate: taken before every mint, fail-fast. With one
        // handle ever, mints happen only on first use, death and rotation,
        // so the default 3 per 600 s is a backstop against shed storms,
        // never a queue. 0 = the caller asserts no rate limit.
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

        $this->live = [
            'transport' => $transport,
            'path' => $exit,
            'opened' => ($this->now)(),
            'strikes' => 0,
            'lease' => $lease,
        ];
        $this->servedOrigins = [];
        // A successful open is the evidence that clears this exit's pressure.
        unset($this->exitPressure[$exit->id]);

        return $transport;
    }

    /**
     * Destroy the live handle completely: close it, release its lease, drop
     * every reference. This is the only teardown path — rotation, death,
     * lease loss, handoff and destruct all go through here, and a new
     * handle is minted only after this returns.
     */
    private function destroyLive(): void
    {
        if ($this->live === null) {
            return;
        }
        // Drop state BEFORE any I/O or gate call: if close() or release()
        // throws, the handle must not stay live holding a lease forever.
        $row = $this->live;
        $this->live = null;
        $this->servedOrigins = [];
        $this->lastOrigin = null;
        try {
            $row['transport']->close();
        } catch (\Throwable) {
            // A close that throws is still a destroyed handle for our purposes.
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

    /**
     * The exits a new tunnel may use, in preference order: the configured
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
     * @param array<string, int> $usageById live handles per exit id (0 at mint time: the previous handle is destroyed before a mint chooses its exit)
     * @param array<string, int> $pressureById pressure reports per exit id
     */
    protected function pickExit(array $candidates, array $usageById, array $pressureById): ?ExitPath
    {
        $count = count($candidates);
        if ($count === 0) {
            return null;
        }
        // The pin decides where the first tunnel lands; the rotation cursor
        // decides where the next one lands after rotate(), so a rotation
        // always changes the exit.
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
        return $this->pickExit($candidates, $usageById, $pressureById) ?? $candidates[0];
    }

    public function __destruct()
    {
        try {
            $this->destroyLive();
        } catch (\Throwable) {
            // Never throw during shutdown.
        }
    }

    /**
     * Move the exit: destroy the live handle completely and let the next
     * request mint a fresh one on the landing exit. One login, spent at
     * the gate's rate, only when a request actually needs the handle.
     *
     * Rate-limited by `rotationDwellSeconds`; a rotation inside the dwell
     * is refused and reported instead of fighting the provider every
     * second. The refusal never delays a request.
     */
    public function rotate(string $reason = 'manual'): bool
    {
        $now = ($this->now)();
        if ($this->lastRotationAt !== null
            && $now - $this->lastRotationAt < $this->config->rotationDwellSeconds) {
            return false;
        }
        $this->destroyLive();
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
     * `$origin` names the origin that shed; with one handle, attribution is
     * to the live handle's exit.
     *
     * The exit serving the live handle takes the pressure, so
     * {@see nextExit()} passes it over for the next mint even when the
     * rotation itself is refused by the dwell. A successful open on that
     * exit clears the pressure. Reports with no live handle are ignored:
     * there is no exit to attribute them to.
     *
     * @return bool true when the exit actually moved (rotation respects the dwell)
     */
    public function reportPressure(string $origin, string $kind = 'empty'): bool
    {
        if ($this->live === null) {
            return false;
        }
        $exitId = $this->live['path']->id;
        $row = $this->exitPressure[$exitId] ?? ['pressure' => 0];
        $row['pressure']++;
        $this->exitPressure[$exitId] = $row;
        $label = trim($kind) === '' ? 'empty' : $kind;
        return $this->rotate('pressure: ' . $label);
    }

    /**
     * Destroy the handle and report what the successor will have to warm.
     *
     * The record is the honest cost of a handoff: one handle, so one login,
     * spent at the gate's rate, not instantly.
     */
    public function handoff(): Handoff
    {
        $warm = [];
        if ($this->live !== null) {
            $warm[] = [
                'origin' => $this->lastOrigin ?? '',
                'exit' => $this->live['path']->label(),
            ];
        }
        $this->destroyLive();
        return new Handoff($warm, $this->config->loginWindowSeconds, $this->config->loginLimit);
    }

    /** @return array<string, mixed> */
    public function stats(): array
    {
        $now = ($this->now)();
        $warm = [];
        if ($this->live !== null) {
            $warm[] = [
                'origin' => $this->lastOrigin ?? '',
                'exit' => $this->live['path']->label(),
                'age_s' => round($now - $this->live['opened'], 1),
                'strikes' => $this->live['strikes'],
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
     * Refresh the live lease, dropping the handle if its lease was lost.
     *
     * Call this from the serving loop (every lease_seconds/3): a handle
     * that sits idle between requests must not expire out of the cap, and
     * a lease lost to a crashed sibling must not keep a dead handle live.
     *
     * @return int number of handles dropped (0 or 1)
     */
    public function heartbeat(): int
    {
        if ($this->sessionGate === null || $this->live === null) {
            return 0;
        }
        $lease = $this->live['lease'] ?? null;
        if ($lease !== null
            && !$this->sessionGate->touch((string)$lease, $this->config->loginGateKey)) {
            $this->destroyLive();
            return 1;
        }
        return 0;
    }

    /** Origins the live handle has served since its mint. @return list<string> */
    public function warmOrigins(): array
    {
        return array_keys($this->servedOrigins);
    }
}

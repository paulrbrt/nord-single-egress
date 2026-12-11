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
 * - **The walk rotates forwards until one serves.** Candidates come from
 *   the configured paths or, when none are configured, from the provider
 *   catalogue. A persisted cursor walks them in order; every shed, death
 *   or auth refusal is destroyed completely, noted in a small cache, and
 *   passed over until its note expires on its own. The cursor and the
 *   notes survive restarts.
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
 * and pickExit(). The default walk advances a persisted cursor through
 * the candidates, passing over noted exits; a consumer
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

    /** Seconds a shed note keeps an exit out of the walk. */
    public const WALK_NOTE_TTL_S = 600;

    /** Hard cap on noted exits in the walk cache; oldest notes expire first. */
    public const WALK_CACHE_MAX = 128;

    private int $rotations = 0;

    /** Persisted walk position: index of the next candidate to try. */
    private int $walkCursor = 0;

    /** @var array<string, float> exit id => shed-note timestamp */
    private array $walkNoted = [];

    /** @var \Closure(): list<ExitPath> */
    private \Closure $catalogueProvider;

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
        ?callable $catalogueProvider = null,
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
        $this->catalogueProvider = $catalogueProvider !== null
            ? \Closure::fromCallable($catalogueProvider)
            : fn (): array => $this->defaultCataloguePaths();
        $this->loadWalkState();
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
            try {
                $transport = $this->ensureTransport();
            } catch (TransportException $e) {
                // The mint itself failed (auth refusal, dead exit): the
                // partial handle was destroyed and the exit noted inside
                // ensureTransport. The walk continues on the next attempt.
                $last = $e;
                continue;
            }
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
                        $this->noteExitShed($this->live['path']->id);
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
            // Destroyed completely; note the exit so the walk passes over
            // it and continues forwards on the next mint.
            $this->noteExitShed($exit->id);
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
        // A successful open is the evidence that clears this exit's pressure
        // and its shed note: the walk may return to it.
        unset($this->exitPressure[$exit->id]);
        $this->clearExitNote($exit->id);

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
     * The exits a new tunnel may use, in walk order: the configured paths
     * when any are configured, otherwise the provider catalogue (least
     * loaded first) — minus excludedServerIds(). Consumer-overridable
     * inclusion policy.
     *
     * @return list<ExitPath>
     */
    protected function candidatePaths(): array
    {
        $base = $this->config->paths !== []
            ? $this->config->paths
            : ($this->catalogueProvider)();
        $excluded = $this->excludedServerIds();
        if ($excluded === []) {
            return array_values($base);
        }
        return array_values(array_filter(
            $base,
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
     * Which candidate a new tunnel uses. Default: the walk. From the
     * persisted cursor, take the first candidate whose shed note has not
     * yet expired, and advance the cursor past it; the cursor is saved
     * before the mint, so a restart resumes the walk where it stopped.
     * When every candidate is noted, the longest-noted exit is retried —
     * rotation keeps walking forwards and the login gate paces the mints.
     * A successful open clears that exit's note. A consumer overrides
     * this to impose its own order (freshest-validated, provider-reported
     * health, ...); the walk state still records notes and cursor.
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
        $this->pruneWalkNotes(($this->now)());
        $start = (($this->walkCursor % $count) + $count) % $count;
        for ($step = 0; $step < $count; $step++) {
            $index = ($start + $step) % $count;
            if (!isset($this->walkNoted[$candidates[$index]->id])) {
                $this->walkCursor = $index + 1;
                $this->saveWalkState();
                return $candidates[$index];
            }
        }
        $oldestIndex = 0;
        $oldestTs = PHP_INT_MAX;
        foreach ($candidates as $index => $candidate) {
            $ts = $this->walkNoted[$candidate->id] ?? 0.0;
            if ($ts < $oldestTs) {
                $oldestTs = $ts;
                $oldestIndex = $index;
            }
        }
        $this->walkCursor = $oldestIndex + 1;
        $this->saveWalkState();
        return $candidates[$oldestIndex];
    }

    /** Which exit a new tunnel should use. */
    private function nextExit(): ExitPath
    {
        $candidates = $this->candidatePaths();
        if ($candidates === []) {
            if ($this->config->paths !== []) {
                // Every configured exit excluded by the consumer: the pin
                // path is the only honest fallback (one login, no spread).
                return $this->config->preferredPath();
            }
            throw new EgressException(
                'no exit candidates available (catalogue empty and no configured paths)'
            );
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
        $this->noteExitShed($exitId);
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
            'walk_cursor' => $this->walkCursor,
            'walk_noted' => count($this->walkNoted),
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

    /**
     * Catalogue candidates for the walk, least loaded first.
     *
     * @return list<ExitPath>
     */
    private function defaultCataloguePaths(): array
    {
        $user = (string)($this->config->catalogueUsername ?? '');
        $pass = (string)($this->config->cataloguePassword ?? '');
        if ($user === '' || $pass === '') {
            return [];
        }
        $catalog = new ServerCatalog(
            ServerCatalog::DEFAULT_URL,
            $this->config->stateDir . '/egress-catalog.json',
        );
        $rows = $catalog->servers()['rows'] ?? [];
        $picked = [];
        foreach ($rows as $host => $info) {
            if (!is_array($info) || (($info['status'] ?? '') !== 'online')) {
                continue;
            }
            // Dedicated IP servers refuse the shared credential (407) by
            // design and virtual-location servers exit elsewhere than
            // their name claims; neither is a usable candidate.
            if (!empty($info['dedicated']) || !empty($info['virtual'])) {
                continue;
            }
            if (!preg_match('/^([a-z]{2}[0-9]+)\.nordvpn\.com$/', (string)$host, $m)) {
                continue;
            }
            $picked[] = [(int)($info['load'] ?? 0), $m[1]];
        }
        usort($picked, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: strcmp($a[1], $b[1]));
        return array_map(static fn (array $p): ExitPath => new ExitPath(
            $p[1],
            'catalogue',
            $p[1] . '.proxy.nordvpn.com',
            89,
            $user,
            $pass,
            'https',
        ), $picked);
    }

    private function walkStatePath(): string
    {
        return $this->config->stateDir . '/walk-state.json';
    }

    /**
     * Resume the walk: cursor and shed notes survive restarts. The state
     * is a cache, not a contract — a torn or corrupt file restarts the
     * walk from the beginning instead of failing the process.
     */
    private function loadWalkState(): void
    {
        $path = $this->walkStatePath();
        if (!is_file($path)) {
            return;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return;
        }
        $this->walkCursor = max(0, (int)($data['cursor'] ?? 0));
        $noted = is_array($data['noted'] ?? null) ? $data['noted'] : [];
        $this->walkNoted = [];
        foreach ($noted as $id => $ts) {
            if (is_numeric($ts)) {
                $this->walkNoted[(string)$id] = (float)$ts;
            }
        }
    }

    /** Persist cursor + notes under the state lock pattern the gates use. */
    private function saveWalkState(): void
    {
        try {
            $dir = $this->config->stateDir;
            if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                return;
            }
            $fp = @fopen($this->walkStatePath(), 'c+');
            if ($fp === false) {
                return;
            }
            try {
                @flock($fp, LOCK_EX);
                $payload = (string)json_encode([
                    'cursor' => $this->walkCursor,
                    'noted' => $this->walkNoted,
                ]);
                @rewind($fp);
                @ftruncate($fp, 0);
                @fwrite($fp, $payload);
                @fflush($fp);
                @flock($fp, LOCK_UN);
            } finally {
                @fclose($fp);
            }
        } catch (\Throwable $e) {
            @error_log('nord-egress: walk state save failed: ' . $e->getMessage());
        }
    }

    /**
     * Expire shed notes older than the TTL and cap the cache size,
     * evicting the oldest notes first. This is the periodic automatic
     * clear: noted exits return to the walk on their own.
     */
    private function pruneWalkNotes(float $now): void
    {
        $cutoff = $now - self::WALK_NOTE_TTL_S;
        foreach ($this->walkNoted as $id => $ts) {
            if ($ts <= $cutoff) {
                unset($this->walkNoted[$id]);
            }
        }
        while (count($this->walkNoted) > self::WALK_CACHE_MAX) {
            $oldestId = null;
            $oldestTs = PHP_INT_MAX;
            foreach ($this->walkNoted as $id => $ts) {
                if ($ts < $oldestTs) {
                    $oldestTs = $ts;
                    $oldestId = $id;
                }
            }
            if ($oldestId === null) {
                break;
            }
            unset($this->walkNoted[$oldestId]);
        }
    }

    /** Note an exit as shed: the walk passes over it until the note expires. */
    private function noteExitShed(string $exitId): void
    {
        if ($exitId === '') {
            return;
        }
        $now = ($this->now)();
        $this->walkNoted[$exitId] = $now;
        $this->pruneWalkNotes($now);
        $this->saveWalkState();
    }

    /** A successful open clears the exit's note: the walk may return to it. */
    private function clearExitNote(string $exitId): void
    {
        if (isset($this->walkNoted[$exitId])) {
            unset($this->walkNoted[$exitId]);
            $this->saveWalkState();
        }
    }

    /** Origins the live handle has served since its mint. @return list<string> */
    public function warmOrigins(): array
    {
        return array_keys($this->servedOrigins);
    }
}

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
 * - **Destroy before mint.** Rotation, a dead tunnel and destruct all
 *   close the handle completely before anything opens its replacement.
 *   There is never a moment with two live handles.
 * - **The walk rotates forwards until one serves.** Candidates come from
 *   the configured paths or, when none are configured, from the provider
 *   catalogue. A persisted cursor walks them in order; every shed, death
 *   or auth refusal is destroyed completely. Notes never suppress the
 *   walk: rotation is immediate and the cursor keeps moving forwards.
 *   The cursor survives restarts; shed notes are not retained.
 * - **Rotation is immediate.** A dead handle or a caller's pressure
 *   report moves the exit at once (the dwell knob defaults to 0). The
 *   dwell never delays a request: requests ride the live handle or mint
 *   on the landing exit.
 * - **A pressured exit is passed over.** After a pressure report the next
 *   mint prefers exits standing unpressured; a successful open clears
 *   the pressure. Nothing rests on a timer.
 * - **Fresh mints are budgeted.** Every fresh open (first use, rotation,
 *   death) spends one slot in a persisted sliding window: at most
 *   `Config::$mintLimit` (default 10) new authenticated sessions per
 *   `Config::$mintWindowSeconds` (default 600 s). The window lives in
 *   `stateDir/mint-window.json`, so restarts and co-tenant processes see
 *   the same spend and the last rotation time. When the window is spent,
 *   a fresh mint waits cooperatively for the oldest slot to expire; if
 *   the caller's deadline ends first, it throws MintLimitException and
 *   spends nothing.
 * - **Restart is kill-and-respawn.** Supervision owns restarts: a stopped
 *   process's successor mints its one handle on first use. No handover
 *   ceremony, no warm-up budget.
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
     * @var array{transport: Transport, path: ExitPath, opened: float, strikes: int}|null
     */
    private ?array $live = null;

    /** A destroyed transport whose in-flight transfers have not drained yet. */
    private ?Transport $retiring = null;

    /**
     * Epoch until which fresh mints wait after a 407 CONNECT refusal.
     * Measured live: a shed/timeout wave drove mint-after-mint CONNECTs
     * into 407 refusals (9 in ~70s, single handle throughout) until every
     * exit refused and calls surfaced unavailable. The cooldown spaces
     * mints after auth refusal only; sheds and timeouts never arm it, and
     * a successful open clears it.
     */
    private float $mintCooldownUntil = 0.0;

    /** The most recently minted transport, for cooperative yields. */
    private ?Transport $lastTransport = null;

    /** Seconds a fresh mint waits after a 407 CONNECT refusal. */
    protected function authCooldownSeconds(): float
    {
        return 20.0;
    }

    /** @var array<string, true> origins the live handle has served since its mint */
    private array $servedOrigins = [];

    private ?string $lastOrigin = null;

    /** @var array<string, array{pressure: int}> keyed by exit id */
    private array $exitPressure = [];

    /** Seconds a shed note keeps an exit out of the walk. 0: notes are
     *  pruned immediately and never suppress the walk. */
    public const WALK_NOTE_TTL_S = 0;

    /** Hard cap on the noted-exit cache, evicting the oldest first. */
    public const WALK_CACHE_MAX = 128;

    /**
     * Smallest deadline remainder worth a fresh mint. A new tunnel needs
     * CONNECT + TLS to the proxy and TLS to the origin before any byte of
     * the request moves; minting into a sub-second slice guarantees a
     * timeout, destroys the handle, and burns another login on the next
     * attempt. Measured: churned mints at tiny slices throttled every
     * CONNECT on the account. Reusing the live transport is unaffected.
     */
    private const MIN_MINT_SLICE_S = 2.5;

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

    public function __construct(
        private readonly Config $config,
        ?callable $factory = null,
        ?\Closure $now = null,
        ?callable $catalogueProvider = null,
    ) {
        $this->factory = $factory !== null
            ? \Closure::fromCallable($factory)
            : static fn (): Transport => new CurlTransport();
        $this->now = $now ?? static fn (): float => microtime(true);
        $catStateDir = $this->config->stateDir;
        $catUser = (string)($this->config->catalogueUsername ?? '');
        $catPass = (string)($this->config->cataloguePassword ?? '');
        $this->catalogueProvider = $catalogueProvider !== null
            ? \Closure::fromCallable($catalogueProvider)
            : static fn (): array => self::buildCataloguePaths($catStateDir, $catUser, $catPass);
        $this->loadWalkState();
    }

    /**
     * Route one request through the one live handle.
     *
     * @param array<string, string> $headers
     * @throws TransportException when the handle dies twice
     */
    public function request(
        string $origin,
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?float $timeoutSeconds = null,
        array $curlOptions = [],
        ?float $deadlineEpoch = null,
    ): Response {
        // Three attempts: the first failure is treated as a blip on the live
        // handle and retried on the SAME handle (no login spent); a second
        // straight death means the handle is gone, so it is destroyed
        // completely, the exit rotates when the dwell allows, and one fresh
        // attempt is made before the caller sees the error.
        $last = null;
        // ONLY IDEMPOTENT METHODS MAY BE REPLAYED after an ambiguous
        // transport failure. A failure to mint or open the proxy tunnel
        // (including a 407 refusal) never reached the origin, so it is
        // safe to rotate to the next exit and try again for any method.
        $method = strtoupper($method);
        $idempotent = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
        // The walk budget is the whole candidate pass (at least eight),
        // bounded by the caller's deadline when one is carried: a request
        // never gives up while untried exits and budget remain, and never
        // runs past the deadline its caller is waiting out.
        $exitBudget = max(8, count($this->candidatePaths()));
        $canContinue = function () use (&$attempt, $exitBudget, $deadlineEpoch): bool {
            if ($attempt >= $exitBudget) {
                return false;
            }
            return $deadlineEpoch === null || microtime(true) < $deadlineEpoch;
        };
        $attempt = 0;
        while (true) {
            $attempt++;
            // Never mint into a slice too small to connect in: the attempt
            // would time out, destroy the handle and spend another login,
            // and mint churn at tiny slices throttles CONNECTs account-wide
            // (measured live). A live transport is reused regardless; only
            // a fresh mint is refused, and only once this call has already
            // tried (the first attempt always mints).
            if ($attempt > 1 && $deadlineEpoch !== null
                && $deadlineEpoch - microtime(true) < self::MIN_MINT_SLICE_S) {
                $wouldMint = $this->live === null
                    || !$this->live['transport']->isOpen()
                    || $this->retiring !== null;
                if ($wouldMint) {
                    break;
                }
            }
            // Post-407 mint cooldown: wait out the refusal window before
            // spending another login (deadline-aware; yields cooperatively
            // so co-tenant fibers keep running on the warm tunnel). This
            // applies to EVERY fresh mint, including a new caller's first
            // attempt: co-tenant requests each starting attempt 1 bypassed
            // the cooldown and stormed CONNECT refusals across requests
            // (measured live 2026-12-16: 31 407s / 102 sessions in 30 min).
            if (($this->now)() < $this->mintCooldownUntil) {
                $wouldMint = $this->live === null
                    || !$this->live['transport']->isOpen();
                if ($wouldMint) {
                    $this->waitMintCooldown($deadlineEpoch);
                    if (($this->now)() < $this->mintCooldownUntil) {
                        throw $last ?? new TransportException(
                            'login refused (HTTP 407); mint cooldown active'
                        );
                    }
                }
            }
            try {
                $transport = $this->ensureTransport($deadlineEpoch);
            } catch (TransportException $e) {
                // The mint itself failed: the partial handle was destroyed
                // and the exit noted inside ensureTransport. The walk
                // continues on the next exit; nothing reached the origin.
                $last = $e;
                if ($canContinue()) {
                    continue;
                }
                break;
            }
            $this->servedOrigins[$origin] = true;
            $this->lastOrigin = $origin;
            try {
                $tryTimeout = $timeoutSeconds ?? $this->config->requestTimeoutSeconds;
                if ($deadlineEpoch !== null) {
                    $tryTimeout = min($tryTimeout, max(0.5, $deadlineEpoch - microtime(true)));
                }
                $response = $transport->request(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $tryTimeout,
                    $curlOptions,
                );
                // A served request clears the strike count: only two STRAIGHT
                // deaths may drop a healthy handle. Attribute the clear to
                // the transport that served, never to a successor a
                // co-tenant fiber has since minted.
                if ($this->live !== null && $this->live['transport'] === $transport) {
                    $this->live['strikes'] = 0;
                }
                return $response;
            } catch (TransportException $e) {
                // Name the exit in the failure message so an operator can
                // tell a per-exit refusal (one bad server: skip it) from an
                // account-wide refusal (every exit: space the mints). The
                // library itself stays neutral: it only reports where the
                // transport failed.
                $failedLabel = ($this->live !== null && $this->live['transport'] === $transport)
                    ? $this->live['path']->id : '';
                $last = $failedLabel !== ''
                    ? new TransportException($e->getMessage() . ' [exit=' . $failedLabel . ']', (int)$e->getCode(), $e)
                    : $e;
                $authRefusal = self::isAuthRefusal($e->getMessage());
                if ($authRefusal) {
                    $this->mintCooldownUntil = ($this->now)() + $this->authCooldownSeconds();
                }
                // A refused proxy login means this exit's tunnel is dead for
                // us. Destroy the handle completely FIRST, then rotate; the
                // next iteration mints on the next exit. This is safe for
                // POST too because a CONNECT refusal never reached the origin.
                // Only the transport that threw is struck: a failure on an
                // already-retiring transport must never destroy the live
                // successor a sibling fiber minted in the meantime.
                if ($this->live !== null && $this->live['transport'] === $transport) {
                    $this->live['strikes']++;
                    if ($authRefusal || $this->live['strikes'] >= 2) {
                        // Record pressure on the exit that just failed, so
                        // pickExit passes it over for the next mint instead
                        // of re-preferring it (a mint that fails to open
                        // clears pressure again in ensureTransport).
                        $failedExit = $this->live['path']->id;
                        $prow = $this->exitPressure[$failedExit] ?? ['pressure' => 0];
                        $prow['pressure']++;
                        $this->exitPressure[$failedExit] = $prow;
                        $this->noteExitShed($failedExit);
                        $this->destroyLive();
                        $this->rotate('transport failure');
                    }
                }
                if (($idempotent || $authRefusal) && $canContinue()) {
                    continue;
                }
                break;
            }
        }
        throw $last ?? new TransportException('unreachable');
    }

    /**
     * The one live handle, minting it if none exists.
     *
     * Mint discipline: the old handle is destroyed completely BEFORE the
     * replacement is opened — close, state dropped — so at no instant do
     * two provider connections exist in this process.
     */
    /** In-flight transfers on a transport, 0 for transports that do not report it. */
    private static function transportInFlight(Transport $transport): int
    {
        return method_exists($transport, 'inFlightRequests')
            ? max(0, (int)$transport->inFlightRequests())
            : 0;
    }

    /**
     * Wait, cooperatively, for a retiring transport to drain. The retired
     * multi stays open until its last co-tenant transfer finishes (the one
     * tunnel invariant forbids a second mint alongside it); yielding here
     * is what lets those fibers run to completion instead of being closed
     * underneath. A transport with no transfers left is released at once.
     */
    private function drainRetiring(): void
    {
        while ($this->retiring !== null) {
            $transport = $this->retiring;
            if (self::transportInFlight($transport) === 0) {
                if ($transport->isOpen()) {
                    try { $transport->close(); } catch (\Throwable) {}
                }
                $this->retiring = null;
                break;
            }
            if (method_exists($transport, 'yieldNow')) {
                $transport->yieldNow();
            } else {
                usleep(1000);
            }
        }
    }

    /** Wait out a post-407 mint cooldown, cooperatively when possible. */
    private function waitMintCooldown(?float $deadlineEpoch): void
    {
        while (($this->now)() < $this->mintCooldownUntil) {
            if ($deadlineEpoch !== null && ($this->now)() >= $deadlineEpoch) {
                return;
            }
            $t = $this->retiring
                ?? ($this->live['transport'] ?? null)
                ?? $this->lastTransport;
            if ($t !== null && method_exists($t, 'yieldNow')) {
                $t->yieldNow();
            } else {
                usleep(10000);
            }
        }
    }

    private function mintWindowPath(): string
    {
        return $this->config->stateDir . '/mint-window.json';
    }

    /**
     * Read the persisted mint window without modifying it.
     *
     * A missing file is an empty window. A torn or invalid file fails closed
     * with EgressException: the budget is never silently bypassed by a
     * corrupt state file.
     *
     * @return array{mints: list<float>, last_rotation_at: ?float}
     */
    private function readMintWindowState(string $path): array
    {
        if (!is_file($path)) {
            return ['mints' => [], 'last_rotation_at' => null];
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new EgressException("mint window: cannot read {$path}");
        }
        if (trim($raw) === '') {
            throw new EgressException("mint window: {$path} is empty (torn write?)");
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_array($data['mints'] ?? null)) {
            throw new EgressException("mint window: {$path} is not valid JSON state");
        }
        $mints = [];
        foreach ($data['mints'] as $ts) {
            if (is_numeric($ts)) {
                $mints[] = (float)$ts;
            }
        }
        $lastRotation = null;
        if (isset($data['last_rotation_at']) && is_numeric($data['last_rotation_at'])) {
            $lastRotation = (float)$data['last_rotation_at'];
        }
        return ['mints' => $mints, 'last_rotation_at' => $lastRotation];
    }

    /** @param array{mints: list<float>, last_rotation_at: ?float} $state */
    private function writeMintWindowState(string $path, array $state): void
    {
        $payload = (string)json_encode([
            'format' => 1,
            'mints' => array_values($state['mints']),
            'last_rotation_at' => $state['last_rotation_at'],
        ]);
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $payload) !== strlen($payload)) {
            @unlink($tmp);
            throw new EgressException("mint window: cannot write {$path}");
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new EgressException("mint window: cannot replace {$path}");
        }
    }

    /**
     * Run one read-modify-write of the persisted mint window under its
     * exclusive lock: prune timestamps outside the window, apply the
     * mutator, sort and persist.
     *
     * @param callable(array{mints: list<float>, last_rotation_at: ?float}, float): array{mints: list<float>, last_rotation_at: ?float} $mutator
     * @return array{mints: list<float>, last_rotation_at: ?float}
     */
    private function withMintWindow(callable $mutator): array
    {
        $dir = $this->config->stateDir;
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new EgressException("mint window: cannot create {$dir}");
        }
        $path = $this->mintWindowPath();
        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false || !@flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                @fclose($lock);
            }
            throw new EgressException("mint window: cannot lock {$path}");
        }
        try {
            $state = $this->readMintWindowState($path);
            $now = ($this->now)();
            $cutoff = $now - $this->config->mintWindowSeconds;
            $state['mints'] = array_values(array_filter(
                $state['mints'],
                static fn(float $ts): bool => $ts > $cutoff
            ));
            sort($state['mints']);
            $state = $mutator($state, $now);
            $state['mints'] = array_values($state['mints']);
            sort($state['mints']);
            $this->writeMintWindowState($path, $state);
            return $state;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /** Read-only view of the live persisted window, pruned by this process's clock. */
    private function mintWindowSnapshot(): array
    {
        $path = $this->mintWindowPath();
        if (!is_file($path)) {
            return ['mints' => [], 'last_rotation_at' => null];
        }
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return ['mints' => [], 'last_rotation_at' => null];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_array($data['mints'] ?? null)) {
            return ['mints' => [], 'last_rotation_at' => null];
        }
        $cutoff = ($this->now)() - $this->config->mintWindowSeconds;
        $mints = [];
        foreach ($data['mints'] as $ts) {
            if (is_numeric($ts) && (float)$ts > $cutoff) {
                $mints[] = (float)$ts;
            }
        }
        sort($mints);
        $lastRotation = isset($data['last_rotation_at'])
            && is_numeric($data['last_rotation_at'])
            ? (float)$data['last_rotation_at'] : null;
        return ['mints' => $mints, 'last_rotation_at' => $lastRotation];
    }

    /**
     * Reserve one fresh authenticated session in the rolling mint window.
     *
     * The reservation is persisted before the transport opens, so a failed
     * open still counts and no restart can forget the spend. When all
     * `mintLimit` slots are used, waits cooperatively for the oldest to age
     * out; if the caller's deadline ends first, throws MintLimitException
     * without spending.
     */
    private function reserveMint(?float $deadlineEpoch): void
    {
        $limit = $this->config->mintLimit;
        $window = $this->config->mintWindowSeconds;
        while (true) {
            $waitUntil = null;
            $now = null;
            $this->withMintWindow(
                static function (array $state, float $clock) use ($limit, $window, &$waitUntil, &$now): array {
                    $now = $clock;
                    if (count($state['mints']) < $limit) {
                        $state['mints'][] = $clock;
                        $state['last_rotation_at'] = $clock;
                        return $state;
                    }
                    $waitUntil = (float)($state['mints'][0] ?? $clock) + $window;
                    return $state;
                }
            );
            if ($waitUntil === null) {
                return;
            }
            $at = $now ?? ($this->now)();
            $retryAfter = max(0.0, $waitUntil - $at);
            if ($deadlineEpoch !== null && $deadlineEpoch < $waitUntil) {
                throw new MintLimitException(sprintf(
                    'mint limit: %d fresh sessions per %.0fs already used; next mint allowed in %.1fs',
                    $limit,
                    $window,
                    $retryAfter
                ), $limit, $window, $retryAfter);
            }
            $this->waitMintWindow($waitUntil, $deadlineEpoch);
        }
    }

    /**
     * Wait cooperatively until the mint window has a free slot or the
     * caller's deadline ends. Overridable so tests can advance a fake clock.
     */
    protected function waitMintWindow(float $until, ?float $deadlineEpoch = null): void
    {
        while (($this->now)() < $until) {
            if ($deadlineEpoch !== null && ($this->now)() >= $deadlineEpoch) {
                return;
            }
            $t = $this->retiring
                ?? ($this->live['transport'] ?? null)
                ?? $this->lastTransport;
            if ($t !== null && method_exists($t, 'yieldNow')) {
                $t->yieldNow();
            } else {
                usleep(10000);
            }
            if ($deadlineEpoch !== null && ($this->now)() >= $deadlineEpoch) {
                return;
            }
        }
    }

    private function ensureTransport(?float $deadlineEpoch = null): Transport
    {
        $this->drainRetiring();
        if ($this->live !== null) {
            if (!$this->live['transport']->isOpen()) {
                $this->destroyLive();
                $this->drainRetiring();
            } else {
                return $this->live['transport'];
            }
        }

        $this->reserveMint($deadlineEpoch);
        $exit = $this->nextExit();
        $transport = null;
        try {
            $transport = ($this->factory)();
            $this->lastTransport = $transport;
            $transport->open($exit);
        } catch (\Throwable $e) {
            if ($e instanceof TransportException && self::isAuthRefusal($e->getMessage())) {
                $this->mintCooldownUntil = ($this->now)() + $this->authCooldownSeconds();
            }
            // The transport may have reached the provider before it threw:
            // close it.
            if ($transport instanceof Transport) {
                try {
                    $transport->close();
                } catch (\Throwable) {
                }
            }
            // Destroyed completely; the cursor already moved past this exit
            // and the next mint continues forwards.
            $this->noteExitShed($exit->id);
            throw $e;
        }

        $this->live = [
            'transport' => $transport,
            'path' => $exit,
            'opened' => ($this->now)(),
            'strikes' => 0,
        ];
        $this->servedOrigins = [];
        $this->mintCooldownUntil = 0.0;
        // A successful open is the evidence that clears this exit's pressure
        // and its shed note: the walk may return to it.
        unset($this->exitPressure[$exit->id]);
        $this->clearExitNote($exit->id);

        return $transport;
    }

    /**
     * Destroy the live handle completely: close it and drop every
     * reference. This is the only teardown path — rotation, death and
     * destruct all go through here, and a new handle is minted only after
     * this returns.
     */
    private function destroyLive(): void
    {
        if ($this->live === null) {
            return;
        }
        // Drop state BEFORE any I/O: if close() throws, the handle must
        // not stay live. A transport with transfers still in flight is
        // retiring, not live: close() defers its actual teardown until
        // the last co-tenant finishes, and the next mint waits in
        // drainRetiring() rather than killing those transfers.
        $row = $this->live;
        $this->live = null;
        $this->servedOrigins = [];
        $this->lastOrigin = null;
        $this->retiring = $row['transport'];
        try {
            $row['transport']->close();
        } catch (\Throwable) {
            // A close that throws is still a destroyed handle for our purposes.
        }
        if (self::transportInFlight($row['transport']) === 0
            && !$row['transport']->isOpen()) {
            $this->retiring = null;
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
     * persisted cursor, take the first candidate whose shed note is not
     * present, and advance the cursor past it; the cursor is saved
     * before the mint, so a restart resumes the walk where it stopped.
     * With the note TTL at 0, notes are pruned before selection and the
     * walk is never suppressed; the oldest-note fallback only applies to
     * a caller that configures a positive TTL. A successful open clears
     * that exit's note. A consumer overrides this to impose its own order
     * (freshest-validated, provider-reported health, ...); the walk state
     * still records the cursor.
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
        // An exit under pressure (it shed or died for a caller already)
        // is passed over while any unpressured candidate remains: the
        // walk does not keep re-minting exits this process has already
        // proven to shed. Pressure clears when an exit next opens.
        for ($step = 0; $step < $count; $step++) {
            $index = ($start + $step) % $count;
            $id = $candidates[$index]->id;
            if (!isset($this->walkNoted[$id])
                && (int)($pressureById[$id] ?? 0) === 0) {
                $this->walkCursor = $index + 1;
                $this->saveWalkState();
                return $candidates[$index];
            }
        }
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
     * request mint a fresh one on the landing exit, only when a request
     * actually needs the handle.
     *
     * Immediate unless `rotationDwellSeconds` is configured positive: a
     * rotation inside a configured dwell is refused and reported. The
     * refusal never delays a request.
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
        try {
            $this->withMintWindow(static function (array $state, float $clock): array {
                $state['last_rotation_at'] = max(
                    (float)($state['last_rotation_at'] ?? 0.0),
                    $clock
                );
                return $state;
            });
        } catch (\Throwable $e) {
            @error_log('nord-egress: mint window rotation record failed: '
                . $e->getMessage());
        }
        return true;
    }

    /**
     * Wait, cooperatively, until a retiring transport has fully drained
     * and closed. A caller handing the one login to another owner (a
     * sidecar handoff) must not return while this process still holds
     * the tunnel its in-flight transfers are finishing on: the next
     * owner minting alongside it is the two-login shape the provider
     * refuses. Safe to call when nothing is retiring.
     */
    public function drain(): void
    {
        $this->drainRetiring();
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
     * @return bool true when the exit actually moved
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
        $window = $this->mintWindowSnapshot();
        $mints = $window['mints'];
        $lastRotationAt = max(
            $this->lastRotationAt ?? 0.0,
            (float)($window['last_rotation_at'] ?? 0.0)
        );
        return [
            'warm' => $warm,
            'warm_count' => count($warm),
            'rotations' => $this->rotations,
            'walk_cursor' => $this->walkCursor,
            'walk_noted' => count($this->walkNoted),
            'last_rotation_at' => $lastRotationAt > 0.0 ? $lastRotationAt : null,
            'mint_limit' => $this->config->mintLimit,
            'mint_window_seconds' => $this->config->mintWindowSeconds,
            'mints_in_window' => count($mints),
            'last_mint_at' => $mints !== [] ? max($mints) : null,
            'next_mint_at' => count($mints) >= $this->config->mintLimit && $mints !== []
                ? min($mints) + $this->config->mintWindowSeconds : null,
            'paths' => array_map(static fn (ExitPath $p): array => $p->toArray(), $this->config->paths),
            'pressure' => $pressure,
        ];
    }

    /**
     * Catalogue candidates for the walk, least loaded first. Static so
     * the default provider closure never captures the Manager.
     *
     * @return list<ExitPath>
     */
    private static function buildCataloguePaths(string $stateDir, string $user, string $pass): array
    {
        if ($user === '' || $pass === '') {
            return [];
        }
        $catalog = new ServerCatalog(
            ServerCatalog::DEFAULT_URL,
            $stateDir . '/egress-catalog.json',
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

    /** True when the transport error is a proxy login refusal. */
    private static function isAuthRefusal(string $message): bool
    {
        if (preg_match('/\b407\b/', $message) === 1) {
            return true;
        }
        $lower = strtolower($message);
        return str_contains($lower, 'socks5')
            && (str_contains($lower, 'reject') || str_contains($lower, 'auth'));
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

    /** Persist cursor + notes. */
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
     * Prune shed notes older than the TTL and cap the cache size,
     * evicting the oldest notes first. With the TTL at 0 every note is
     * removed immediately, so notes never suppress the walk.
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

    /** Note an exit as shed, then prune: with TTL 0 the note is not retained. */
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

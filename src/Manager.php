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
    /** @var array<string, array{transport: Transport, path: ExitPath, opened: float, used: float, strikes: int}> */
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
        // One key for the whole manager: the account has one login budget no
        // matter how many origins ask for it.
        $this->gate->acquire($this->config->loginGateKey);

        $transport = ($this->factory)();
        $exit = $this->nextExit();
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
        return new Handoff($warm, $this->config->loginWindowSeconds);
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
            'gate_wait_s' => round($this->gate->remaining($this->config->loginGateKey), 3),
            'paths' => array_map(static fn (ExitPath $p): array => $p->toArray(), $this->config->paths),
            'pressure' => $pressure,
        ];
    }

    /** Warm origins, for tests and status output. @return list<string> */
    public function warmOrigins(): array
    {
        return array_keys($this->tunnels);
    }
}

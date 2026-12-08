<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * Cross-process CONCURRENT-session gate.
 *
 * A VPN account is limited by how many tunnels may be OPEN at once, not by how
 * often it logs in. Measured on a NordVPN account (2026-12-03): 12 simultaneous
 * logins succeeded inside one second, 16 answered four refusals, 20 answered
 * eight - and a full minute of retries at any pace did not throttle. A
 * per-window login counter therefore models the wrong limit: it spends the
 * budget on healthy churn (reconnects, rotations, restarts) and then refuses
 * logins the account would have allowed.
 *
 * This gate models the right one. A caller takes a LEASE before opening a
 * tunnel and releases it when the tunnel closes; the gate refuses only when
 * `limit` leases are live. Leases expire after `leaseSeconds` so a crashed
 * process cannot hold the fleet down - an expired lease is reaped on the next
 * acquire instead of needing an operator.
 *
 * Storage is the same shape as LoginGate: an flock-serialised JSON file, so it
 * works across PHP processes, CLI daemons and scripts on one host.
 */
final class SessionGate
{
    /** How long one lock wait may last when the caller has no wait budget. */
    public const LOCK_WAIT_SECONDS = 5.0;

    /** @var \Closure(): float */
    private \Closure $now;

    /** @var \Closure(float): void */
    private \Closure $sleep;

    /**
     * @param null|\Closure(): float     $now   injectable clock, for tests
     * @param null|\Closure(float): void $sleep injectable sleep, for tests
     */
    public function __construct(
        private readonly string $stateDir,
        private readonly int $limit = 10,
        private readonly int $leaseSeconds = 900,
        private readonly int $waitSeconds = 5,
        ?\Closure $now = null,
        ?\Closure $sleep = null,
    ) {
        if ($limit < 1) {
            throw new \InvalidArgumentException('limit must be >= 1');
        }
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('leaseSeconds must be >= 1');
        }
        if ($waitSeconds < 0) {
            throw new \InvalidArgumentException('waitSeconds must be >= 0');
        }
        // Validate the state directory now, not on first use: a gate that
        // cannot create or write its directory must fail construction, so a
        // required cap can never silently degrade to "no gate".
        $dir = rtrim($stateDir, '/');
        if ($dir === '') {
            throw new \InvalidArgumentException('stateDir must not be empty');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new EgressException("session gate: cannot create {$dir}");
        }
        if (!is_writable($dir)) {
            throw new EgressException("session gate: {$dir} is not writable");
        }
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int)round($seconds * 1_000_000));
            }
        };
    }

    /**
     * Take a lease, waiting briefly for one if the fleet is full.
     *
     * @return string the lease token, to hand to release()
     * @throws GateBusy when no lease frees up inside the wait budget
     */
    public function acquire(string $key = 'default'): string
    {
        $started = ($this->now)();
        $deadline = $started + $this->waitSeconds;
        $lock = $this->lock($key, $deadline);

        try {
            while (true) {
                $now = ($this->now)();
                $live = $this->liveLeases($key, $now);
                if (count($live) < $this->limit) {
                    $token = $this->newToken($key);
                    $live[$token] = [
                        'expiry' => $now + $this->leaseSeconds,
                        'pid' => getmypid(),
                        'host' => (string)gethostname(),
                    ];
                    $this->write($key, $live);
                    return $token;
                }

                // WAIT FOR A RELEASE, NOT ONLY FOR AN EXPIRY. A live tunnel is
                // usually released long before its lease expires, so a short
                // poll (<=4 lock cycles/s) turns "no slot right now" into a
                // queue instead of an instant refusal. The deadline is the hard
                // bound: past it, GateBusy is the honest answer.
                $remaining = $deadline - $now;
                if ($remaining <= 0.0) {
                    throw new GateBusy(sprintf(
                        'session gate %s: %d of %d leases live, no slot inside %.1fs',
                        $key,
                        count($live),
                        $this->limit,
                        $this->waitSeconds,
                    ));
                }
                $soonest = min(array_column($live, 'expiry'));
                $nap = min(max(0.05, $soonest - $now), $remaining, 0.25);

                // Sleep outside the lock: other processes must be able to
                // release while this one waits for its turn.
                flock($lock, LOCK_UN);
                ($this->sleep)($nap);
                $this->waitForLock($lock, $key, $deadline);
            }
        } finally {
            $this->unlock($lock);
        }
    }

    /** Give a lease back. Unknown or expired tokens are ignored. */
    public function release(string $token, string $key = 'default'): void
    {
        if ($token === '') {
            return;
        }
        $lock = $this->lock($key, ($this->now)() + self::LOCK_WAIT_SECONDS);
        try {
            $live = $this->liveLeases($key, ($this->now)());
            if (isset($live[$token])) {
                $ownerPid = (int)($live[$token]['pid'] ?? 0);
                $ownerHost = (string)($live[$token]['host'] ?? '');
                // A token is a capability: only its owning process on this host
                // may hand the slot back. Foreign-host releases keep working
                // (the host cannot be verified from here) and are reaped by TTL.
                if ($ownerPid > 0 && $ownerHost === (string)gethostname() && $ownerPid !== getmypid()) {
                    throw new \InvalidArgumentException(
                        'session gate: lease belongs to pid ' . $ownerPid . ', not ' . getmypid()
                    );
                }
                unset($live[$token]);
                $this->write($key, $live);
            }
        } finally {
            $this->unlock($lock);
        }
    }

    /** Refresh a lease that is still in use (a long-held tunnel). */
    public function touch(string $token, string $key = 'default'): bool
    {
        if ($token === '') {
            return false;
        }
        $lock = $this->lock($key, ($this->now)() + self::LOCK_WAIT_SECONDS);
        try {
            $live = $this->liveLeases($key, ($this->now)());
            if (!isset($live[$token])) {
                return false;
            }
            $row = $live[$token];
            $row['expiry'] = ($this->now)() + $this->leaseSeconds;
            $row['pid'] = getmypid();
            $row['host'] = (string)gethostname();
            $live[$token] = $row;
            $this->write($key, $live);
            return true;
        } finally {
            $this->unlock($lock);
        }
    }

    /** @return array{limit: int, live: int, free: int, leases: list<float>, stale?: bool} */
    public function status(string $key = 'default'): array
    {
        $now = ($this->now)();
        try {
            $lock = $this->lock($key, $now + self::LOCK_WAIT_SECONDS);
        } catch (GateBusy) {
            // A diagnostic must not fail the data path or a stats call.
            return ['limit' => $this->limit, 'live' => -1, 'free' => -1, 'leases' => [], 'stale' => true];
        }
        try {
            $live = $this->liveLeases($key, $now);
            return [
                'limit' => $this->limit,
                'live' => count($live),
                'free' => max(0, $this->limit - count($live)),
                'leases' => array_values(array_column($live, 'expiry')),
            ];
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Live lease RECORDS only: expired entries dropped, dead same-host owners
     * reaped immediately instead of waiting for the TTL.
     *
     * Records are returned whole ({expiry, pid, host} or a legacy bare expiry)
     * so every write preserves the other holders' owner identity: collapsing
     * them to floats would silently strip pid/host and disable dead-owner
     * reaping for every lease written by another process.
     *
     * @return array<string, array{expiry: float, pid: int, host: string}>
     */
    private function liveLeases(string $key, float $now): array
    {
        $state = $this->read($key);
        $live = [];
        foreach ($state as $token => $record) {
            if (!is_string($token) || $token === '') {
                continue;
            }
            if (is_float($record) || is_int($record)) {
                $exp = (float)$record;
                if ($exp > $now) {
                    $live[$token] = ['expiry' => $exp, 'pid' => 0, 'host' => ''];
                }
                continue;
            }
            if (!is_array($record) || !is_numeric($record['expiry'] ?? null)) {
                continue;
            }
            $pid = (int)($record['pid'] ?? 0);
            $host = (string)($record['host'] ?? '');
            if ($pid > 0 && $host !== '' && $host === (string)gethostname() && !$this->pidAlive($pid)) {
                continue; // owner is gone: reap now
            }
            $exp = (float)$record['expiry'];
            if ($exp > $now) {
                $live[$token] = ['expiry' => $exp, 'pid' => $pid, 'host' => $host];
            }
        }
        return $live;
    }

    /**
     * Three-state liveness: dead only on PROOF, alive when unknown.
     *
     * A probe that cannot run (no posix, no /proc, open_basedir) must never
     * report "dead": that would reap a live lease and silently disable the cap,
     * which is worse than paying the TTL on a genuinely dead holder.
     */
    private function pidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (function_exists('posix_kill')) {
            if (@posix_kill($pid, 0)) {
                return true;
            }
            if (function_exists('posix_get_last_error')) {
                $errno = posix_get_last_error();
                if ($errno === 1) {          // EPERM: alive, another user
                    return true;
                }
                if ($errno === 3) {          // ESRCH: proven gone
                    return false;
                }
            }
            return true;                     // inconclusive: assume alive
        }
        if (is_dir('/proc/self')) {
            return is_dir('/proc/' . $pid);
        }
        return true;                         // no probe available: alive
    }

    private function newToken(string $key): string
    {
        return $key . '-' . bin2hex(random_bytes(8));
    }

    /**
     * @return array<string, float>
     * @throws EgressException when the state exists but cannot be trusted
     */
    private function read(string $key): array
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        // A state file that cannot be read is NOT an empty fleet: treating it
        // as empty forgets every live lease and admits past the cap. Fail
        // closed - a corrupt gate is an operator problem, not a free slot.
        if ($raw === false) {
            throw new EgressException("cannot read session gate {$path}");
        }
        if ($raw === '') {
            throw new EgressException("session gate {$path} is empty (torn write?)");
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new EgressException("session gate {$path} is not a lease map");
        }
        return $decoded;
    }

    /** @param array<string, float> $leases */
    private function write(string $key, array $leases): void
    {
        $path = $this->path($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new EgressException("cannot create session-gate dir {$dir}");
        }
        $this->sweepStaleTemps(dirname($path));
        $tmp = $path . '.tmp.' . getmypid();
        try {
            $payload = json_encode($leases, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new EgressException('cannot encode session gate state: ' . $e->getMessage());
        }
        if (@file_put_contents($tmp, $payload) !== strlen($payload)) {
            @unlink($tmp);
            throw new EgressException("cannot write session gate {$tmp}");
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new EgressException("cannot replace session gate {$path}");
        }
    }

    /** Remove temp files a killed writer left behind (bounded by lease age). */
    private function sweepStaleTemps(string $dir): void
    {
        $cutoff = time() - max(60, $this->leaseSeconds * 4);
        foreach ((array)@glob($dir . '/*.json.tmp.*') as $tmp) {
            $at = @filemtime((string)$tmp);
            if ($at !== false && $at < $cutoff) {
                @unlink((string)$tmp);
            }
        }
    }

    private function slug(string $key): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_.-]/', '_', $key);
        // A clean key keeps its historical filename (a rolling deploy must not
        // split one fleet into two); only a key that had to be mangled gets the
        // hash suffix, so "a/b" and "a-b" cannot share state.
        if ($clean === $key) {
            return 'sessions-' . $key;
        }
        return 'sessions-' . $clean . '-' . substr(hash('sha256', $key), 0, 8);
    }

    private function path(string $key): string
    {
        return rtrim($this->stateDir, '/') . '/' . $this->slug($key) . '.json';
    }

    /** @return resource */
    private function lock(string $key, float $deadline)
    {
        $dir = rtrim($this->stateDir, '/');
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new EgressException("cannot create session-gate dir {$dir}");
        }
        $path = $dir . '/' . $this->slug($key) . '.lock';
        $fp = @fopen($path, 'c');
        if ($fp === false) {
            throw new EgressException("cannot open session-gate lock {$path}");
        }
        $this->waitForLock($fp, $key, $deadline);
        return $fp;
    }

    /** @param resource $fp */
    private function waitForLock($fp, string $key, float $deadline): void
    {
        $waited = 0.0;
        while (!flock($fp, LOCK_EX | LOCK_NB)) {
            $left = $deadline - ($this->now)();
            if ($left <= 0) {
                throw new GateBusy("session gate {$key}: lock not acquired in time");
            }
            $nap = min(0.05, $left);
            ($this->sleep)($nap);
            $waited += $nap;
        }
    }

    /** @param resource $fp */
    private function unlock($fp): void
    {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

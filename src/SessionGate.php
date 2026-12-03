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
                    $live[$token] = $now + $this->leaseSeconds;
                    $this->write($key, $live);
                    return $token;
                }

                // The soonest expiry is the longest this caller can have to
                // wait: a live tunnel that is used will be released sooner.
                $soonest = min($live);
                $wait = $soonest - $now;
                if ($now + max(0.0, $wait) > $deadline) {
                    throw new GateBusy(sprintf(
                        'session gate %s: %d of %d leases live, next expiry in %.1fs',
                        $key,
                        count($live),
                        $this->limit,
                        max(0.0, $wait),
                    ));
                }

                // Sleep outside the lock: other processes must be able to
                // release while this one waits for its turn.
                flock($lock, LOCK_UN);
                ($this->sleep)(max(0.05, $wait));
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
            $live[$token] = ($this->now)() + $this->leaseSeconds;
            $this->write($key, $live);
            return true;
        } finally {
            $this->unlock($lock);
        }
    }

    /** @return array{limit: int, live: int, free: int, leases: list<float>} */
    public function status(string $key = 'default'): array
    {
        $now = ($this->now)();
        $lock = $this->lock($key, $now + self::LOCK_WAIT_SECONDS);
        try {
            $live = $this->liveLeases($key, $now);
            return [
                'limit' => $this->limit,
                'live' => count($live),
                'free' => max(0, $this->limit - count($live)),
                'leases' => array_values($live),
            ];
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Live leases only: expired entries are dropped here, so a crashed holder
     * frees its slot on the next acquire instead of needing an operator.
     *
     * @return array<string, float> token => expiry
     */
    private function liveLeases(string $key, float $now): array
    {
        $state = $this->read($key);
        $live = [];
        foreach ($state as $token => $expiry) {
            if (!is_string($token) || !is_float($expiry) && !is_int($expiry)) {
                continue;
            }
            if ((float)$expiry > $now) {
                $live[$token] = (float)$expiry;
            }
        }
        return $live;
    }

    private function newToken(string $key): string
    {
        return $key . '-' . bin2hex(random_bytes(8));
    }

    /** @return array<string, float> */
    private function read(string $key): array
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, float> $leases */
    private function write(string $key, array $leases): void
    {
        $path = $this->path($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new EgressException("cannot create session-gate dir {$dir}");
        }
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

    private function slug(string $key): string
    {
        // A readable prefix plus a hash: "a/b" and "a-b" must not share state.
        return 'sessions-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $key)
            . '-' . substr(hash('sha256', $key), 0, 8);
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

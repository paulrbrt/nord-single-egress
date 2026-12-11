<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * Cross-process login gate.
 *
 * A single-device VPN account meters logins per credential window (3 per
 * 10 minutes on the measured NordVPN account). Every process that wants to
 * mint a tunnel must come through here, or a fleet of workers will each burn
 * the budget and the account gets throttled or penalised. The Manager holds
 * one handle ever, so mints are rare by construction; this gate is the
 * fail-fast backstop that keeps a shed storm from spending the window
 * faster than it slides.
 *
 * The gate is a file lock plus a small JSON state file, so it works across
 * PHP processes, CLI daemons and independent scripts on one host:
 *
 *   slot lock  (flock)  — serialises the check-and-stamp
 *   state file (JSON)   — the timestamps of recent acquisitions
 *
 * Acquisition RESERVES the slot before the caller opens the tunnel — the
 * conservative choice: if a login then fails, a slot was spent, which is the
 * truth the provider would also see.
 */
final class LoginGate
{
    /** How long a lock wait may last when the caller has no wait budget. */
    public const LOCK_WAIT_SECONDS = 5.0;

    /** @var \Closure(): float */
    private \Closure $now;

    /** @var \Closure(float): void */
    private \Closure $sleep;

    /**
     * @param null|\Closure(): float          $now   injectable clock, for tests
     * @param null|\Closure(float): void      $sleep injectable sleep, for tests
     */
    public function __construct(
        private readonly string $stateDir,
        private readonly int $limit = 3,
        private readonly int $windowSeconds = 600,
        private readonly int $waitSeconds = 0,
        ?\Closure $now = null,
        ?\Closure $sleep = null,
    ) {
        if ($limit < 1) {
            throw new \InvalidArgumentException('limit must be >= 1');
        }
        if ($windowSeconds < 1) {
            throw new \InvalidArgumentException('windowSeconds must be >= 1');
        }
        if ($waitSeconds < 0) {
            throw new \InvalidArgumentException('waitSeconds must be >= 0 (0 = fail fast, never wait)');
        }
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int)round($seconds * 1_000_000));
            }
        };
    }

    /**
     * Wait until a login slot is available, take it and record the stamp.
     * With waitSeconds 0 this never sleeps: a full window is a GateBusy at
     * once (the single-threaded server path; no request ever queues).
     *
     * @return float seconds spent waiting (0.0 when a slot was free)
     * @throws GateBusy when no slot frees up inside the wait budget
     */
    public function acquire(string $key = 'default'): float
    {
        $started = ($this->now)();
        $deadline = $started + $this->waitSeconds;
        // Fail-fast takes the lock with no waiting at all: contention is a
        // GateBusy at once, never a sleep. A waiting gate bounds its lock
        // wait by the same deadline as its slot wait.
        $lock = $this->lock($key, $this->waitSeconds === 0 ? $started : $deadline);

        try {
            while (true) {
                $now = ($this->now)();
                $stamps = $this->recentStamps($key, $now);

                if (count($stamps) < $this->limit) {
                    $stamps[] = $now;
                    $this->write($key, $stamps);
                    return max(0.0, $now - $started);
                }

                $oldest = min($stamps);
                $wait = ($oldest + $this->windowSeconds) - $now;
                if ($this->waitSeconds === 0) {
                    throw new GateBusy(sprintf(
                        'login gate %s: no slot (fail-fast, next in %.1fs)',
                        $key,
                        max(0.0, $wait),
                    ));
                }
                if ($now + max(0.0, $wait) > $deadline) {
                    throw new GateBusy(sprintf(
                        'login gate %s: no slot inside %.1fs (next in %.1fs)',
                        $key,
                        $this->waitSeconds,
                        max(0.0, $wait),
                    ));
                }

                // Sleep outside the lock so other processes are not blocked
                // while this one waits for its turn.
                flock($lock, LOCK_UN);
                ($this->sleep)(max(0.05, $wait));
                $this->waitForLock($lock, $key, $deadline);
            }
        } finally {
            $this->unlock($lock);
        }
    }

    /** Seconds until the next slot frees up (0.0 when one is free now). */
    public function remaining(string $key = 'default'): float
    {
        $lock = $this->lock($key, ($this->now)() + self::LOCK_WAIT_SECONDS);
        try {
            $now = ($this->now)();
            $stamps = $this->recentStamps($key, $now);
            if (count($stamps) < $this->limit) {
                return 0.0;
            }
            return max(0.0, (min($stamps) + $this->windowSeconds) - $now);
        } finally {
            $this->unlock($lock);
        }
    }

    /** @return list<float> stamps still inside the window */
    private function recentStamps(string $key, float $now): array
    {
        $path = $this->statePath($key);
        if (!is_file($path)) {
            return [];
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new EgressException("login gate: cannot read {$path}");
        }
        if (trim($bytes) === '') {
            throw new EgressException("login gate: {$path} is empty (torn write?)");
        }
        $raw = json_decode($bytes, true);
        if (!is_array($raw) || !is_array($raw['stamps'] ?? null)) {
            throw new EgressException("login gate: {$path} is not valid login state");
        }
        $stamps = $raw['stamps'];
        $out = [];
        foreach ($stamps as $stamp) {
            if (is_numeric($stamp) && (float)$stamp > $now - $this->windowSeconds) {
                $out[] = (float)$stamp;
            }
        }
        return $out;
    }

    /** @param list<float> $stamps */
    private function write(string $key, array $stamps): void
    {
        $path = $this->statePath($key);
        $this->ensureDir();
        $tmp = $path . '.' . getmypid() . '.tmp';
        $payload = (string)json_encode(['stamps' => $stamps], JSON_THROW_ON_ERROR);
        $ok = @file_put_contents($tmp, $payload) === strlen($payload);
        if ($ok) {
            @chmod($tmp, 0600);
            $ok = @rename($tmp, $path);
        }
        if (!$ok) {
            @unlink($tmp);
            throw new EgressException("login gate {$key}: cannot write {$path}");
        }
    }

    /**
     * Take the gate's lock, waiting no later than $deadline.
     *
     * @return resource
     * @throws GateBusy when the lock is still held at the deadline
     */
    private function lock(string $key, float $deadline)
    {
        $this->ensureDir();
        $path = $this->lockPath($key);
        $fp = @fopen($path, 'c');
        if ($fp === false) {
            throw new \RuntimeException("login gate {$key}: cannot open {$path}");
        }
        try {
            $this->waitForLock($fp, $key, $deadline);
        } catch (\Throwable $e) {
            @fclose($fp);
            throw $e;
        }
        return $fp;
    }

    /**
     * Wait for LOCK_EX without waiting forever.
     *
     * A holder that dies releases the lock, but a holder that hangs (a stuck
     * request, a suspended process) would otherwise block every other worker
     * with no way out. Contention is bounded by the caller's deadline and
     * reported as GateBusy, which callers already handle.
     *
     * @param resource $fp
     * @throws GateBusy
     */
    private function waitForLock($fp, string $key, float $deadline): void
    {
        while (!@flock($fp, LOCK_EX | LOCK_NB)) {
            $now = ($this->now)();
            if ($now >= $deadline) {
                throw new GateBusy("login gate {$key}: lock still held at the wait deadline");
            }
            ($this->sleep)(min(0.05, max(0.01, $deadline - $now)));
        }
    }

    /** @param resource $fp */
    private function unlock($fp): void
    {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0770, true) && !is_dir($this->stateDir)) {
            throw new \RuntimeException("login gate: cannot create {$this->stateDir}");
        }
    }

    private function statePath(string $key): string
    {
        return $this->stateDir . '/login-gate-' . $this->slug($key) . '.json';
    }

    private function lockPath(string $key): string
    {
        return $this->stateDir . '/login-gate-' . $this->slug($key) . '.lock';
    }

    private function slug(string $key): string
    {
        $slug = preg_replace('/[^a-z0-9_.-]+/i', '-', $key) ?? 'default';
        return $slug === '' ? 'default' : $slug;
    }
}

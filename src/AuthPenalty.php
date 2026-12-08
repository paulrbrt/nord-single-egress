<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * What a refused proxy login MEANS: one exit, or the whole credential.
 *
 * A proxy answers an unauthenticated or over-cap login with HTTP 407. The
 * important, measurable fact is that a 407 follows the EXIT far more often
 * than it follows the account: from one client, in one second, one exit
 * answered a normal request while another answered 407. Treating every
 * refusal as an account-wide stop therefore parks the whole fleet behind one
 * exit's problem - and the parked fleet then looks exactly like an outage
 * caused by the provider, when nothing ever left the machine.
 *
 * This class keeps the two decisions apart:
 *
 *  - ONE exit refused  -> that exit rests for `exitRestSeconds`. Every other
 *    exit keeps serving. The rest is a hint, not a verdict: callers may still
 *    try a resting exit when nothing else is left, because a real refusal is
 *    cheap and a self-imposed blackout is not.
 *  - a CLUSTER of distinct exits refused inside `clusterWindowSeconds` -> the
 *    credential itself is being refused. Only then does the whole credential
 *    rest, with an adaptive window (base, doubled per fresh episode, capped).
 *
 * State is a small JSON file guarded by a lock, so independent processes on
 * one host share one answer. The clock and the lock are injectable for tests.
 */
final class AuthPenalty
{
    /** Default rest for ONE exit whose login was refused, in seconds. */
    public const EXIT_REST_SECONDS = 60;
    /** Distinct exits that must refuse inside the window to mean "the credential". */
    public const CLUSTER_EXITS = 3;
    /** Window in which those refusals count together, in seconds. */
    public const CLUSTER_WINDOW_SECONDS = 60;
    /** First credential rest, and the ceiling the doubling reaches. */
    public const BASE_WINDOW_SECONDS = 60;
    public const MAX_WINDOW_SECONDS = 300;
    /** A quiet period longer than this forgets the previous escalation. */
    public const MEMORY_SECONDS = 3600;

    /** @var \Closure(): float */
    private \Closure $now;

    public function __construct(
        private readonly string $stateFile,
        private readonly int $exitRestSeconds = self::EXIT_REST_SECONDS,
        private readonly int $clusterExits = self::CLUSTER_EXITS,
        private readonly int $clusterWindowSeconds = self::CLUSTER_WINDOW_SECONDS,
        private readonly int $baseWindowSeconds = self::BASE_WINDOW_SECONDS,
        private readonly int $maxWindowSeconds = self::MAX_WINDOW_SECONDS,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): float => microtime(true);
        if ($this->exitRestSeconds < 1 || $this->clusterExits < 1 || $this->clusterWindowSeconds < 1) {
            throw new \InvalidArgumentException('AuthPenalty windows must be positive');
        }
    }

    /** @param array<string, mixed> $config keys: egress_auth_penalty_file */
    public static function fromConfig(array $config, string $defaultFile = ''): self
    {
        return new self(
            (string)($config['egress_auth_penalty_file'] ?? $defaultFile),
            (int)($config['egress_auth_exit_rest_s'] ?? self::EXIT_REST_SECONDS),
            (int)($config['egress_auth_cluster_exits'] ?? self::CLUSTER_EXITS),
            (int)($config['egress_auth_cluster_window_s'] ?? self::CLUSTER_WINDOW_SECONDS),
            (int)($config['egress_auth_window_s'] ?? self::BASE_WINDOW_SECONDS),
            (int)($config['egress_auth_max_window_s'] ?? self::MAX_WINDOW_SECONDS),
        );
    }

    private function clock(): float
    {
        return (float)($this->now)();
    }

    /**
     * One exit refused its login.
     *
     * Records the refusal, rests that exit, and - only when enough DISTINCT
     * exits refused inside the window - arms the credential window.
     *
     * @return array{exit_resting_until: int, credential_until: int}
     */
    public function recordRefusal(string $exitKey): array
    {
        $now = $this->clock();
        return $this->mutate(function (array $st) use ($now, $exitKey): array {
            $exits = is_array($st['exits'] ?? null) ? $st['exits'] : [];
            $exits[$exitKey] = ['fail' => $now, 'fails' => 1];
            $st['exits'] = $exits;

            $refusals = is_array($st['refusals'] ?? null) ? $st['refusals'] : [];
            $refusals[] = ['exit' => $exitKey, 'at' => $now];
            $clusterWindow = $this->clusterWindowSeconds;
            $refusals = array_values(array_filter(
                $refusals,
                static fn(array $r): bool => ($now - (float)($r['at'] ?? 0)) < $clusterWindow
            ));
            $st['refusals'] = $refusals;

            $distinct = [];
            foreach ($refusals as $r) {
                $distinct[(string)($r['exit'] ?? '?')] = true;
            }
            if (count($distinct) >= $this->clusterExits) {
                $until = (int)($st['credential_until'] ?? 0);
                if ($now < $until) {
                    // Already inside a window: do not extend it.
                    $window = $until - $now;
                } else {
                    $lastAt = (int)($st['last_episode_at'] ?? 0);
                    $lastWindow = (int)($st['last_window_s'] ?? 0);
                    $window = ($lastAt > 0 && ($now - $lastAt) < self::MEMORY_SECONDS)
                        ? min($this->maxWindowSeconds, max($this->baseWindowSeconds, $lastWindow * 2))
                        : $this->baseWindowSeconds;
                    $st['credential_until'] = (int)$now + $window;
                    $st['last_window_s'] = $window;
                    $st['last_episode_at'] = (int)$now;
                }
                $st['refusals'] = [];
            }
            $st['exit_rest_s'] = $this->exitRestSeconds;
            return $st;
        });
    }

    /** One exit logged in successfully: its rest is over. */
    public function recordSuccess(string $exitKey): void
    {
        $now = $this->clock();
        $this->mutate(function (array $st) use ($now, $exitKey): array {
            $exits = is_array($st['exits'] ?? null) ? $st['exits'] : [];
            unset($exits[$exitKey]);
            $st['exits'] = $exits;
            // The credential window expires only by time.
            if ((int)($st['credential_until'] ?? 0) > 0
                && (int)$st['credential_until'] <= $now) {
                $st['credential_until'] = 0;
            }
            return $st;
        });
    }

    /** Is THIS exit resting after its own refusal? */
    public function exitResting(string $exitKey): bool
    {
        $st = $this->read();
        $row = $st['exits'][$exitKey] ?? null;
        if (!is_array($row)) {
            return false;
        }
        $fail = (float)($row['fail'] ?? 0);
        return $fail > 0 && ($this->clock() - $fail) < $this->exitRestSeconds;
    }

    /** Is the CREDENTIAL resting (a cluster of distinct exits refused)? */
    public function credentialResting(): bool
    {
        return $this->penaltyUntil() > $this->clock();
    }

    /** Unix time the credential rest ends (0 when none). */
    public function penaltyUntil(): int
    {
        return (int)($this->read()['credential_until'] ?? 0);
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $st = $this->read();
        $now = $this->clock();
        $resting = 0;
        foreach ((array)($st['exits'] ?? []) as $row) {
            if (is_array($row) && (float)($row['fail'] ?? 0) > 0
                && ($now - (float)$row['fail']) < $this->exitRestSeconds) {
                $resting++;
            }
        }
        return [
            'credential_until' => (int)($st['credential_until'] ?? 0),
            'credential_resting' => (int)($st['credential_until'] ?? 0) > $now,
            'exits_resting' => $resting,
            'last_window_s' => (int)($st['last_window_s'] ?? 0),
            'last_episode_at' => (int)($st['last_episode_at'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws EgressException when the state file exists but cannot be trusted:
     *         an unreadable or corrupt penalty file read as "no penalty" would
     *         silently un-rest a refused credential.
     */
    private function read(): array
    {
        if ($this->stateFile === '') {
            return [];
        }
        if (!is_file($this->stateFile)) {
            return [];
        }
        $raw = @file_get_contents($this->stateFile);
        if ($raw === false) {
            throw new EgressException("auth penalty: cannot read {$this->stateFile}");
        }
        if (trim($raw) === '') {
            throw new EgressException("auth penalty: {$this->stateFile} is empty (torn write?)");
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new EgressException("auth penalty: {$this->stateFile} is not valid JSON state");
        }
        return $decoded;
    }

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $fn
     * @return array<string, int>
     */
    private function mutate(\Closure $fn): array
    {
        $now = $this->clock();
        if ($this->stateFile === '') {
            $st = $fn([]);
            return [
                'exit_resting_until' => $now + $this->exitRestSeconds,
                'credential_until' => (int)($st['credential_until'] ?? 0),
            ];
        }
        $dir = dirname($this->stateFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $lock = @fopen($this->stateFile . '.lock', 'c');
        if (!is_resource($lock) || !@flock($lock, LOCK_EX)) {
            // Without the lock the read-modify-write is not atomic against
            // sibling processes; fail closed rather than lose a penalty.
            if (is_resource($lock)) {
                @fclose($lock);
            }
            throw new EgressException("auth penalty: cannot lock {$this->stateFile}");
        }
        try {
            $st = $fn($this->read());
            $st['updated'] = $now;
            $tmp = $this->stateFile . '.tmp.' . getmypid();
            $payload = (string)json_encode($st, JSON_THROW_ON_ERROR);
            if (@file_put_contents($tmp, $payload) !== strlen($payload)) {
                @unlink($tmp);
                throw new EgressException("auth penalty: cannot write {$this->stateFile}");
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $this->stateFile)) {
                @unlink($tmp);
                throw new EgressException("auth penalty: cannot replace {$this->stateFile}");
            }
            return [
                'exit_resting_until' => $now + $this->exitRestSeconds,
                'credential_until' => (int)($st['credential_until'] ?? 0),
            ];
        } finally {
            if (is_resource($lock)) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }
}

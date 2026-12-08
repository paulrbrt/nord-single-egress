<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The rotation state machine for egress exits, with the anti-thrash rules and
 * a persisted, cross-process record.
 *
 * Why a ledger and not a counter: an exit is rotated out for a REASON (the
 * provider shed it, the tunnel died), and the same exit must not be rotated
 * back in a minute later, nor may two processes both decide to rotate. The
 * ledger keeps one row per exit (state, evidence, cooldowns) plus a rotation
 * ring so the fleet's session budget is bounded no matter how many workers
 * call it.
 *
 * The rules encoded here are the measured ones:
 * - a shed is a property of the EXIT, not of the tunnel: it must cool;
 * - a credential refusal (407) is NOT a reason to rotate - rotating a
 *   throttled credential across more hosts is what turns a short penalty into
 *   a long one;
 * - the fleet may only open a bounded number of sessions per minute and may
 *   only touch a bounded number of distinct servers per hour, because the
 *   provider meters authenticated sessions per credential;
 * - an exit returns only on evidence (a successful probe), never on a timer.
 *
 * This class knows nothing about any application: outcomes come in as
 * ok|shed|transport|auth and the caller decides what each means.
 */
final class RotationLedger
{
    public const OK = 'ok';
    public const SHED = 'shed';
    public const TRANSPORT = 'transport';
    public const AUTH = 'auth';

    public const CANDIDATE = 'candidate';
    public const VERIFYING = 'verifying';
    public const WARM = 'warm';
    public const SERVING = 'serving';
    public const COOLING = 'cooling';
    public const RETIRED = 'retired';

    /** Sheds on ONE exit inside the window that prove it is being refused. */
    public const SHED_LINES = 5;
    public const SHED_WINDOW_S = 120;
    /** Consecutive transport failures that prove the tunnel is dead. */
    public const TRANSPORT_STRIKES = 3;
    /** Rest after a shed or a dead tunnel before one rehab probe. */
    public const COOLDOWN_S = 600;
    /** Minimum time an exit serves before it may be rotated out again. */
    public const DWELL_S = 300;
    /** Minimum gap between two rotations of the fleet. */
    public const ROTATION_GAP_S = 600;
    /** Rotations allowed per hour: soft warns, hard refuses. */
    public const ROTATIONS_SOFT_PER_H = 3;
    public const ROTATIONS_HARD_PER_H = 6;
    /** Distinct servers the fleet may touch per hour (credential-sharing shape). */
    public const DISTINCT_SERVERS_PER_H = 10;
    /** New logins allowed per window, and the minimum spacing between them. */
    public const LOGINS_PER_WINDOW = 5;
    public const LOGIN_WINDOW_S = 60;
    public const LOGIN_MIN_GAP_S = 3.0;
    /** Failed rehab probes before an exit is retired. */
    public const REHABS_MAX = 3;
    /** Recovery evidence: good reads before a cooled exit is trusted again. */
    public const RECOVER_OK = 20;
    public const RECOVER_WINDOW_S = 120;

    /** @var array<string, array<string, mixed>> exit id => record */
    private array $exits = [];
    /** @var list<float> rotation timestamps */
    private array $rotations = [];
    /** @var list<float> login timestamps */
    private array $logins = [];
    /** @var list<array<string, mixed>> rotation log rows */
    private array $log = [];

    private ?float $lastRotationAt = null;
    private ?float $lastLoginAt = null;
    private ?string $pinned = null;
    /** @var array<string, list<float>> per-exit claim stamps inside the window */
    private array $claims = [];

    public function __construct(
        private readonly string $stateFile = '',
        private readonly int $shedLines = self::SHED_LINES,
        private readonly int $cooldownS = self::COOLDOWN_S,
        private readonly int $dwellS = self::DWELL_S,
        private readonly int $rotationGapS = self::ROTATION_GAP_S,
        private readonly int $hardPerHour = self::ROTATIONS_HARD_PER_H,
        private readonly int $distinctPerHour = self::DISTINCT_SERVERS_PER_H,
        private readonly ?\Closure $now = null,
    ) {
        if ($stateFile !== '') {
            $this->load();
        }
    }

    private function clock(): float
    {
        return $this->now !== null ? (float)($this->now)() : microtime(true);
    }

    /** One exit's record, created on first mention. @return array<string, mixed> */
    private function row(string $id): array
    {
        if (!isset($this->exits[$id])) {
            $this->exits[$id] = [
                'state' => self::CANDIDATE,
                'since' => $this->clock(),
                'strikes' => 0,
                'sheds' => 0,
                'shed_window' => 0.0,
                'last_ok' => 0.0,
                'last_fail' => 0.0,
                'ok_streak' => 0,
                'cooldown_until' => 0.0,
                'rehabs' => 0,
                'verified_at' => 0.0,
                'score' => 0.5,
            ];
        }
        return $this->exits[$id];
    }

    /**
     * Record what an exit did.
     *
     * A credential refusal (auth) never cools or rotates anything: it is the
     * signal to STOP, and the caller must rest the whole credential.
     */
    public function record(string $id, string $kind): void
    {
        $this->transact(function () use ($id, $kind): void {
            if ($id === '') {
                return;
            }
            $now = $this->clock();
            $row = $this->row($id);
            if ($kind === self::OK) {
                $row['last_ok'] = $now;
                $row['ok_streak'] = (int)$row['ok_streak'] + 1;
                $row['strikes'] = 0;
                $row['sheds'] = 0;
                $row['score'] = min(1.0, (float)$row['score'] * 0.9 + 0.1);
                if ($row['state'] === self::COOLING && $row['ok_streak'] >= self::RECOVER_OK) {
                    $row['state'] = self::WARM;
                    $row['since'] = $now;
                    $row['rehabs'] = 0;
                }
                $this->exits[$id] = $row;
                return;
            }
            if ($kind === self::AUTH) {
                // Deliberately no state change: the credential is the subject.
                $row['last_fail'] = $now;
                $this->exits[$id] = $row;
                return;
            }
            $row['last_fail'] = $now;
            $row['ok_streak'] = 0;
            $row['score'] = max(0.0, (float)$row['score'] * 0.9);
            if ($kind === self::SHED) {
                if ($now - (float)$row['shed_window'] > self::SHED_WINDOW_S) {
                    $row['shed_window'] = $now;
                    $row['sheds'] = 0;
                }
                $row['sheds'] = (int)$row['sheds'] + 1;
                if ($row['sheds'] >= $this->shedLines) {
                    $row['state'] = self::COOLING;
                    $row['since'] = $now;
                    $row['cooldown_until'] = $now + $this->cooldownS;
                    $row['sheds'] = 0;
                }
            } else { // transport
                $row['strikes'] = (int)$row['strikes'] + 1;
                if ($row['strikes'] >= self::TRANSPORT_STRIKES) {
                    $row['state'] = self::COOLING;
                    $row['since'] = $now;
                    $row['cooldown_until'] = $now + $this->cooldownS;
                    $row['strikes'] = 0;
                }
            }
            $this->exits[$id] = $row;
            });
    }

    /** A verification probe passed: the exit may be used. */
    public function markVerified(string $id, bool $ok): void
    {
        $this->transact(function () use ($id, $ok): void {
            $now = $this->clock();
            $row = $this->row($id);
            $row['verified_at'] = $ok ? $now : 0.0;
            if ($ok) {
                $row['state'] = self::WARM;
                $row['since'] = $now;
                $row['score'] = min(1.0, (float)$row['score'] + 0.2);
                $row['rehabs'] = 0;
            } elseif ($row['state'] === self::COOLING) {
                $row['rehabs'] = (int)$row['rehabs'] + 1;
                $row['cooldown_until'] = $now + $this->cooldownS;
                if ((int)$row['rehabs'] >= self::REHABS_MAX) {
                    $row['state'] = self::RETIRED;
                    $row['since'] = $now;
                }
            }
            $this->exits[$id] = $row;
            });
    }

    public function markServing(string $id, bool $pinned = false): void
    {
        $this->transact(function () use ($id, $pinned): void {
            $row = $this->row($id);
            $row['state'] = self::SERVING;
            $row['since'] = $this->clock();
            $this->exits[$id] = $row;
            if ($pinned) {
                $this->pinned = $id;
            }
            });
    }

    public function stateOf(string $id): string
    {
        return (string)($this->exits[$id]['state'] ?? self::CANDIDATE);
    }

    /** @return array<string, mixed> */
    public function recordOf(string $id): array
    {
        return $this->row($id);
    }

    /** Is this exit usable right now (warm/serving and not cooling)? */
    public function usable(string $id): bool
    {
        $row = $this->exits[$id] ?? null;
        if ($row === null) {
            return false;
        }
        $state = (string)$row['state'];
        if ($state === self::COOLING || $state === self::RETIRED) {
            return false;
        }
        if ($state === self::WARM || $state === self::SERVING) {
            return $this->clock() >= (float)$row['cooldown_until'];
        }
        return false;
    }

    /** May the fleet open one more authenticated session now? */
    public function mayLogin(): bool
    {
        $now = $this->clock();
        $this->logins = array_values(array_filter(
            $this->logins,
            static fn(float $ts): bool => $now - $ts < self::LOGIN_WINDOW_S
        ));
        if (count($this->logins) >= self::LOGINS_PER_WINDOW) {
            return false;
        }
        if ($this->lastLoginAt !== null && $now - $this->lastLoginAt < self::LOGIN_MIN_GAP_S) {
            return false;
        }
        return true;
    }

    public function noteLogin(): void
    {
        $this->transact(function (): void {
            $now = $this->clock();
            $this->logins[] = $now;
            $this->lastLoginAt = $now;
        });
    }

    /**
     * The exit to rotate OUT, or null when nothing justifies a rotation.
     *
     * Only evidence rotates: a cooled exit, or a serving exit that has served
     * past its dwell and is cooling. Never a single failure, never auth.
     */
    public function rotationCandidate(): ?string
    {
        $now = $this->clock();
        if ($this->lastRotationAt !== null && $now - $this->lastRotationAt < $this->rotationGapS) {
            return null;
        }
        $this->rotations = array_values(array_filter(
            $this->rotations,
            static fn(float $ts): bool => $now - $ts < 3600
        ));
        if (count($this->rotations) >= $this->hardPerHour) {
            return null;
        }
        foreach ($this->exits as $id => $row) {
            if ((string)$row['state'] === self::SERVING
                && $now - (float)$row['since'] >= $this->dwellS
                && $now >= (float)$row['cooldown_until']
                && (int)$row['sheds'] >= $this->shedLines) {
                return (string)$id;
            }
        }
        return null;
    }

    /**
     * Choose a replacement from candidates: verified, not serving, best score,
     * never a duplicate and never over the distinct-servers-per-hour budget.
     *
     * @param list<string> $candidates
     * @param list<string> $serving
     */
    public function chooseReplacement(array $candidates, array $serving): ?string
    {
        $now = $this->clock();
        $recent = [];
        foreach ($this->log as $entry) {
            if ($now - (float)($entry['at'] ?? 0) < 3600 && isset($entry['to'])) {
                $recent[(string)$entry['to']] = true;
            }
        }
        if (count($recent) >= $this->distinctPerHour) {
            return null;
        }
        $best = null;
        $bestScore = -1.0;
        foreach ($candidates as $id) {
            $id = (string)$id;
            if ($id === '' || in_array($id, $serving, true) || isset($recent[$id])) {
                continue;
            }
            $row = $this->row($id);
            if ((string)$row['state'] === self::RETIRED) {
                continue;
            }
            $score = (float)$row['score'];
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $id;
            }
        }
        return $best;
    }

    /** Record a completed rotation (after the switch). */
    public function noteRotation(string $from, string $to, string $trigger, string $evidence = ''): void
    {
        $this->transact(function () use ($from, $to, $trigger, $evidence): void {
            $now = $this->clock();
            $this->rotations[] = $now;
            $this->lastRotationAt = $now;
            $this->log[] = [
                'at' => $now,
                'from' => $from,
                'to' => $to,
                'trigger' => $trigger,
                'evidence' => $evidence,
                'pid' => getmypid(),
            ];
            if (count($this->log) > 200) {
                $this->log = array_slice($this->log, -200);
            }
            if ($from !== '') {
                $row = $this->row($from);
                $row['state'] = self::COOLING;
                $row['since'] = $now;
                $row['cooldown_until'] = $now + $this->cooldownS;
                $row['sheds'] = 0;
                $this->exits[$from] = $row;
            }
            if ($to !== '') {
                $row = $this->row($to);
                $row['state'] = self::SERVING;
                $row['since'] = $now;
                $this->exits[$to] = $row;
                $this->pinned = $to;
            }
            });
    }

    public function pinned(): ?string
    {
        return $this->pinned;
    }

    public function setPinned(string $id): void
    {
        $this->transact(function () use ($id): void {
            $this->pinned = $id;
        });
    }


    /**
     * Claim the next exit for one request inside a rolling window.
     *
     * Returns the first candidate (in the caller's preference order) whose
     * recorded use inside the window is below $perWindow, records this use,
     * and persists atomically. When every candidate is at its ceiling the
     * least-used candidate wins; an empty candidate list returns null. The
     * claim is recorded BEFORE the caller uses the exit: a failed request
     * still spent the address. State lives under its own 'claims' key so the
     * rotation evidence above is untouched. A corrupt claim file fails
     * closed like every other state file here.
     *
     * @param list<string> $ids candidate exit ids, in preference order
     */
    public function claimAny(array $ids, int $perWindow, int $windowS = 600): ?string
    {
        $ids = array_values(array_filter(array_map(
            static fn($id): string => trim((string)$id),
            $ids,
        ), static fn(string $id): bool => $id !== ''));
        if ($ids === []) {
            return null;
        }
        $perWindow = max(0, $perWindow);
        $windowS = max(1, $windowS);
        $picked = null;
        $this->transact(function () use ($ids, $perWindow, $windowS, &$picked): void {
            $now = $this->clock();
            $cut = $now - $windowS;
            $claims = is_array($this->claims ?? null) ? $this->claims : [];
            $counts = [];
            foreach ($ids as $id) {
                $live = [];
                foreach ((array)($claims[$id] ?? []) as $ts) {
                    if (is_numeric($ts) && (float)$ts > $cut) {
                        $live[] = (float)$ts;
                    }
                }
                $claims[$id] = $live;
                $counts[$id] = count($live);
            }
            if ($perWindow > 0) {
                foreach ($ids as $id) {
                    if ($counts[$id] < $perWindow) {
                        $picked = $id;
                        break;
                    }
                }
            }
            if ($picked === null) {
                $picked = $ids[0];
                $bestN = PHP_INT_MAX;
                foreach ($ids as $id) {
                    if ($counts[$id] < $bestN) {
                        $bestN = $counts[$id];
                        $picked = $id;
                    }
                }
            }
            $claims[$picked][] = $now;
            // Prune exits with no live stamps so the file cannot grow forever.
            foreach ($claims as $id => $rows) {
                $live = array_values(array_filter(
                    (array)$rows,
                    static fn($ts): bool => is_numeric($ts) && (float)$ts > $cut,
                ));
                if ($live === []) {
                    unset($claims[$id]);
                } else {
                    $claims[$id] = $live;
                }
            }
            $this->claims = $claims;
        });
        return $picked;
    }

    public function claimCount(string $id, int $windowS = 600): int
    {
        $now = $this->clock();
        $cut = $now - max(1, $windowS);
        $n = 0;
        foreach ((array)($this->claims[$id] ?? []) as $ts) {
            if (is_numeric($ts) && (float)$ts > $cut) {
                $n++;
            }
        }
        return $n;
    }

    /** @return array<string, mixed> a compact view for status/logs */
    public function snapshot(): array
    {
        $now = $this->clock();
        $states = [];
        foreach ($this->exits as $id => $row) {
            $states[(string)$row['state']] = (int)($states[(string)$row['state']] ?? 0) + 1;
        }
        $this->rotations = array_values(array_filter(
            $this->rotations,
            static fn(float $ts): bool => $now - $ts < 3600
        ));
        return [
            'pinned' => $this->pinned,
            'exits' => count($this->exits),
            'states' => $states,
            'rotations_last_hour' => count($this->rotations),
            'logins_last_minute' => count(array_filter(
                $this->logins,
                static fn(float $ts): bool => $now - $ts < self::LOGIN_WINDOW_S
            )),
            'last_rotation_at' => $this->lastRotationAt,
        ];
    }

    /** @return array<string, mixed> the persisted shape */
    public function export(): array
    {
        return [
            'exits' => $this->exits,
            'rotations' => $this->rotations,
            'logins' => $this->logins,
            'claims' => $this->claims,
            'log' => $this->log,
            'pinned' => $this->pinned,
            'last_rotation_at' => $this->lastRotationAt,
            'last_login_at' => $this->lastLoginAt,
            'format' => 1,
        ];
    }

    /** @param array<string, mixed> $state */
    public function import(array $state): void
    {
        $this->exits = is_array($state['exits'] ?? null) ? $state['exits'] : [];
        $this->rotations = is_array($state['rotations'] ?? null) ? array_values($state['rotations']) : [];
        $this->logins = is_array($state['logins'] ?? null) ? array_values($state['logins']) : [];
        $this->claims = is_array($state['claims'] ?? null) ? $state['claims'] : [];
        $this->log = is_array($state['log'] ?? null) ? array_values($state['log']) : [];
        $this->pinned = isset($state['pinned']) ? (string)$state['pinned'] : null;
        $this->lastRotationAt = isset($state['last_rotation_at']) ? (float)$state['last_rotation_at'] : null;
        $this->lastLoginAt = isset($state['last_login_at']) ? (float)$state['last_login_at'] : null;
    }

    private function load(): void
    {
        if ($this->stateFile === '') {
            return;
        }
        if (!is_file($this->stateFile)) {
            return;
        }
        $raw = @file_get_contents($this->stateFile);
        if ($raw === false) {
            throw new EgressException("rotation ledger: cannot read {$this->stateFile}");
        }
        if (trim($raw) === '') {
            throw new EgressException("rotation ledger: {$this->stateFile} is empty (torn write?)");
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new EgressException("rotation ledger: {$this->stateFile} is not valid JSON state");
        }
        $this->import($data);
    }

    /**
     * Run one mutation under the ledger lock: reload, mutate, persist.
     *
     * Every public mutator goes through here so two processes cannot both
     * decide from a stale snapshot and write over each other. The in-memory
     * state is refreshed from disk first; a corrupt file fails closed.
     *
     * @param \Closure(): void $mutator
     */
    private function transact(\Closure $mutator): void
    {
        if ($this->stateFile === '') {
            $mutator();
            return;
        }
        $dir = dirname($this->stateFile);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new EgressException("rotation ledger: cannot create {$dir}");
        }
        $lock = @fopen($this->stateFile . '.lock', 'c');
        if (!is_resource($lock) || !@flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                @fclose($lock);
            }
            throw new EgressException("rotation ledger: cannot lock {$this->stateFile}");
        }
        try {
            $this->load();
            $mutator();
            $this->saveLocked();
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private function saveLocked(): void
    {
        if ($this->stateFile === '') {
            return;
        }
        $tmp = $this->stateFile . '.tmp.' . getmypid();
        try {
            $payload = (string)json_encode($this->export(), JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new EgressException('rotation ledger: cannot encode state: ' . $e->getMessage(), 0, $e);
        }
        if (@file_put_contents($tmp, $payload) !== strlen($payload)) {
            @unlink($tmp);
            throw new EgressException("rotation ledger: cannot write {$this->stateFile}");
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $this->stateFile)) {
            @unlink($tmp);
            throw new EgressException("rotation ledger: cannot replace {$this->stateFile}");
        }
    }
}

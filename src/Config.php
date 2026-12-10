<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * Immutable configuration.
 *
 * Built from an array (a PHP file returning one, or a JSON file) so the same
 * shape can come from a config file, an environment loader or a test.
 */
final class Config
{
    /**
     * THE TWO LIMITS ARE DIFFERENT AND ONLY ONE IS USUALLY REAL.
     *
     * `loginLimit`/`loginWindowSeconds` is a LOGIN RATE (per window). Some
     * providers enforce one; a NordVPN account measured on 2026-12-03 does NOT
     * (12 simultaneous logins in under a second, no throttle thereafter), so a
     * rate gate configured for it only spends budget on healthy churn.
     *
     * `maxConcurrentSessions` is the CONCURRENT TUNNEL CAP, which is the limit
     * that account really has (12 measured: 16 requests answered four refusals,
     * 20 answered eight). 0 disables it. When it is set, a Manager holds a
     * lease per open tunnel and refuses only at the cap.
     */
    /** Baseline read budget, measured on a warm tunnel (seconds).
     *
     * A baseline, not a policy: it is what a new caller gets when it has no
     * opinion yet, and every caller can override it — per config, per request,
     * or per transport. A project that needs a different budget changes its own
     * configuration, never this file.
     */
    public const DEFAULT_REQUEST_TIMEOUT_S = 60.0;

    /** @param list<ExitPath> $paths */
    public function __construct(
        public readonly array $paths,
        public readonly string $stateDir,
        public readonly string $socketPath,
        public readonly float $requestTimeoutSeconds = self::DEFAULT_REQUEST_TIMEOUT_S,
        public readonly int $loginLimit = 0,
        public readonly int $loginWindowSeconds = 60,
        public readonly int $slots = 8,
        public readonly int $handoffRuntimeSeconds = 2700,
        public readonly int $rotationDwellSeconds = 300,
        public readonly ?string $pin = null,
        public readonly string $loginGateKey = 'credential',
        public readonly int $maxConcurrentSessions = 0,
        public readonly int $sessionLeaseSeconds = 900,
        public readonly string $rotationMode = 'single',
    ) {
        if ($paths === []) {
            throw new \InvalidArgumentException('at least one exit path is required');
        }
        if (trim($loginGateKey) === '') {
            throw new \InvalidArgumentException('loginGateKey must not be empty');
        }
        // 0 = this provider does not rate-limit logins (measured on NordVPN:
        // 12 simultaneous logins in under a second, no throttle). The limit
        // that remains is maxConcurrentSessions.
        if ($loginLimit < 0) {
            throw new \InvalidArgumentException('loginLimit must be >= 0 (0 = no rate gate)');
        }
        if ($loginWindowSeconds < 1) {
            throw new \InvalidArgumentException('loginWindowSeconds must be >= 1');
        }
        if ($slots < 1) {
            throw new \InvalidArgumentException('slots must be >= 1');
        }
        if ($maxConcurrentSessions < 0) {
            throw new \InvalidArgumentException('maxConcurrentSessions must be >= 0 (0 = no gate)');
        }
        if ($sessionLeaseSeconds < 3) {
            throw new \InvalidArgumentException(
                'sessionLeaseSeconds must be >= 3 (a heartbeat needs room to run)'
            );
        }
        // ROTATION MODE IS THE CONSUMER'S CHOICE, the library stays agnostic:
        // 'single' closes every tunnel on rotate (today's behaviour);
        // 'standby' keeps one pre-opened alternate tunnel ready so a
        // rotation swaps to it with no new login. Standby needs headroom:
        // serving tunnels (<= slots) plus one alternate must fit the cap.
        if (!in_array($rotationMode, ['single', 'standby'], true)) {
            throw new \InvalidArgumentException(
                "rotationMode must be 'single' or 'standby', got \"{$rotationMode}\""
            );
        }
        if ($rotationMode === 'standby' && count($paths) < 2) {
            throw new \InvalidArgumentException(
                'rotationMode standby requires at least two exit paths '
                . '(a standby tunnel needs somewhere else to stand)'
            );
        }
        if ($maxConcurrentSessions > 0 && $slots > $maxConcurrentSessions) {
            throw new \InvalidArgumentException(sprintf(
                'slots (%d) must not exceed maxConcurrentSessions (%d): '
                . 'the warm set can never be larger than the open-tunnel cap',
                $slots,
                $maxConcurrentSessions
            ));
        }
        if ($requestTimeoutSeconds <= 0) {
            throw new \InvalidArgumentException('requestTimeoutSeconds must be > 0');
        }
        if ($sessionLeaseSeconds <= $requestTimeoutSeconds) {
            throw new \InvalidArgumentException(sprintf(
                'sessionLeaseSeconds (%d) must exceed requestTimeoutSeconds (%d): '
                . 'a request must not outlive the lease that counts its tunnel',
                $sessionLeaseSeconds,
                $requestTimeoutSeconds
            ));
        }
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $stateDir = rtrim((string)($raw['state_dir'] ?? sys_get_temp_dir() . '/nord-single-egress'), '/');
        $socket = (string)($raw['socket_path'] ?? $stateDir . '/egress.sock');

        $paths = [];
        foreach ((array)($raw['paths'] ?? []) as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('each path must be an array');
            }
            $paths[] = new ExitPath(
                (string)($row['id'] ?? ''),
                (string)($row['group'] ?? 'default'),
                (string)($row['host'] ?? ''),
                (int)($row['port'] ?? 0),
                (string)($row['username'] ?? ''),
                (string)($row['password'] ?? ''),
                (string)($row['scheme'] ?? 'http'),
                isset($row['address']) ? (string)$row['address'] : null,
            );
        }

        return new self(
            $paths,
            $stateDir,
            $socket,
            (float)($raw['request_timeout_seconds'] ?? self::DEFAULT_REQUEST_TIMEOUT_S),
            (int)($raw['login_limit'] ?? 0),
            (int)($raw['login_window_seconds'] ?? 60),
            (int)($raw['slots'] ?? 8),
            (int)($raw['handoff_runtime_seconds'] ?? 2700),
            (int)($raw['rotation_dwell_seconds'] ?? 300),
            isset($raw['pin']) ? (string)$raw['pin'] : null,
            (string)($raw['login_gate_key'] ?? 'credential'),
            (int)($raw['max_concurrent_sessions'] ?? 0),
            (int)($raw['session_lease_seconds'] ?? 900),
            (string)($raw['rotation_mode'] ?? 'single'),
        );
    }

    /** Load a PHP file returning an array, or a JSON file. */
    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException("config not found: {$path}");
        }
        $raw = str_ends_with($path, '.json')
            ? json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)
            : require $path;
        if (!is_array($raw)) {
            throw new \InvalidArgumentException("config must return an array: {$path}");
        }
        return self::fromArray($raw);
    }

    /** The exit a fresh tunnel should use: the pin when named, else the first. */
    public function preferredPath(): ExitPath
    {
        if ($this->pin !== null) {
            foreach ($this->paths as $path) {
                if ($path->id === $this->pin) {
                    return $path;
                }
            }
        }
        return $this->paths[0];
    }

    public function pathById(string $id): ?ExitPath
    {
        foreach ($this->paths as $path) {
            if ($path->id === $id) {
                return $path;
            }
        }
        return null;
    }
}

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
     * THE TWO ACCOUNT LIMITS, BOTH REAL.
     *
     * `loginLimit`/`loginWindowSeconds` is a LOGIN RATE per credential
     * window: a NordVPN account allows 3 logins per 10 minutes. Only minting
     * a tunnel spends a login, and the Manager holds at most one handle —
     * destroying it before minting another — so logins are paced by
     * construction and this gate is a fail-fast backstop, never a queue.
     * 0 disables it explicitly.
     *
     * `maxConcurrentSessions` is the CONCURRENT TUNNEL CAP: 10 devices per
     * account, shared with the owner's own devices. With one handle ever it
     * binds only across processes. 0 disables it. When it is set, a Manager
     * holds a lease on its single tunnel and refuses only at the cap.
     */
    /** Baseline read budget, measured on a warm tunnel (seconds).
     *
     * A baseline, not a policy: it is what a new caller gets when it has no
     * opinion yet, and every caller can override it — per config, per request,
     * or per transport. A project that needs a different budget changes its own
     * configuration, never this file.
     */
    public const DEFAULT_REQUEST_TIMEOUT_S = 60.0;

    /**
     * @param list<ExitPath> $paths configured exits; empty selects catalogue
     *        candidates (the Manager walks the provider list itself)
     * @param string|null $catalogueUsername credential for catalogue-built
     *        exits; required when $paths is empty
     * @param string|null $cataloguePassword same, the password half
     */
    public function __construct(
        public readonly array $paths,
        public readonly string $stateDir,
        public readonly string $socketPath,
        public readonly float $requestTimeoutSeconds = self::DEFAULT_REQUEST_TIMEOUT_S,
        public readonly int $loginLimit = 3,
        public readonly int $loginWindowSeconds = 600,
        public readonly int $handoffRuntimeSeconds = 0,
        public readonly int $rotationDwellSeconds = 300,
        public readonly ?string $pin = null,
        public readonly string $loginGateKey = 'credential',
        public readonly int $maxConcurrentSessions = 10,
        public readonly int $sessionLeaseSeconds = 900,
        public readonly ?string $catalogueUsername = null,
        public readonly ?string $cataloguePassword = null,
    ) {
        if ($paths === [] && (($catalogueUsername ?? '') === '' || ($cataloguePassword ?? '') === '')) {
            throw new \InvalidArgumentException(
                'at least one exit path is required (or catalogue credentials for catalogue candidates)'
            );
        }
        if (trim($loginGateKey) === '') {
            throw new \InvalidArgumentException('loginGateKey must not be empty');
        }
        // The default is the measured NordVPN account contract (3 logins per
        // 10 minutes). 0 = the caller asserts this provider does not
        // rate-limit logins; the one-handle discipline still applies.
        if ($loginLimit < 0) {
            throw new \InvalidArgumentException('loginLimit must be >= 0 (0 = no rate gate)');
        }
        if ($loginWindowSeconds < 1) {
            throw new \InvalidArgumentException('loginWindowSeconds must be >= 1');
        }
        if ($maxConcurrentSessions < 0) {
            throw new \InvalidArgumentException('maxConcurrentSessions must be >= 0 (0 = no gate)');
        }
        if ($sessionLeaseSeconds < 3) {
            throw new \InvalidArgumentException(
                'sessionLeaseSeconds must be >= 3 (a heartbeat needs room to run)'
            );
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
            (int)($raw['login_limit'] ?? 3),
            (int)($raw['login_window_seconds'] ?? 600),
            (int)($raw['handoff_runtime_seconds'] ?? 0),
            (int)($raw['rotation_dwell_seconds'] ?? 300),
            isset($raw['pin']) ? (string)$raw['pin'] : null,
            (string)($raw['login_gate_key'] ?? 'credential'),
            (int)($raw['max_concurrent_sessions'] ?? 10),
            (int)($raw['session_lease_seconds'] ?? 900),
            isset($raw['catalogue_username']) ? (string)$raw['catalogue_username'] : null,
            isset($raw['catalogue_password']) ? (string)$raw['catalogue_password'] : null,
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

    /** The exit a fresh tunnel should use: the pin when named, else the first configured path. */
    public function preferredPath(): ExitPath
    {
        if ($this->pin !== null) {
            foreach ($this->paths as $path) {
                if ($path->id === $this->pin) {
                    return $path;
                }
            }
        }
        if ($this->paths === []) {
            throw new EgressException('no configured paths (catalogue candidates apply)');
        }
        return $this->paths[0];
    }
}

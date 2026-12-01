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
        public readonly int $loginLimit = 1,
        public readonly int $loginWindowSeconds = 60,
        public readonly int $slots = 8,
        public readonly int $handoffRuntimeSeconds = 2700,
        public readonly int $rotationDwellSeconds = 300,
        public readonly ?string $pin = null,
        public readonly string $loginGateKey = 'credential',
    ) {
        if ($paths === []) {
            throw new \InvalidArgumentException('at least one exit path is required');
        }
        if ($loginGateKey === '') {
            throw new \InvalidArgumentException('loginGateKey must not be empty');
        }
        if ($loginLimit < 1) {
            throw new \InvalidArgumentException('loginLimit must be >= 1');
        }
        if ($loginWindowSeconds < 1) {
            throw new \InvalidArgumentException('loginWindowSeconds must be >= 1');
        }
        if ($slots < 1) {
            throw new \InvalidArgumentException('slots must be >= 1');
        }
        if ($requestTimeoutSeconds <= 0) {
            throw new \InvalidArgumentException('requestTimeoutSeconds must be > 0');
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
            (int)($raw['login_limit'] ?? 1),
            (int)($raw['login_window_seconds'] ?? 60),
            (int)($raw['slots'] ?? 8),
            (int)($raw['handoff_runtime_seconds'] ?? 2700),
            (int)($raw['rotation_dwell_seconds'] ?? 300),
            isset($raw['pin']) ? (string)$raw['pin'] : null,
            (string)($raw['login_gate_key'] ?? 'credential'),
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

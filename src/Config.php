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

    /** Baseline fresh-mint budget: at most this many new authenticated
     *  sessions per {@see DEFAULT_MINT_WINDOW_S}. The Manager enforces it
     *  across rotations and restarts from its persisted mint window. */
    public const DEFAULT_MINT_LIMIT = 10;

    /** Baseline rolling window (seconds) for DEFAULT_MINT_LIMIT. */
    public const DEFAULT_MINT_WINDOW_S = 600.0;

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
        public readonly int $rotationDwellSeconds = 0,
        public readonly ?string $pin = null,
        public readonly ?string $catalogueUsername = null,
        public readonly ?string $cataloguePassword = null,
        public readonly int $mintLimit = self::DEFAULT_MINT_LIMIT,
        public readonly float $mintWindowSeconds = self::DEFAULT_MINT_WINDOW_S,
    ) {
        if ($paths === [] && (($catalogueUsername ?? '') === '' || ($cataloguePassword ?? '') === '')) {
            throw new \InvalidArgumentException(
                'at least one exit path is required (or catalogue credentials for catalogue candidates)'
            );
        }
        if ($requestTimeoutSeconds <= 0) {
            throw new \InvalidArgumentException('requestTimeoutSeconds must be > 0');
        }
        if ($mintLimit < 1) {
            throw new \InvalidArgumentException('mintLimit must be >= 1');
        }
        if ($mintWindowSeconds <= 0) {
            throw new \InvalidArgumentException('mintWindowSeconds must be > 0');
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
            (int)($raw['rotation_dwell_seconds'] ?? 0),
            isset($raw['pin']) ? (string)$raw['pin'] : null,
            isset($raw['catalogue_username']) ? (string)$raw['catalogue_username'] : null,
            isset($raw['catalogue_password']) ? (string)$raw['catalogue_password'] : null,
            (int)($raw['mint_limit'] ?? self::DEFAULT_MINT_LIMIT),
            (float)($raw['mint_window_seconds'] ?? self::DEFAULT_MINT_WINDOW_S),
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

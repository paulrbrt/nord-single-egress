<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * One exit path: a VPN/proxy endpoint plus the credential used to open it.
 *
 * The library never stores credentials itself — an instance is built from
 * whatever the caller already loaded (env, a file the caller owns, a secrets
 * manager). `label()` is for logs only and must never contain the password.
 *
 * `address` is the verified IPv4 of the exit, when the caller has one. It is
 * used verbatim to pin the connection (no lookup is done per request): the
 * hostname stays for SNI and certificate checks, the address decides where
 * the bytes go.
 */
final class ExitPath
{
    public function __construct(
        public readonly string $id,
        public readonly string $group,
        public readonly string $host,
        public readonly int $port,
        public readonly string $username,
        public readonly string $password,
        public readonly string $scheme = 'http',
        public readonly ?string $address = null,
    ) {
        if ($id === '') {
            throw new \InvalidArgumentException('exit id must not be empty');
        }
        if ($host === '' || $port <= 0 || $port > 65535) {
            throw new \InvalidArgumentException("exit {$id}: invalid host/port");
        }
        if ($address !== null
            && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new \InvalidArgumentException("exit {$id}: address must be an IPv4 address");
        }
        // VALIDATE THE SCHEME. An unknown scheme currently falls through to
        // CURLPROXY_HTTP, so a typo like "sock5h" sends the service
        // credentials to an HTTP proxy instead of failing loudly.
        $allowed = ['http', 'https', 'socks5', 'socks5h'];
        if (!in_array(strtolower($scheme), $allowed, true)) {
            throw new \InvalidArgumentException(sprintf(
                'exit %s: unsupported scheme "%s" (use %s)',
                $id,
                $scheme,
                implode(', ', $allowed)
            ));
        }
    }

    public function url(): string
    {
        return sprintf('%s://%s:%d', $this->scheme, $this->host, $this->port);
    }

    /** Log-safe identity: never includes the credential. */
    public function label(): string
    {
        return $this->group . '=' . $this->id;
    }

    /** @return array<string, mixed> log-safe shape */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'group' => $this->group,
            'host' => $this->host,
            'port' => $this->port,
            'address' => $this->address,
            'scheme' => $this->scheme,
        ];
    }
}

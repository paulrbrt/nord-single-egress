<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The fresh-mint budget is spent and the caller's deadline ends before the
 * next slot opens in the rolling window.
 *
 * This is not a transport failure on an exit: no request was sent anywhere.
 * The provider credential's session window is full (`mintLimit` fresh
 * authenticated sessions per `mintWindowSeconds`), and the library refuses to
 * open another session until the oldest one ages out.
 */
class MintLimitException extends EgressException
{
    public function __construct(
        string $message,
        public readonly int $mintLimit = 0,
        public readonly float $mintWindowSeconds = 0.0,
        public readonly float $retryAfterSeconds = 0.0,
    ) {
        parent::__construct($message);
    }
}

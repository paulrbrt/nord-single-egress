<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The socket to the egress process was lost.
 *
 * It carries ONE bit the caller needs: whether the request may have reached
 * the server. A failed CONNECT means nothing was sent (safe to retry); a lost
 * reply means the server may already have executed the request (a replay would
 * execute it twice). The Client uses this to refuse to replay non-idempotent
 * operations.
 */
class ConnectionLost extends EgressException
{
    public function __construct(
        string $message,
        private readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }

    /** True when the caller knows nothing was delivered and may retry. */
    public function mayRetry(): bool
    {
        return $this->retryable;
    }
}

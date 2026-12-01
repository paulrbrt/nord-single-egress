<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The local socket to the egress process died mid-call.
 *
 * Raised when a write fails, the peer closes, or the reply cannot be read as
 * an answer to this request: the caller never got a result, so retrying once
 * on a fresh connection is safe by construction. A server-reported error is
 * NOT this: that answer is the truth and is handed to the caller as it is.
 */
class ConnectionLost extends EgressException
{
}

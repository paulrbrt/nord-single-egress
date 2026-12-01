<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * Another server process already owns this socket path.
 *
 * A cron entry that launches `serve` every minute must exit quietly on this,
 * never unlink the live socket and orphan the running server.
 */
class AlreadyServed extends EgressException
{
}

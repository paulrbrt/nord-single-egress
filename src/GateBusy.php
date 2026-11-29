<?php

declare(strict_types=1);

namespace NordSingleEgress;

/** No login slot freed up inside the gate's wait budget. */
class GateBusy extends EgressException
{
}

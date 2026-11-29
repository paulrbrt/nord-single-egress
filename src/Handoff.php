<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The declared cost of moving the egress to a successor process.
 *
 * A handoff is not free: the successor must re-login each warm origin, one
 * login per window, so the lane is degraded for `warmupSeconds`. Writing that
 * down before the swap is what makes a recycle a known cost instead of a
 * mystery outage.
 */
final class Handoff
{
    /**
     * @param list<array{origin: string, exit: string}> $warm
     */
    public function __construct(
        public readonly array $warm,
        public readonly int $loginWindowSeconds,
    ) {
    }

    public function warmCount(): int
    {
        return count($this->warm);
    }

    public function warmupSeconds(): int
    {
        return $this->warmCount() * $this->loginWindowSeconds;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'warm_origins' => $this->warmCount(),
            'warmup_budget_s' => $this->warmupSeconds(),
            'warm' => $this->warm,
            'note' => 'the successor re-logins one warm origin per login window',
        ];
    }
}

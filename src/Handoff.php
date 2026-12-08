<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The declared cost of moving the egress to a successor process.
 *
 * A handoff is not free: the successor must re-login each warm origin, one
 * login per window, so the egress path is degraded for `warmupSeconds`. Writing that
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
        public readonly bool $parallel = false,
    ) {
    }

    public function warmCount(): int
    {
        return count($this->warm);
    }

    public function warmupSeconds(): int
    {
        // A CONCURRENCY-GATED account has no login rate to spend, so the
        // successor pays one connection round trip per tunnel instead of one
        // login window per tunnel (measured: 12 tunnels open in under a
        // second). It is NOT zero: the manager opens tunnels serially, so the
        // honest budget is ~1 s for the measured 12, and a rate-gated account
        // still pays one window per origin.
        if ($this->parallel) {
            return max(1, (int)ceil($this->warmCount() * 0.1));
        }
        return $this->warmCount() * $this->loginWindowSeconds;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'warm_origins' => $this->warmCount(),
            'warmup_budget_s' => $this->warmupSeconds(),
            'warm' => $this->warm,
            'note' => $this->parallel
                ? 'the successor opens its tunnels without a login window (concurrency-gated account)'
                : 'the successor re-logins one warm origin per login window',
        ];
    }
}

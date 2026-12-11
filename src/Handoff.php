<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * The declared cost of moving the egress to a successor process.
 *
 * A handoff destroys the one handle; the successor must re-login to warm
 * its own. Logins are spent at the account's rate (default 3 per 600 s
 * window), so the warm-up budget is paced batches of logins, never a
 * parallel burst. Writing that down before the swap is what makes a
 * recycle a known cost instead of a mystery outage.
 */
final class Handoff
{
    /**
     * @param list<array{origin: string, exit: string}> $warm
     */
    public function __construct(
        public readonly array $warm,
        public readonly int $loginWindowSeconds,
        public readonly int $loginLimit = 3,
    ) {
    }

    public function warmCount(): int
    {
        return count($this->warm);
    }

    public function warmupSeconds(): int
    {
        // Paced batches: `loginLimit` logins fit in one window. An account
        // with no rate gate (limit 0) pays one serial second per warm
        // handle instead — the successor opens them one at a time.
        if ($this->loginLimit < 1) {
            return max(1, $this->warmCount());
        }
        $batches = (int)ceil(max(1, $this->warmCount()) / $this->loginLimit);
        return $batches * $this->loginWindowSeconds;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'warm_origins' => $this->warmCount(),
            'warmup_budget_s' => $this->warmupSeconds(),
            'warm' => $this->warm,
            'note' => $this->loginLimit < 1
                ? 'the successor opens its handle without a login window (no rate gate configured)'
                : 'the successor re-logins at the account login rate (paced batches, no burst)',
        ];
    }
}

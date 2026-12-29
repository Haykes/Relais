<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * Limit database writes to one every three seconds per service, even when the queue is idle.
 */
final class ServiceHeartbeat implements Heartbeat
{
    private const INTERVAL_NS = 3_000_000_000;

    /** @var array<string, int|float> */
    private array $nextUpdate = [];

    public function __construct(private readonly HeartbeatStore $store)
    {
    }

    /**
     * Advance the deadline only after a successful write so a failed signal can be retried on
     * the next tick.
     *
     * @param 'publisher'|'worker' $service
     */
    public function tick(string $service): void
    {
        // Use a monotonic clock so wall-clock corrections cannot postpone the next heartbeat.
        $now = hrtime(true);
        if ($now < ($this->nextUpdate[$service] ?? 0)) {
            return;
        }

        $this->store->heartbeat($service);
        $this->nextUpdate[$service] = $now + self::INTERVAL_NS;
    }
}

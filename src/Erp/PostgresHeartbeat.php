<?php

declare(strict_types=1);

namespace App\Erp;

/** Keep one last-seen timestamp per service, even when the queue is empty. */
final readonly class PostgresHeartbeat implements HeartbeatStore
{
    public function __construct(private QueryExecutor $db)
    {
    }

    /**
     * Use database time so the dashboard and the emitting service compare timestamps from one
     * clock.
     */
    public function heartbeat(string $service): void
    {
        $this->db->query(<<<'SQL'
            INSERT INTO heartbeats (service, seen_at) VALUES (?, now())
            ON CONFLICT (service) DO UPDATE SET seen_at = now()
            SQL, [$service]);
    }
}

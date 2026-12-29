<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** A run can stop mid-phase. Preserve missing measurements as unknown until all checks pass. */
final readonly class RecoveryEvidence
{
    public ?int $purchases;
    public ?int $secondPurchases;

    /** @param array<array-key,mixed> $observations */
    public function __construct(private array $observations)
    {
        $this->purchases = $this->integer('purchases');
        $this->secondPurchases = $this->integer('secondPurchases');
    }

    /** Require process, broker and carrier evidence before comparing the purchase counts. */
    public function isComplete(): bool
    {
        return $this->workerReplaced() && $this->replayCommitted() && $this->callsConfirmed();
    }

    private function workerReplaced(): bool
    {
        $first = $this->integer('firstPid', minimum: 1);
        $next = $this->integer('restartPid', minimum: 1);

        return true === ($this->observations['crashConfirmed'] ?? null)
            && isset($first, $next) && $next !== $first;
    }

    private function replayCommitted(): bool
    {
        // Kafka commits the next offset to consume after each parcel.
        $offset = $this->integer('offset');

        return $offset !== null
            && $this->integer('replayedOffset') === $offset
            && $this->integer('committedOffset') === $offset + 1
            && $this->integer('finalOffset') === $offset + 2;
    }

    /** Expect the initial call and its retry for P-42, then one independent call for P-43. */
    private function callsConfirmed(): bool
    {
        return $this->integer('calls') === 2
            && $this->integer('secondCalls') === 1
            && $this->purchases !== null
            && $this->secondPurchases !== null;
    }

    /** Reject negative counts and require a strictly positive PID. */
    private function integer(string $field, int $minimum = 0): ?int
    {
        $value = $this->observations[$field] ?? null;

        return is_int($value) && $value >= $minimum ? $value : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Kafka;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/** Keep one delivery in flight. Committing a later offset would hide an earlier failure on restart. */
final class Consumer implements ReceiverInterface
{
    private ?Record $pending = null;

    public function __construct(private readonly RecordSubscription $subscription)
    {
    }

    /**
     * Poll once. An idle poll leaves the receiver free to ask again without acknowledging
     * anything.
     *
     * @phpstan-impure
     * @return list<Envelope>
     */
    public function get(): iterable
    {
        if ($this->pending !== null) {
            throw new \LogicException('Un message Kafka attend encore sa confirmation.');
        }

        $this->pending = $this->subscription->poll();

        return $this->pending === null ? [] : [new Envelope($this->pending)];
    }

    /**
     * Release the record only after the broker accepts the commit. A failed commit blocks the
     * next poll.
     */
    public function ack(Envelope $envelope): void
    {
        $this->subscription->commit($this->pendingRecord($envelope));
        $this->pending = null;
    }

    /**
     * Stop the worker with its offset unchanged. On restart Kafka can deliver the record again.
     */
    public function reject(Envelope $envelope): never
    {
        $this->pendingRecord($envelope);
        throw new \RuntimeException('Traitement interrompu sans confirmation Kafka.');
    }

    private function pendingRecord(Envelope $envelope): Record
    {
        // Messenger may wrap the same record again. A copy with identical bytes is still foreign.
        $record = $envelope->getMessage();
        if ($record !== $this->pending) {
            throw new \LogicException('Ce message ne correspond pas à la livraison en attente.');
        }

        return $record;
    }
}

<?php

declare(strict_types=1);

namespace App\BeforeAck;

use App\Kafka\GroupPosition;
use App\Kafka\Publisher;

/** Run consecutive workers against the same Kafka group and the same carrier. */
final class ExperimentProcesses implements ExperimentRuntime
{
    private readonly Publisher $publisher;
    private readonly GroupPosition $position;
    private readonly CarrierServer $carrier;
    private ?WorkerProcess $worker = null;

    public function __construct(
        private readonly string $topic,
        private readonly string $group,
        private readonly Variant $variant,
    ) {
        $this->carrier = new CarrierServer($topic);
        $this->publisher = new Publisher($topic);
        $this->position = new GroupPosition($topic, $group);
    }

    /** Start a single carrier for both workers so a replay can find the original label. */
    public function startCarrier(): void
    {
        $this->carrier->start();
    }

    /**
     * Use the parcel as the Kafka key. The carrier uses its own purchase key for deduplication.
     */
    public function publish(LabelPurchase $purchase): void
    {
        $this->publisher->publish($purchase->payload(), $purchase->parcel);
    }

    /** Reuse the group. A new group could replay the record even if the first worker had committed it. */
    public function startWorker(bool $interruptBeforeAck): int
    {
        $this->worker = new WorkerProcess($this->carrier, $this->topic, $this->group, $this->variant, $interruptBeforeAck);

        return $this->worker->pid;
    }

    /** Wait for proof from the current worker and verify it refers to the requested purchase. */
    public function await(string $step, LabelPurchase $purchase): DeliveryProof
    {
        return $this->currentWorker()->await($step, $purchase);
    }

    /** Kill only the worker. The broker and carrier must survive the simulated failure. */
    public function interrupt(): void
    {
        $this->currentWorker()->interrupt();
    }

    /** Check the replacement process exit status after its final commit. */
    public function finishedNormally(): bool
    {
        return $this->currentWorker()->finishedNormally();
    }

    /** Ask the broker for the next offset this group would read on restart. */
    public function committed(): ?int
    {
        // Observe the broker without joining the group or triggering a rebalance.
        return $this->position->committed();
    }

    /**
     * Read the carrier ledger independently of the worker that reported the purchase.
     *
     * @return array{calls:int,purchases:int}
     */
    public function totals(string $parcel): array
    {
        return $this->carrier->totals($parcel);
    }

    /** Stop the HTTP client before the server. Attempt Kafka cleanup even if either process fails to stop. */
    public function close(): void
    {
        try {
            $this->worker?->close();
        } finally {
            try {
                $this->carrier->close();
            } finally {
                $this->publisher->close();
                $this->position->close();
            }
        }
    }

    private function currentWorker(): ExperimentWorker
    {
        return $this->worker ?? throw new \LogicException('Aucun processus de test actif.');
    }
}

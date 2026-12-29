<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** The runtime exposes observations. The experiment decides whether they prove recovery. */
interface ExperimentRuntime extends ExperimentWorker, CarrierAudit
{
    /** Start the carrier and its audit ledger before either worker can receive a purchase. */
    public function startCarrier(): void;

    /** Use the parcel reference as the Kafka key for the purchase. */
    public function publish(LabelPurchase $purchase): void;

    /** Return the new PID. Only the first worker should pause between the purchase and the commit. */
    public function startWorker(bool $interruptBeforeAck): int;

    /** Return the next offset for the group, or null until its first commit. */
    public function committed(): ?int;

    /** Release the resources acquired so far, including after partial startup. */
    public function close(): void;
}

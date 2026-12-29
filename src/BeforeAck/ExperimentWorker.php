<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Operations on the current worker, whether it is the original process or its replacement. */
interface ExperimentWorker
{
    /** Wait for the requested step and verify its purchase before returning the observed offset. */
    public function await(string $step, LabelPurchase $purchase): DeliveryProof;

    /** Return only after confirming that the process was killed before it could resume. */
    public function interrupt(): void;

    /** Wait for the replacement to exit and check its exit status. */
    public function finishedNormally(): bool;
}

<?php

declare(strict_types=1);

namespace App\Erp;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Apply a delivery and record its outcome before Messenger acknowledges the Kafka record.
 */
final class Pipeline
{
    public function __construct(
        private readonly DeliveryRegistry $registry,
        private readonly ProductWriter $erp,
    ) {
    }

    /**
     * A normal return allows acknowledgement, including when the registry has scheduled a retry.
     * Registry failures must propagate to the worker.
     */
    public function consume(ProductImported $message, int $offset): void
    {
        $this->registry->consume(
            $message,
            $offset,
            fn (int $attempt): DeliveryState => $this->apply($message, $attempt),
        );
    }

    /**
     * Translate the ERP outcome into a local state. Transport failures and unrecognized
     * responses both consume one attempt.
     */
    private function apply(ProductImported $message, int $attempt): DeliveryState
    {
        try {
            // A lost response can hide a successful write. A duplicate therefore confirms the
            // original delivery.
            return match ($this->erp->write($message->deliveryId, $message->product)) {
                WriteResult::Applied, WriteResult::Duplicate => DeliveryState::Done,
                WriteResult::Obsolete => DeliveryState::Obsolete,
            };
        } catch (ExceptionInterface|\UnexpectedValueException) {
            return DeliveryState::afterFailure($attempt);
        }
    }
}

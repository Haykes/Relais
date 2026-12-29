<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Erp\DeliveryMismatch;
use App\Erp\Pipeline;
use App\Erp\ProductImported;
use App\Kafka\Record;
use App\Messenger\Quarantine;
use App\Messenger\RejectedRecord;
use App\Messenger\RejectionReason;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Apply a registered delivery or quarantine the original Kafka record if its contents disagree. */
#[AsMessageHandler(fromTransport: 'catalogue')]
final readonly class ProductImportedHandler
{
    public function __construct(private Pipeline $pipeline, private Quarantine $quarantine)
    {
    }

    /**
     * Quarantine permanent mismatches. Registry or quarantine failures leave the offset pending.
     * The pipeline schedules ERP retries separately.
     */
    public function __invoke(ProductImported $message, Record $record): void
    {
        try {
            $this->pipeline->consume($message, $record->offset);
        } catch (DeliveryMismatch) {
            // The pipeline has rolled back its registry lock. A failure during this separate write
            // must still prevent the commit.
            $this->quarantine->store(new RejectedRecord($record, RejectionReason::RegistryMismatch));
        }
    }
}

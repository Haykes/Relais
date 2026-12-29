<?php

declare(strict_types=1);

namespace App\Erp;

use Symfony\Component\Messenger\MessageBusInterface;

/** Hand one reserved product to Messenger without contacting the ERP. */
final class DeliveryPublisher
{
    public function __construct(
        private readonly DeliveryOutbox $outbox,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * Hold the reservation while publishing. A transport exception reaches the command after the
     * outbox transaction rolls back.
     */
    public function publishOne(): bool
    {
        return $this->outbox->publishOne(function (ProductImported $message): void {
            $this->bus->dispatch($message);
        });
    }
}

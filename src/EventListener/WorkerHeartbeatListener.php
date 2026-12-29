<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Erp\Heartbeat;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/** Track a live catalogue worker even when there are no products to consume. */
#[AsEventListener]
final readonly class WorkerHeartbeatListener
{
    public function __construct(private Heartbeat $heartbeat)
    {
    }

    /**
     * Ignore the experimental workers so a BeforeAck run cannot make the catalogue look healthy.
     */
    public function __invoke(WorkerRunningEvent $event): void
    {
        $transports = $event->getWorker()->getMetadata()->getTransportNames();
        if (in_array('catalogue', $transports, true)) {
            $this->heartbeat->tick('worker');
        }
    }
}

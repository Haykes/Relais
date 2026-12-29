<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Erp\ProductImported;
use App\Messenger\KafkaRecordStamp;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\AbstractWorkerMessageEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

/**
 * Trace handler progress. A handled event can mean a scheduled ERP retry and precedes the
 * Kafka commit.
 */
final class CatalogueMessageListener
{
    /** Log only ProductImported messages carrying a local Kafka record stamp. */
    #[AsEventListener(event: WorkerMessageReceivedEvent::class)]
    #[AsEventListener(event: WorkerMessageHandledEvent::class)]
    #[AsEventListener(event: WorkerMessageFailedEvent::class)]
    public function __invoke(AbstractWorkerMessageEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $message = $envelope->getMessage();
        $stamp = $envelope->last(KafkaRecordStamp::class);
        if (!$message instanceof ProductImported || !$stamp instanceof KafkaRecordStamp) {
            return;
        }

        $this->logDelivery($message, $stamp, $this->stage($event));
    }

    private function logDelivery(ProductImported $message, KafkaRecordStamp $stamp, string $stage): void
    {
        // Correlate a replay by delivery ID and offset without logging the product itself.
        error_log(json_encode([
            'event' => 'catalogue.' . $stage,
            'delivery' => $message->deliveryId,
            ...$stamp->record->position(),
        ], JSON_THROW_ON_ERROR));
    }

    /** Keep the log vocabulary stable across Symfony event class names. */
    private function stage(AbstractWorkerMessageEvent $event): string
    {
        return match (true) {
            $event instanceof WorkerMessageReceivedEvent => 'received',
            $event instanceof WorkerMessageHandledEvent => 'handled',
            $event instanceof WorkerMessageFailedEvent => 'failed',
            default => throw new \LogicException('Événement Messenger inconnu.'),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Erp\ProductImported;
use App\Kafka\RecordPublisher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/** Adapt Messenger to the catalogue topic while preserving the existing JSON contract. */
final readonly class KafkaTransport implements TransportInterface
{
    public function __construct(
        private RecordPublisher $publisher,
        private ReceiverInterface $consumer,
    ) {
    }

    /** Use the product reference as the Kafka key on the first send and on retries. */
    public function send(Envelope $envelope): Envelope
    {
        $message = $envelope->getMessage();
        if (!$message instanceof ProductImported) {
            throw new \LogicException('Message incompatible avec le catalogue.');
        }
        $this->publisher->publish($message->payload(), $message->key());

        return $envelope;
    }

    /**
     * Decode lazily so the receiver controls how many deliveries can be in flight.
     *
     * @return iterable<Envelope>
     */
    public function get(): iterable
    {
        foreach ($this->consumer->get() as $incoming) {
            yield CatalogueDecoder::fromEnvelope($incoming);
        }
    }

    /** A product and a quarantined record both acknowledge the original delivery. */
    public function ack(Envelope $envelope): void
    {
        $this->consumer->ack(KafkaRecordStamp::originalEnvelope($envelope));
    }

    /** Let the receiver interrupt consumption at the failed offset. */
    public function reject(Envelope $envelope): void
    {
        $this->consumer->reject(KafkaRecordStamp::originalEnvelope($envelope));
    }
}

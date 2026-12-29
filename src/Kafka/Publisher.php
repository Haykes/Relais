<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\Message;
use RdKafka\Producer;

/** Send one record at a time so a single delivery report can be matched to the current call. */
final class Publisher implements RecordPublisher
{
    private const FLUSH_TIMEOUT_MS = 12_000;

    private ?Producer $producer = null;

    /** Null until the callback reports an outcome for this send. */
    private ?int $deliveryCode = null;

    public function __construct(
        private readonly string $topic,
        private readonly ProducerFactory $clients = new ClientFactory(),
    ) {
        $this->clients->validateName($topic);
    }

    /**
     * Encode before connecting. For each attempt clear the previous result and wait for
     * confirmation before the caller can update the outbox.
     *
     * @param array<string, mixed> $payload
     */
    public function publish(array $payload, string $key): void
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $producer = $this->producer ??= $this->clients->producer($this->onDelivery(...));
        $this->deliveryCode = null;

        try {
            // All local topics have a single partition. BeforeAck observes that same partition.
            $producer->newTopic($this->topic)->produce(0, 0, $body, $key);
            $this->confirmDelivery($producer->flush(self::FLUSH_TIMEOUT_MS));
        } catch (\Throwable $error) {
            // A timeout leaves the queue in an unknown state.
            $this->close();
            throw $error;
        }
    }

    /**
     * An empty queue can also mean the send failed. Require both a successful flush and a
     * successful delivery report.
     */
    private function confirmDelivery(int $flushCode): void
    {
        $code = $flushCode === RD_KAFKA_RESP_ERR_NO_ERROR ? $this->deliveryCode : $flushCode;
        if ($code !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            $reason = $code === null ? 'Aucun accusé de livraison.' : rd_kafka_err2str($code);
            throw new \RuntimeException('Publication Kafka non confirmée. ' . $reason);
        }
    }

    /** Only the active client can confirm this attempt. */
    private function onDelivery(Producer $producer, Message $message): void
    {
        // A discarded producer may still call back while its replacement is flushing.
        if ($producer === $this->producer) {
            $this->deliveryCode = $message->err;
        }
    }

    /** Drop the client so the next call opens an independent producer session. */
    public function close(): void
    {
        $this->producer = null;
    }
}

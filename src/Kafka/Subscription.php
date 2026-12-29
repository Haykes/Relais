<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\KafkaConsumer;

/** Join the group on the first poll and keep that subscription across idle polls. */
final class Subscription implements RecordSubscription
{
    private const POLL_TIMEOUT_MS = 1_000;

    private ?KafkaConsumer $consumer = null;

    private readonly ConsumerGroup $group;

    public function __construct(string $topic, string $group, ConsumerFactory $clients = new ClientFactory())
    {
        $this->group = new ConsumerGroup($topic, $group, $clients);
    }

    /**
     * Distinguish a quiet partition from an error that requires the worker to stop.
     *
     * @phpstan-impure
     */
    public function poll(): ?Record
    {
        $this->consumer ??= $this->group->subscriber();
        $message = $this->consumer->consume(self::POLL_TIMEOUT_MS);

        // On a fresh installation the worker can poll before the first send creates the topic.
        return match ($message->err) {
            RD_KAFKA_RESP_ERR__TIMED_OUT,
            RD_KAFKA_RESP_ERR__PARTITION_EOF,
            RD_KAFKA_RESP_ERR_UNKNOWN_TOPIC_OR_PART => null,
            RD_KAFKA_RESP_ERR_NO_ERROR => Record::fromMessage($message, $this->group->topic),
            default => throw new \RuntimeException($message->errstr() ?? 'Réception Kafka impossible.'),
        };
    }

    /**
     * Commit the processed record explicitly, independent of any offsets prefetched by the
     * client.
     */
    public function commit(Record $record): void
    {
        if ($record->topic !== $this->group->topic || $this->consumer === null) {
            throw new \LogicException('Message étranger à ce consommateur.');
        }

        $this->consumer->commit([$record->nextPosition()]);
    }
}

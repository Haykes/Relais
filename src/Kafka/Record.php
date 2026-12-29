<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\Message;
use RdKafka\TopicPartition;

/**
 * Keep the original bytes next to their broker coordinates. The quarantine handler needs both
 * even if decoding fails.
 */
final readonly class Record
{
    public function __construct(
        public ?string $value,
        public string $topic,
        public int $partition,
        public int $offset,
        public ?string $key,
    ) {
        if (min($partition, $offset) < 0) {
            throw new \UnexpectedValueException('Position Kafka négative.');
        }
    }

    /** Check the subscription before handing any bytes to a domain handler. */
    public static function fromMessage(Message $message, string $topic): self
    {
        if ($message->topic_name !== $topic) {
            throw new \UnexpectedValueException('Coordonnées Kafka incompatibles avec l’abonnement.');
        }

        return new self($message->payload, $topic, $message->partition, $message->offset, $message->key);
    }

    /** Kafka resumes at the committed offset. Acknowledging record 7 therefore stores 8. */
    public function nextPosition(): TopicPartition
    {
        return new TopicPartition($this->topic, $this->partition, $this->offset + 1);
    }

    /**
     * Expose only the coordinates needed to correlate worker logs across restarts.
     *
     * @return array{topic:string,partition:int,offset:int}
     */
    public function position(): array
    {
        return ['topic' => $this->topic, 'partition' => $this->partition, 'offset' => $this->offset];
    }

    /**
     * Both consumers expect named fields. A Kafka tombstone has no meaning in these workflows
     * and must never become a product deletion.
     *
     * @return array<mixed>
     */
    public function payload(): array
    {
        $payload = json_decode($this->value ?? '', true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || array_is_list($payload)) {
            throw new \UnexpectedValueException('Objet JSON Kafka attendu.');
        }

        return $payload;
    }
}

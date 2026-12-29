<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\KafkaConsumer;

/** Both clients use the same group ID. Only the subscriber can receive records. */
final readonly class ConsumerGroup
{
    public function __construct(
        public string $topic,
        private string $name,
        private ConsumerFactory $clients,
    ) {
        $clients->validateName($topic);
        $clients->validateName($name);
    }

    /** Read committed positions without triggering a partition rebalance. */
    public function observer(): KafkaConsumer
    {
        return $this->clients->consumer($this->name);
    }

    /** Expose the client to the worker only after it has subscribed successfully. */
    public function subscriber(): KafkaConsumer
    {
        $consumer = $this->clients->consumer($this->name);
        $consumer->subscribe([$this->topic]);

        return $consumer;
    }
}

<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\KafkaConsumer;

/** The subscription and the offset observer can each open their own group client. */
interface ConsumerFactory
{
    /** Reject invalid topic and group names before a lazy subscription can reach Kafka. */
    public function validateName(string $name): void;

    /**
     * Create a group client without subscribing, so observers can query offsets without taking a
     * partition.
     */
    public function consumer(string $group): KafkaConsumer;
}

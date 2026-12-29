<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;

/** Watch partition zero from outside the worker group during a BeforeAck run. */
final class GroupPosition
{
    private ?KafkaConsumer $observer = null;
    private readonly ConsumerGroup $group;
    private readonly TopicPartition $target;

    public function __construct(string $topic, string $group, ConsumerFactory $clients = new ClientFactory())
    {
        $this->group = new ConsumerGroup($topic, $group, $clients);
        $this->target = new TopicPartition($topic, 0);
    }

    /**
     * Query the broker directly. A read failure invalidates the experiment, while null means no
     * offset was committed.
     */
    public function committed(): ?int
    {
        $this->observer ??= $this->group->observer();
        $positions = $this->observer->getCommittedOffsets([$this->target], 5_000);

        return (new CommittedOffset($positions))->forPartition($this->target);
    }

    /** Release the observer so a later run starts with a fresh client. */
    public function close(): void
    {
        $this->observer = null;
    }
}

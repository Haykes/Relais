<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\TopicPartition;

/** Treat a broker reply as evidence only if it answers the exact partition query. */
final readonly class CommittedOffset
{
    // librdkafka calls this RD_KAFKA_OFFSET_INVALID. php-rdkafka 6 does not expose it.
    private const OFFSET_NOT_COMMITTED = -1001;

    private TopicPartition $position;

    /**
     * An empty or failed reply says nothing about whether a previous commit succeeded.
     *
     * @param array<mixed> $positions
     */
    public function __construct(array $positions)
    {
        $position = $positions[0] ?? null;
        if (count($positions) !== 1 || !$position instanceof TopicPartition || $position->getErr() !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            throw new \RuntimeException('Position du groupe inconnue.');
        }
        $this->position = $position;
    }

    /** Return null for a group with no commits. Zero is a valid starting offset. */
    public function forPartition(TopicPartition $target): ?int
    {
        if ($this->position->getTopic() !== $target->getTopic() || $this->position->getPartition() !== $target->getPartition()) {
            throw new \RuntimeException('La position ne correspond pas à la partition observée.');
        }

        $offset = $this->position->getOffset();

        return match (true) {
            $offset === self::OFFSET_NOT_COMMITTED => null,
            $offset < 0 => throw new \RuntimeException('Position Kafka invalide.'),
            default => $offset,
        };
    }
}

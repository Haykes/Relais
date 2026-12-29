<?php

declare(strict_types=1);

namespace App\Tests;

use App\Kafka\Record;

/** Serialize test messages like the producer without opening a broker connection. */
final class RecordFixture
{
    /** @param array<mixed> $payload */
    public static function fromPayload(array $payload, string $topic, int $partition, int $offset, string $key): Record
    {
        return new Record(json_encode($payload, JSON_THROW_ON_ERROR), $topic, $partition, $offset, $key);
    }
}

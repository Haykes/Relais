<?php

declare(strict_types=1);

namespace App\BeforeAck;

use App\Kafka\Record;

/** A delivery attributed to one worker after matching the topic, partition, key and purchase. */
final readonly class DeliveryProof
{
    public const string FRAME_PREFIX = 'BA ';

    private function __construct(public int $pid, public int $offset)
    {
    }

    /** Write a tagged, newline-terminated JSON frame so the supervisor can ignore partial lines. */
    public static function frame(string $step, Record $record): string
    {
        return self::FRAME_PREFIX . $step . ' ' . json_encode([
            'pid' => getmypid(),
            ...$record->position(),
            'key' => $record->key,
            'payload' => $record->payload(),
        ], JSON_THROW_ON_ERROR) . PHP_EOL;
    }

    /**
     * Read the JSON portion of a complete frame. Offset zero is a valid first delivery.
     * Check the entire purchase because two operations can refer to the same parcel.
     */
    public static function decode(string $line, string $topic, int $pid, LabelPurchase $expected): self
    {
        $fields = ReportFields::decode($line);
        if ($pid < 1) {
            throw new \UnexpectedValueException('Preuve du worker illisible.');
        }

        // The topic separates concurrent variants. The PID separates the original worker from its replacement.
        $fields->assertMatches([
            'pid' => $pid,
            'topic' => $topic,
            'partition' => 0,
            'key' => $expected->parcel,
            'payload' => $expected->payload(),
        ]);

        return new self($pid, $fields->nonNegativeInteger('offset'));
    }
}

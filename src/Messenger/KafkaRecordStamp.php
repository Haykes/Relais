<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Kafka\Record;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Keep the consumed record local to this worker. Forwarding a message must never forward its
 * right to commit an offset.
 */
final readonly class KafkaRecordStamp implements NonSendableStampInterface
{
    public function __construct(public Record $record)
    {
    }

    /**
     * Recover the exact record object even when Messenger has replaced the envelope during
     * handling.
     */
    public static function originalEnvelope(Envelope $envelope): Envelope
    {
        $stamp = $envelope->last(self::class);
        if (!$stamp instanceof self) {
            throw new \LogicException('Coordonnées Kafka manquantes.');
        }

        return new Envelope($stamp->record);
    }
}

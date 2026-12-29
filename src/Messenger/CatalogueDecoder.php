<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Erp\ProductImported;
use App\Kafka\Record;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;

/** Route malformed input to quarantine. Infrastructure failures still interrupt delivery. */
final class CatalogueDecoder
{
    /**
     * Keep the original record on both paths for the eventual commit. Only the product handler
     * needs a separate record argument to report a delivery mismatch.
     */
    public static function fromEnvelope(Envelope $incoming): Envelope
    {
        $record = $incoming->getMessage();
        if (!$record instanceof Record) {
            throw new \UnexpectedValueException('Enregistrement Kafka attendu.');
        }

        $message = self::decode($record);
        $stamps = [new KafkaRecordStamp($record)];
        if ($message instanceof ProductImported) {
            $stamps[] = new HandlerArgumentsStamp([$record]);
        }

        return new Envelope($message, $stamps);
    }

    /** Validate the Kafka key against the product as well as checking the JSON body. */
    public static function decode(Record $record): ProductImported|RejectedRecord
    {
        try {
            return ProductImported::fromPayload($record->payload(), $record->key ?? '');
        } catch (\JsonException|\UnexpectedValueException) {
            return new RejectedRecord($record, RejectionReason::InvalidJson);
        } catch (\InvalidArgumentException) {
            return new RejectedRecord($record, RejectionReason::InvalidProduct);
        }
    }
}

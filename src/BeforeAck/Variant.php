<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** The control reproduces a duplicate charge. The fixed worker should buy one label per parcel. */
enum Variant: string
{
    case Legacy = 'legacy';
    case Fixed = 'fixed';

    /**
     * Use the same label in the console and saved report. The report reader checks it against
     * the variant ID.
     */
    public function label(): string
    {
        return match ($this) {
            self::Legacy => 'Ancienne version',
            self::Fixed => 'Version corrigée',
        };
    }

    /**
     * Use the same Kafka coordinates at launch and when checking a report against its run ID.
     *
     * @return array{id:string,label:string,topic:string,group:string,partition:int}
     */
    public function identity(string $runId): array
    {
        $topic = "beforeack-$runId-$this->value";

        return [
            'id' => $this->value,
            'label' => $this->label(),
            'topic' => $topic,
            'group' => "$topic-workers",
            'partition' => 0,
        ];
    }

    /** A fresh key per call allows duplicate charges. A business key survives worker replacement. */
    public function requestKey(LabelPurchase $purchase): string
    {
        return match ($this) {
            self::Legacy => bin2hex(random_bytes(16)),
            self::Fixed => $purchase->businessKey(),
        };
    }
}

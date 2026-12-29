<?php

declare(strict_types=1);

namespace App\BeforeAck;

use App\Kafka\Record;

/** Messenger handler for label purchases on the isolated experiment bus. */
final readonly class BuyLabel
{
    public function __construct(private Carrier $carrier, private Variant $variant)
    {
    }

    /** Both workers submit the same payload. Only the strategy for choosing the request key changes. */
    public function __invoke(Record $message): int
    {
        $purchase = LabelPurchase::fromArray($message->payload());
        $purchase->assertKey($message->key);

        return $this->carrier->buy($purchase, $this->variant->requestKey($purchase));
    }
}

<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** The label provider used by the worker. Replaying a purchase must return the original label. */
interface Carrier
{
    /** Return the confirmed label number. A key reused for a different purchase must fail. */
    public function buy(LabelPurchase $purchase, string $key): int;
}

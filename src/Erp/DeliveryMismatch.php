<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * A missing or mismatched delivery is permanent. A database outage can be retried.
 */
final class DeliveryMismatch extends \UnexpectedValueException
{
}

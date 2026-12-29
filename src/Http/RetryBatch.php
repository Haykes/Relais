<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\Validator\Constraints as Assert;

/** Identify the existing batch to retry. Its contents come from the delivery registry. */
final readonly class RetryBatch
{
    public function __construct(
        #[Assert\Positive(message: 'Numéro de lot incorrect.')]
        public int $batch
    ) {
    }
}

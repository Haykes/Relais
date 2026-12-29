<?php

declare(strict_types=1);

namespace App\Erp;

/** Outcomes the ERP can confirm for a versioned product write. */
enum WriteResult: string
{
    case Applied = 'applied';
    case Duplicate = 'duplicate';
    case Obsolete = 'obsolete';

    /**
     * Reject missing or unknown results so an ambiguous acknowledgement cannot complete a
     * delivery.
     *
     * @param array<mixed> $response
     */
    public static function fromResponse(array $response): self
    {
        $result = $response['result'] ?? null;

        return self::tryFrom(is_string($result) ? $result : '')
            ?? throw new \UnexpectedValueException('Réponse ERP non reconnue.');
    }
}

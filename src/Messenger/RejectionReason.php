<?php

declare(strict_types=1);

namespace App\Messenger;

/** Persist stable reason codes independently of exception text. */
enum RejectionReason: string
{
    case InvalidJson = 'invalid_json';
    case InvalidProduct = 'invalid_product';
    case RegistryMismatch = 'registry_mismatch';

    /** Translate a stored reason only when presenting it to the operator. */
    public function label(): string
    {
        return match ($this) {
            self::InvalidJson => 'Objet JSON illisible ou absent',
            self::InvalidProduct => 'Produit ou clé Kafka invalide',
            self::RegistryMismatch => 'Livraison absente ou contenu différent du registre',
        };
    }
}

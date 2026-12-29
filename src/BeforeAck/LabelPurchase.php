<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** The business identity of a label purchase survives Kafka redelivery. */
final readonly class LabelPurchase
{
    public function __construct(public string $order, public string $parcel, public string $operation)
    {
        foreach ($this->payload() as $part) {
            if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $part)) {
                throw new \InvalidArgumentException('Référence de commande, colis ou opération incorrecte.');
            }
        }
    }

    /** Check Kafka routing before the handler can charge the carrier. */
    public function assertKey(?string $key): void
    {
        if ($key !== $this->parcel) {
            throw new \UnexpectedValueException('Le colis ne correspond pas à la clé Kafka.');
        }
    }

    /**
     * Reject extra fields so the request key covers the entire purchase.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['order', 'parcel', 'operation'] as $name) {
            if (!is_string($data[$name] ?? null)) {
                throw new \InvalidArgumentException('Champ manquant pour cet achat.');
            }
        }
        if (count($data) !== 3) {
            throw new \InvalidArgumentException('Champ inattendu pour cet achat.');
        }

        return new self($data['order'], $data['parcel'], $data['operation']);
    }

    /**
     * Use a stable field order for the HTTP body and the byte comparison in the ledger.
     *
     * @return array{order: string, parcel: string, operation: string}
     */
    public function payload(): array
    {
        return ['order' => $this->order, 'parcel' => $this->parcel, 'operation' => $this->operation];
    }

    /** The constructor rules out slashes in every component, so the boundaries are unambiguous. */
    public function businessKey(): string
    {
        return $this->order . '/' . $this->parcel . '/' . $this->operation;
    }
}

<?php

declare(strict_types=1);

namespace App\Erp;

/** A delivery keeps its ID and product across retries. The ID doubles as the ERP version. */
final readonly class ProductImported
{
    public function __construct(public int $deliveryId, public Product $product)
    {
        if ($this->deliveryId < 1) {
            throw new \InvalidArgumentException('Identifiant de livraison incorrect.');
        }
    }

    /**
     * Decode the delivery and check the Kafka key before dispatch. Compare SKUs as strings so
     * leading zeroes remain significant.
     *
     * @param array<mixed> $payload
     */
    public static function fromPayload(array $payload, string $key): self
    {
        if (!is_int($payload['id'] ?? null) || !is_array($payload['product'] ?? null)) {
            throw new \InvalidArgumentException('Message produit incomplet.');
        }

        $message = new self($payload['id'], ProductFactory::fromArray($payload['product']));
        if ($key !== $message->key()) {
            throw new \InvalidArgumentException('Clé du message incompatible avec la référence.');
        }

        return $message;
    }

    /** Publish the exact SKU as the Kafka key so the consumer can verify it against the payload. */
    public function key(): string
    {
        return $this->product->sku;
    }

    /**
     * Check every product field against the locked registry row. A matching delivery ID alone
     * cannot establish that the message belongs to this product.
     */
    public function assertMatches(Product $stored): void
    {
        if ($stored->toArray() !== $this->product->toArray()) {
            throw new DeliveryMismatch('Message incompatible avec le registre.');
        }
    }

    /**
     * Keep the original message shape so older Kafka records can still be replayed.
     *
     * @return array{id:int, product:array<string, int|string>}
     */
    public function payload(): array
    {
        return ['id' => $this->deliveryId, 'product' => $this->product->toArray()];
    }
}

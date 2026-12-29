<?php

declare(strict_types=1);

namespace App\Erp;

use InvalidArgumentException;

/**
 * Normalize grid cells and stored values into the same product so a Kafka replay can be checked
 * against its PostgreSQL row.
 */
final class ProductFactory
{
    /**
     * Rebuild a stored product and verify the SKU against the separate registry column before
     * publishing or comparing it.
     */
    public static function fromJson(string $json, string $sku): Product
    {
        try {
            $row = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($row)) {
                throw new \UnexpectedValueException('Enregistrement produit illisible.');
            }
            $product = self::fromArray($row);
        } catch (\JsonException|InvalidArgumentException $error) {
            // A corrupt stored row must surface as a storage error, even if a cell fails
            // validation.
            throw new \UnexpectedValueException('Produit enregistré invalide.', previous: $error);
        }

        if ($product->sku !== $sku) {
            throw new \UnexpectedValueException('Référence incohérente dans le registre des produits.');
        }

        return $product;
    }

    /**
     * Normalize the SKU and parse stock and price before enforcing the product's domain rules.
     *
     * @param array<mixed> $row
     */
    public static function fromArray(array $row): Product
    {
        $fields = new ProductFields($row);

        return new Product(
            sku: strtoupper($fields->text('sku')),
            name: $fields->text('name'),
            category: $fields->text('category'),
            price: $fields->price(),
            stock: $fields->stock(),
        );
    }
}

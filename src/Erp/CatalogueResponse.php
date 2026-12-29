<?php

declare(strict_types=1);

namespace App\Erp;

/** A comparison needs one unambiguous ERP value per SKU. */
final readonly class CatalogueResponse
{
    public function __construct(private string $json)
    {
    }

    /**
     * Reject the entire response if a row is invalid or two rows normalize to the same SKU.
     *
     * @return array<array-key, CatalogueEntry>
     */
    public function bySku(): array
    {
        $indexed = [];
        foreach ($this->rows() as $row) {
            $entry = CatalogueEntry::fromResponse($row);
            $sku = $entry->product->sku;
            if (isset($indexed[$sku])) {
                throw new \UnexpectedValueException('Référence ERP en double.');
            }
            $indexed[$sku] = $entry;
        }

        return $indexed;
    }

    /**
     * Decode a top-level JSON list. Wrap syntax errors so callers can handle an invalid document
     * like any other unusable ERP response.
     *
     * @return array<array-key, mixed>
     */
    private function rows(): array
    {
        // Preserve JSON objects so an empty object cannot pass for an empty list.
        try {
            $rows = json_decode($this->json, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \UnexpectedValueException('Réponse ERP illisible.', previous: $error);
        }

        return is_array($rows) ? $rows : throw new \UnexpectedValueException('Liste des produits ERP illisible.');
    }
}

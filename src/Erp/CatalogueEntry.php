<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * An ERP product and the last delivery it accepted. Manual stock changes leave that version
 * intact.
 */
final readonly class CatalogueEntry
{
    public function __construct(public Product $product, public int $version)
    {
        if ($this->version < 1) {
            throw new \InvalidArgumentException('Version de produit ERP invalide.');
        }
    }

    /**
     * Expose the ERP version alongside the fields the operator can compare.
     *
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return $this->product->toArray() + ['version' => $this->version];
    }

    /** Validate one object from the ERP catalogue, including its delivery version. */
    public static function fromResponse(mixed $row): self
    {
        if (!$row instanceof \stdClass || !is_int($row->version ?? null)) {
            throw new \UnexpectedValueException('Version de produit ERP invalide.');
        }

        try {
            return new self(ProductFactory::fromArray(get_object_vars($row)), $row->version);
        } catch (\InvalidArgumentException $error) {
            // A malformed ERP row is a service error. Editing the upload would not fix it.
            throw new \UnexpectedValueException('Données produit ERP invalides.', previous: $error);
        }
    }
}

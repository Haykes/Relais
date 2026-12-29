<?php

declare(strict_types=1);

namespace App\Erp;

use InvalidArgumentException;

/** Pair each selected product with the preview at the same position in the grid. */
final readonly class BatchSelection
{
    /** @var non-empty-list<Product> */
    public array $products;

    /** @var list<Preview>|null */
    public ?array $basis;

    /**
     * Read each product and its optional preview together so failures refer to the first invalid
     * row. Row numbers follow the submitted selection, which may be a subset of the original
     * worksheet.
     *
     * @param array<mixed> $data
     */
    public function __construct(array $data)
    {
        $input = new BatchRows($data);
        $products = [];
        // Keep null distinct from a list of observations when the client omits the preview.
        $previews = null;

        // Report the first invalid row, even when its preview fails before a later product does.
        foreach ($input->rows as $index => $row) {
            try {
                $products[] = ProductFactory::fromArray($this->fields($row));
                if ($input->basis !== null) {
                    $previews[] = Preview::fromRow($this->fields($input->basis[$index]));
                }
            } catch (InvalidArgumentException $error) {
                $number = $index + 1;
                throw new InvalidArgumentException("Ligne $number — " . $error->getMessage(), previous: $error);
            }
        }

        $this->products = $products;
        $this->basis = $previews;
    }

    /** @return array<mixed> */
    private function fields(mixed $row): array
    {
        // Direct PHP callers pass arrays. The JSON decoder preserves objects.
        return match (true) {
            is_array($row) => $row,
            $row instanceof \stdClass => get_object_vars($row),
            default => throw new InvalidArgumentException('Objet attendu pour le produit ou son aperçu.'),
        };
    }
}

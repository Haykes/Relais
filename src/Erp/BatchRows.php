<?php

declare(strict_types=1);

namespace App\Erp;

use InvalidArgumentException;

/** Check the size and shape of both lists before parsing any cells. */
final readonly class BatchRows
{
    /** @var non-empty-list<mixed> */
    public array $rows;

    /** @var list<mixed>|null */
    public ?array $basis;

    /** @param array<mixed> $data */
    public function __construct(array $data)
    {
        $rows = self::requireList($data['rows'] ?? null, 'Liste de produits attendue.');
        ImportBatch::assertSize($rows);
        $this->rows = $rows;
        $this->basis = $this->readBasis($data);
    }

    /**
     * Only an omitted basis allows an import without a preview. Reject an explicit null or a
     * misaligned list so malformed requests cannot bypass version checks.
     *
     * @param array<mixed> $data
     * @return list<mixed>|null
     */
    private function readBasis(array $data): ?array
    {
        if (!array_key_exists('basis', $data)) {
            return null;
        }

        $basis = self::requireList($data['basis'], 'Aperçu incorrect.');
        if (count($basis) !== count($this->rows)) {
            throw new InvalidArgumentException('Aperçu incorrect.');
        }

        return $basis;
    }

    /** @return list<mixed> */
    private static function requireList(mixed $value, string $error): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException($error);
        }

        return $value;
    }
}

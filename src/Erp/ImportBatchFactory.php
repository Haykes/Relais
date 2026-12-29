<?php

declare(strict_types=1);

namespace App\Erp;

use InvalidArgumentException;

/** Build the batch in the order the operator confirmed in the editor. */
final class ImportBatchFactory
{
    /**
     * Validate request metadata before mapping product rows and their optional previews.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ImportBatch
    {
        $key = $data['key'] ?? null;
        $name = $data['filename'] ?? '';
        if (!is_string($key) || !is_string($name)) {
            throw new InvalidArgumentException('Clé ou nom du fichier incorrect.');
        }

        $selection = new BatchSelection($data);

        return new ImportBatch(
            key: $key,
            filename: self::filename($name),
            products: $selection->products,
            basis: $selection->basis,
        );
    }

    /** Cap history labels at 220 characters. A filename of "0" is valid. */
    private static function filename(string $name): string
    {
        $filename = trim(str_replace("\0", '', $name));

        return $filename === '' ? 'Sans titre' : mb_substr($filename, 0, 220);
    }
}

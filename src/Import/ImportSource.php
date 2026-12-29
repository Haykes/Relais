<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** Pair the temporary path with the format declared by the uploaded filename. */
final readonly class ImportSource
{
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;

    /** @var 'csv'|'xls'|'xlsx' */
    public string $extension;

    /**
     * Validate the format declared by the filename against the file signature before invoking a
     * reader. PHP gives the temporary file a name unrelated to the original extension.
     */
    public function __construct(public string $path, string $originalName)
    {
        $this->extension = self::extensionOf($originalName);
        $this->checkSize();
        if ($this->detectFormat() !== $this->extension) {
            throw new InvalidArgumentException('Le contenu du fichier ne correspond pas à son extension.');
        }
    }

    /** @return 'csv'|'xls'|'xlsx' */
    private static function extensionOf(string $originalName): string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, ['csv', 'xlsx', 'xls'], true)) {
            throw new InvalidArgumentException('Format non reconnu. Utilisez un fichier CSV, XLSX ou XLS.');
        }

        return $extension;
    }

    /** Check the size on disk before reading even the first bytes of the upload. */
    private function checkSize(): void
    {
        $size = is_file($this->path) && is_readable($this->path) ? filesize($this->path) : false;
        if (!$size) {
            throw new InvalidArgumentException('Fichier vide ou inaccessible.');
        }
        if ($size > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException('Le fichier dépasse la limite de 5 Mio.');
        }
    }

    /** @return 'csv'|'xls'|'xlsx' */
    private function detectFormat(): string
    {
        // XLS uses an OLE container. A ZIP signature only makes a file an XLSX candidate.
        // XlsxInspector checks the workbook structure before the spreadsheet reader runs.
        $prefix = (string) file_get_contents($this->path, false, null, 0, 8);

        return match (true) {
            $prefix === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" => 'xls',
            str_starts_with($prefix, "PK\x03\x04") => 'xlsx',
            default => 'csv',
        };
    }
}

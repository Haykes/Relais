<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** Track the text budget of one import or export, including its header row. */
final class TableLimits
{
    public const MAX_ROWS = 3_000;
    public const MAX_COLUMNS = 60;
    public const MAX_CELL_CHARS = 32_767;

    // XML permits tabs, line feeds and carriage returns among the ASCII control characters.
    private const INVALID_XML_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u';

    private const MAX_TEXT_BYTES = 8 * 1024 * 1024;
    private int $remainingBytes = self::MAX_TEXT_BYTES;

    /** Check the width of each imported row before padding any gaps. */
    public static function checkColumnCount(int $columns): void
    {
        if ($columns > self::MAX_COLUMNS) {
            throw new InvalidArgumentException('La feuille dépasse la limite de 60 colonnes.');
        }
    }

    /**
     * Validate a full row as XML-safe text and deduct its UTF-8 size from this sheet.
     *
     * @param list<mixed> $values
     * @phpstan-assert list<string> $values
     */
    public function accept(array $values): void
    {
        foreach ($values as $value) {
            $bytes = self::cellBytes($value);
            $this->checkAvailableBytes($bytes);
            $this->remainingBytes -= $bytes;
        }
    }

    /** @phpstan-assert string $value */
    private static function cellBytes(mixed $value): int
    {
        // With /u, preg_match returns false for invalid UTF-8 and 1 for a forbidden character.
        if (!is_string($value) || preg_match(self::INVALID_XML_CHARACTERS, $value) !== 0) {
            throw new InvalidArgumentException('Une cellule contient du texte invalide ou un caractère de contrôle.');
        }

        // Excel counts characters per cell. The sheet budget counts bytes.
        self::checkCellLength(mb_strlen($value, 'UTF-8'));

        return strlen($value);
    }

    /**
     * Only the change in size matters here. The budget already accounts for the
     * original headings, but extra columns and duplicate names can add text.
     *
     * @param list<string> $original
     * @param list<string> $normalized
     */
    public function checkTitleGrowth(array $original, array $normalized): void
    {
        $before = array_sum(array_map(strlen(...), $original));
        $after = array_sum(array_map(strlen(...), $normalized));
        $this->checkAvailableBytes($after - $before);
    }

    private function checkAvailableBytes(int $bytes): void
    {
        if ($bytes > $this->remainingBytes) {
            throw new InvalidArgumentException('Le contenu décompressé de la feuille dépasse 8 Mio de texte.');
        }
    }

    /** The XLSX inspector applies this limit to rich text before joining its fragments. */
    public static function checkCellLength(int $characters): void
    {
        if ($characters > self::MAX_CELL_CHARS) {
            throw new InvalidArgumentException('Une cellule dépasse la limite Excel de 32 767 caractères.');
        }
    }
}

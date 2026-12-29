<?php

declare(strict_types=1);

namespace App\Import;

/** Track the names already taken in one grid, ignoring case. */
final class ColumnNames
{
    /** @var array<array-key, true> */
    private array $used = [];

    /** @param list<string> $reserved */
    public function __construct(array $reserved = [])
    {
        foreach ($reserved as $title) {
            $this->reserve(trim($title));
        }
    }

    /** Reserve the first available name, including any suffix needed to distinguish it. */
    public function unique(string $base): string
    {
        $name = $base;
        // A user may have entered “Nom (2)” literally, so check each candidate.
        for ($n = 2; isset($this->used[mb_strtolower($name, 'UTF-8')]); ++$n) {
            $name = self::numbered($base, $n);
        }
        $this->reserve($name);

        return $name;
    }

    private function reserve(string $name): void
    {
        $this->used[mb_strtolower($name, 'UTF-8')] = true;
    }

    private static function numbered(string $title, int $number): string
    {
        // Trim the base by Unicode characters so the ASCII suffix still fits in one Excel cell.
        $suffix = " ($number)";
        $room = TableLimits::MAX_CELL_CHARS - strlen($suffix);

        return mb_substr($title, 0, $room, 'UTF-8') . $suffix;
    }
}

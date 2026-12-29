<?php

declare(strict_types=1);

namespace App\Import;

/** Read a local file whose signature has already been checked by FileTable. */
interface TableReader
{
    /** Read one zero-based sheet into the editor. CSV supports only index zero. */
    public function read(string $path, int $sheet): ImportedTable;
}

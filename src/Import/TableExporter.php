<?php

declare(strict_types=1);

namespace App\Import;

/** Output adapter for one validated grid. */
interface TableExporter
{
    /**
     * Write the complete document to the supplied stream. FileTable owns and closes it.
     *
     * @param resource $stream
     */
    public function write(ExportRequest $request, $stream): void;
}

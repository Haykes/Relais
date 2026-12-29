<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** Track the parts of one workbook, including images and sheets outside the selection. */
final class XlsxManifest
{
    private const MAX_ENTRIES = 512;
    private const MAX_BYTES = 24 * 1024 * 1024;

    private int $remaining = self::MAX_BYTES;
    /** @var array<array-key, true> */
    private array $seen = [];

    public function __construct(int $count)
    {
        if ($count > self::MAX_ENTRIES) {
            throw new InvalidArgumentException('Ce classeur contient trop de composants. Exportez la feuille utile en CSV.');
        }
    }

    /** Account for a part before reading it, including parts the editor will ignore. */
    public function register(XlsxPart $part): void
    {
        // The compressed file size tells us little about the cost of loading its contents.
        $this->remaining -= $part->size;
        if ($this->remaining < 0) {
            throw new InvalidArgumentException('Le classeur décompressé dépasse 24 Mio. Exportez la feuille utile en CSV.');
        }
        $this->registerName($part->name);
    }

    private function registerName(string $name): void
    {
        // Reject ambiguous paths so the inspector and reader refer to the same part.
        if (isset($this->seen[$name]) || preg_match('~^/|:|(?:^|/)(?:vbaproject\.bin|externallinks/|\.\./)~', $name)) {
            throw new InvalidArgumentException('Classeur avec macro, référence externe ou chemin non autorisé.');
        }
        $this->seen[$name] = true;
    }

    /** A ZIP signature alone cannot distinguish an XLSX workbook from another archive. */
    public function checkWorkbook(): void
    {
        if (!isset($this->seen['[content_types].xml'], $this->seen['_rels/.rels'], $this->seen['xl/workbook.xml'])) {
            throw new InvalidArgumentException('Ce fichier ZIP ne contient pas de classeur XLSX.');
        }
    }
}

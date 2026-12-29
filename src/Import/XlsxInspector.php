<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;
use ZipArchive;

/** Check the workbook archive before PhpSpreadsheet can load its contents. */
final readonly class XlsxInspector
{
    public function __construct(private XlsxXmlInspector $xmlInspector = new XlsxXmlInspector())
    {
    }

    /** Check declared sizes before reading each part, then verify the workbook is present. */
    public function check(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new InvalidArgumentException('Classeur XLSX invalide, chiffré ou endommagé.');
        }
        try {
            // The selected sheet may refer to strings or relationships in other parts.
            // Check every entry, including parts outside the requested worksheet.
            $manifest = new XlsxManifest($zip->numFiles);
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $part = new XlsxPart($zip, $i);
                $manifest->register($part);
                $this->inspectContents($part);
            }
            $manifest->checkWorkbook();
        } finally {
            $zip->close();
        }
    }

    private function inspectContents(XlsxPart $part): void
    {
        // Images count towards the archive size but need never be loaded into memory.
        if (!$part->isXml()) {
            return;
        }

        $xml = $part->readXml();
        if ($part->containsCellsOrRelations()) {
            $this->xmlInspector->check($xml);
        }
    }
}

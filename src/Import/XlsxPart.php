<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;
use ZipArchive;

/** Read a workbook part by ZIP index, even when entries have conflicting names. */
final readonly class XlsxPart
{
    private const MAX_XML_MARKERS = 1_200_000;

    public string $name;
    public int $size;

    /** Reject invalid or encrypted entries using metadata alone, before decompression. */
    public function __construct(private ZipArchive $zip, private int $index)
    {
        $entry = $zip->statIndex($index);
        if (!$entry || $entry['encryption_method'] || $entry['size'] < 0) {
            throw new InvalidArgumentException('Composant XLSX invalide ou chiffré.');
        }

        // Expose duplicate names even when the case or directory separators differ.
        $this->name = strtolower(str_replace('\\', '/', $entry['name']));
        $this->size = $entry['size'];
    }

    /** Both worksheet data and relationship files are subject to the XML size checks. */
    public function isXml(): bool
    {
        return str_ends_with($this->name, '.xml') || str_ends_with($this->name, '.rels');
    }

    /** Select parts requiring a second pass for text lengths or external references. */
    public function containsCellsOrRelations(): bool
    {
        return str_ends_with($this->name, '.rels')
            || $this->name === 'xl/sharedstrings.xml'
            || str_starts_with($this->name, 'xl/worksheets/');
    }

    /** Enforce both the declared byte count and a limit on the number of XML markers. */
    public function readXml(): string
    {
        // Read one extra byte to catch understated sizes without inflating the entire entry.
        // A limit of zero would read the whole stream.
        $xml = $this->zip->getFromIndex($this->index, $this->size + 1);
        $this->checkXmlSize($xml);

        return $xml;
    }

    /** @phpstan-assert string $xml */
    private function checkXmlSize(string|false $xml): void
    {
        if ($xml === false || strlen($xml) !== $this->size || substr_count($xml, '<') > self::MAX_XML_MARKERS) {
            throw new InvalidArgumentException('Composant Excel invalide ou trop complexe.');
        }
    }
}

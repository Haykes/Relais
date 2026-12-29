<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use InvalidArgumentException;
use XMLReader;

/** Parse one XML part locally and restore the libxml error mode before reading another. */
final readonly class XlsxXmlReader
{
    /**
     * Each yield exposes the same moving cursor. Inspect the element before advancing.
     * Consume the full sequence to catch errors near the end of the document.
     *
     * @return Generator<int, XMLReader>
     */
    public function elements(string $xml): Generator
    {
        $previous = libxml_use_internal_errors(true);
        $reader = null;
        try {
            libxml_clear_errors();
            $reader = XMLReader::fromString($xml, flags: LIBXML_NONET);
            yield from $this->readElements($reader);
            $this->checkParsing();
        } finally {
            $reader?->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    // XMLReader returns false on both EOF and parse failure. Check the error log
    // to distinguish a complete sheet from a truncated one.
    private function checkParsing(): void
    {
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new InvalidArgumentException('Le classeur contient des données XML illisibles.');
            }
        }
    }

    /** @return Generator<int, XMLReader> */
    private function readElements(XMLReader $reader): Generator
    {
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw new InvalidArgumentException('Déclaration XML interdite dans le classeur.');
            }
            if ($reader->nodeType === XMLReader::ELEMENT) {
                yield $reader;
            }
        }
    }
}

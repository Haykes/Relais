<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;
use XMLReader;

/** Check cell lengths and relationships as the XML cursor advances. */
final readonly class XlsxXmlInspector
{
    public function __construct(private XlsxXmlReader $xmlReader = new XlsxXmlReader())
    {
    }

    /** Inspect one part at a time. Text runs never continue into a different ZIP entry. */
    public function check(string $xml): void
    {
        $length = 0;
        foreach ($this->xmlReader->elements($xml) as $reader) {
            if ($reader->localName === 'Relationship') {
                $this->inspectRelation($reader);
                continue;
            }
            $length = $this->cellLength($reader, $length);
        }
    }

    /**
     * “si” starts a shared string and “c” starts a cell. Reset the running length
     * at either boundary so all text runs within one value share the limit.
     */
    private function cellLength(XMLReader $reader, int $length): int
    {
        return match ($reader->localName) {
            'si', 'c' => 0,
            't', 'v' => $this->addTextLength($length, $reader->readString()),
            default => $length,
        };
    }

    /** Count rich text runs before PhpSpreadsheet has a chance to truncate them. */
    private function addTextLength(int $length, string $text): int
    {
        $length += mb_strlen($text, 'UTF-8');
        TableLimits::checkCellLength($length);

        return $length;
    }

    /**
     * A label can have a hyperlink that the data reader ignores. Reject external
     * resources the workbook would have to load.
     */
    private function inspectRelation(XMLReader $reader): void
    {
        if (str_ends_with((string) $reader->getAttribute('Type'), '/hyperlink')) {
            return;
        }

        // A URL or network path can appear even when TargetMode is missing.
        $mode = trim((string) $reader->getAttribute('TargetMode'));
        $target = trim(str_replace('\\', '/', (string) $reader->getAttribute('Target')));

        if (strcasecmp($mode, 'External') === 0 || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $target)) {
            throw new InvalidArgumentException('Le classeur fait appel à une ressource externe.');
        }
    }
}

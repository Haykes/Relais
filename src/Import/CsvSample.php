<?php

declare(strict_types=1);

namespace App\Import;

/** Count candidate delimiters in a single pass over up to 24 nonblank records. */
final readonly class CsvSample
{
    public const SEPARATORS = [';', ',', "\t", '|'];
    private const SAMPLE_SIZE = 24;

    /** @var list<array<string, int>> */
    private array $records;

    public function __construct(string $text)
    {
        $cursor = new CsvCursor($text, implode('', self::SEPARATORS));
        $records = [];
        // Skip blank lines but keep tabs. They may separate fields.
        while (count($records) < self::SAMPLE_SIZE) {
            $cursor->skip(" \r\n");
            if ($cursor->current() === '') {
                break;
            }
            $records[] = $this->record($cursor);
        }
        $this->records = $records;
    }

    /**
     * Prefer rows matching the header width. Use column count only to break ties.
     * A delimiter missing from the header scores zero.
     */
    public function score(string $separator): int
    {
        $counts = array_column($this->records, $separator);
        if (empty($counts[0])) {
            return 0;
        }

        $regularRows = array_count_values($counts)[$counts[0]];

        return 100 * $regularRows + min(TableLimits::MAX_COLUMNS, $counts[0]);
    }

    /** @return array<string, int> */
    private function record(CsvCursor $cursor): array
    {
        $counts = array_fill_keys(self::SEPARATORS, 0);
        // Neither EOF nor a line ending is a candidate delimiter.
        while (isset($counts[$separator = $cursor->nextSeparator()])) {
            ++$counts[$separator];
        }

        return $counts;
    }
}

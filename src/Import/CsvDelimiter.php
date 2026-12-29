<?php

declare(strict_types=1);

namespace App\Import;

/** Choose a delimiter from an Excel directive, a quoted heading or a sample of records. */
final readonly class CsvDelimiter
{
    /**
     * Honour an Excel delimiter directive before falling back to the sampled records.
     *
     * @return array{string, string} CSV body and delimiter.
     */
    public function resolve(string $text): array
    {
        // A quoted directive must close on the same line. Without that check,
        // the start of a multiline heading could be mistaken for a directive.
        $pattern = '/\A(?<quote>"?)sep=(?<delimiter>[;,\t|])\k<quote>(?:\r\n|\r|\n)/i';
        if (preg_match($pattern, $text, $directive)) {
            return [substr($text, strlen($directive[0])), $directive['delimiter']];
        }

        // A delimiter immediately after the first quoted heading is unambiguous.
        // Doubled quotes belong to the heading.
        if (preg_match('/\A"(?:[^"]++|"")*+" *([;,\t|])/', $text, $title)) {
            return [$text, $title[1]];
        }

        $sample = new CsvSample($text);
        // A stable sort preserves the candidate order on ties. In particular,
        // semicolons win over commas in prices such as 12,50.
        $scores = array_combine(CsvSample::SEPARATORS, array_map($sample->score(...), CsvSample::SEPARATORS));
        arsort($scores);

        return [$text, array_key_first($scores)];
    }
}

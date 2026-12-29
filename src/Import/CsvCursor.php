<?php

declare(strict_types=1);

namespace App\Import;

/** Keep sampling and parsing in step when quoted CSV fields span several lines. */
final class CsvCursor
{
    private int $position = 0;
    private readonly string $stops;

    public function __construct(private readonly string $text, string $delimiters)
    {
        // All supported separators are ASCII, so byte offsets are safe here.
        $this->stops = $delimiters . "\r\n";
    }

    /** An empty string marks EOF, even immediately after a trailing delimiter. */
    public function current(): string
    {
        return $this->text[$this->position] ?? '';
    }

    /** After a closing quote, only a delimiter, a line ending or EOF is legal. */
    public function atBoundary(): bool
    {
        // str_contains also accepts the empty string, our EOF marker.
        return str_contains($this->stops, $this->current());
    }

    /** Skip only the bytes the caller allows here. A tab may be a delimiter. */
    public function skip(string $characters): void
    {
        $this->position += strspn($this->text, $characters, $this->position);
    }

    /** Consume a delimiter or line ending. CRLF ends a single record. */
    public function separator(): ?string
    {
        $separator = $this->current();
        if ($separator === '') {
            return null;
        }
        $this->position += substr($this->text, $this->position, 2) === "\r\n" ? 2 : 1;

        return $separator;
    }

    /** Read up to the next boundary, leaving its separator for the caller. */
    public function plain(): string
    {
        $start = $this->position;
        $this->skipPlain();

        return $this->slice($start);
    }

    /** Only an opening quote starts a quoted field. The inch mark in Screen 15" is literal. */
    public function nextSeparator(): ?string
    {
        if ($this->current() === '"') {
            $this->skipQuoted();
        }
        $this->skipPlain();

        return $this->separator();
    }

    private function skipPlain(): void
    {
        $this->position += strcspn($this->text, $this->stops, $this->position);
    }

    /**
     * Start on the opening quote. Locate the closing quote before decoding
     * escaped quotes, as a field can span lines and contain delimiters.
     * Return null when the field reaches EOF without a closing quote.
     */
    public function quoted(): ?string
    {
        $start = $this->position + 1;
        if (!$this->skipQuoted()) {
            return null;
        }

        return str_replace('""', '"', $this->slice($start, 1));
    }

    /** Copy the field up to the cursor, omitting the closing quote when present. */
    private function slice(int $start, int $exclude = 0): string
    {
        return substr($this->text, $start, $this->position - $start - $exclude);
    }

    /** The sampler only needs the end position. Avoid copying large fields. */
    private function skipQuoted(): bool
    {
        do {
            $end = strpos($this->text, '"', $this->position + 1);
            if ($end === false) {
                $this->position = strlen($this->text);

                return false;
            }
            $this->position = $end + 1;
            // Two consecutive quotes stand for a literal quote.
        } while ($this->current() === '"');

        return true;
    }
}

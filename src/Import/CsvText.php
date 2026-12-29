<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** Decode the upload to UTF-8 before looking for a directive or a heading. */
final readonly class CsvText
{
    // Test UTF-32LE first. Its byte order mark starts with the UTF-16LE marker.
    private const MARKERS = [
        "\x00\x00\xFE\xFF" => 'UTF-32BE',
        "\xFF\xFE\x00\x00" => 'UTF-32LE',
        "\xEF\xBB\xBF" => 'UTF-8',
        "\xFF\xFE" => 'UTF-16LE',
        "\xFE\xFF" => 'UTF-16BE',
    ];

    public string $text;
    private string $encoding;

    public function __construct(string $bytes)
    {
        [$content, $this->encoding] = self::detectEncoding($bytes);
        $this->text = $this->decode($content);

        // Check for NUL only after decoding. Zero bytes are common in UTF-16 and UTF-32.
        if (str_contains($this->text, "\0")) {
            throw new InvalidArgumentException('Données binaires détectées. Vérifiez le format du CSV.');
        }
    }

    /** @return array{string, string} Content without the byte order mark and the source encoding. */
    private static function detectEncoding(string $bytes): array
    {
        foreach (self::MARKERS as $marker => $encoding) {
            if (str_starts_with($bytes, $marker)) {
                return [substr($bytes, strlen($marker)), $encoding];
            }
        }

        // Legacy Windows exports often lack a byte order mark.
        return [$bytes, mb_check_encoding($bytes, 'UTF-8') ? 'UTF-8' : 'Windows-1252'];
    }

    /**
     * Tell the editor when the original file needed an encoding conversion.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->encoding === 'UTF-8' ? [] : [sprintf('Encodage %s converti en UTF-8.', $this->encoding)];
    }

    /** Reject malformed sequences before conversion can replace them. */
    private function decode(string $bytes): string
    {
        if (!mb_check_encoding($bytes, $this->encoding)) {
            throw new InvalidArgumentException('Encodage CSV invalide. Enregistrez le fichier en UTF-8.');
        }
        if ($this->encoding === 'UTF-8') {
            return $bytes;
        }

        $text = mb_convert_encoding($bytes, 'UTF-8', $this->encoding);
        if ($text === false) {
            throw new InvalidArgumentException('Conversion du fichier CSV impossible.');
        }

        return $text;
    }
}

<?php

declare(strict_types=1);

namespace App\BeforeAck;

use DateTimeImmutable;
use UnexpectedValueException;

/**
 * Read typed evidence from a worker or a saved report. Missing counts must stay distinct from
 * zero.
 */
final readonly class ReportFields
{
    /** @param array<array-key,mixed> $values */
    public function __construct(public array $values)
    {
    }

    /** Read a JSON record shared by the worker and report protocols. */
    public static function decode(string $json): self
    {
        return self::record(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }

    private function field(string $name): mixed
    {
        // Success requires an explicit null error. A missing field is a malformed report.
        if (!array_key_exists($name, $this->values)) {
            throw new UnexpectedValueException("Champ « $name » absent du rapport.");
        }

        return $this->values[$name];
    }

    /** Reject blank fields and retain the original value for exact comparisons. */
    public function text(string $name): string
    {
        $value = $this->field($name);
        if (!is_string($value) || trim($value) === '') {
            throw new UnexpectedValueException("Texte « $name » vide ou invalide.");
        }

        return $value;
    }

    /**
     * Compare required fields strictly while allowing additional observations in the record.
     *
     * @param array<string,mixed> $expected
     */
    public function assertMatches(array $expected): void
    {
        foreach ($expected as $name => $value) {
            if ($this->field($name) !== $value) {
                throw new UnexpectedValueException("Le champ « $name » ne correspond pas à cet essai.");
            }
        }
    }

    /** Accept zero for both offsets and durations. Reject numeric strings and missing values. */
    public function nonNegativeInteger(string $name): int
    {
        $value = $this->field($name);
        if (!is_int($value) || $value < 0) {
            throw new UnexpectedValueException("Mesure « $name » invalide.");
        }

        return $value;
    }

    /** Require second precision and the UTC offset used by the report writer. */
    public function timestamp(string $name): DateTimeImmutable
    {
        $value = $this->text($name);
        $date = self::parseTimestamp($value);
        // PHP can normalize 31 February into March. Round-trip the value to catch invalid dates.
        if ($date === false || $date->format(DATE_ATOM) !== $value) {
            throw new UnexpectedValueException("Date « $name » invalide.");
        }

        return $date;
    }

    /** Normalize parser exceptions to the same error type as the other report fields. */
    private static function parseTimestamp(string $value): DateTimeImmutable|false
    {
        try {
            return DateTimeImmutable::createFromFormat(DATE_ATOM, $value);
        } catch (\ValueError $error) {
            // A NUL byte raises ValueError instead of returning false.
            throw new UnexpectedValueException('Date illisible.', previous: $error);
        }
    }

    /**
     * Preserve the order of the variants and their timeline entries.
     *
     * @return list<self>
     */
    public function records(string $name): array
    {
        $rows = $this->field($name);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new UnexpectedValueException("Liste « $name » invalide.");
        }

        return array_map(self::record(...), $rows);
    }

    private static function record(mixed $row): self
    {
        if (!is_array($row)) {
            throw new UnexpectedValueException('Entrée illisible dans le rapport.');
        }

        return new self($row);
    }
}

<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Preserve JSON types at the HTTP boundary. The product reference "001" is text even when the
 * stock count is numeric.
 */
final readonly class JsonBody
{
    /** @param array<mixed> $values */
    public function __construct(public array $values)
    {
    }

    /** Convert only the outer object to a field map and reject a top-level array. */
    public static function fromRequest(Request $request): self
    {
        // Keep nested objects intact so {"0": "value"} cannot pass as a list of rows or columns.
        $object = json_decode($request->getContent(), false, 32, JSON_THROW_ON_ERROR);
        if (!$object instanceof \stdClass) {
            throw new \InvalidArgumentException('Objet JSON attendu.');
        }

        return new self(get_object_vars($object));
    }

    /** Keep leading zeroes intact and leave product rules to the DTO validator. */
    public function reference(): string
    {
        $sku = $this->values['sku'] ?? null;
        if (!is_string($sku)) {
            throw new \InvalidArgumentException('Référence requise.');
        }

        return $sku;
    }

    /** Reject numeric strings and fractions before PHP can coerce them into an integer. */
    public function integer(string $field): int
    {
        $value = $this->values[$field] ?? null;
        if (!is_int($value)) {
            throw new \InvalidArgumentException("Le champ « $field » doit contenir un entier.");
        }

        return $value;
    }

    /**
     * An omitted field is optional. A supplied field must contain an integer, even when its
     * value is zero.
     */
    public function optionalInteger(string $field): ?int
    {
        return array_key_exists($field, $this->values) ? $this->integer($field) : null;
    }
}

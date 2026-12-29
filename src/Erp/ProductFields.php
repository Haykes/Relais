<?php

declare(strict_types=1);

namespace App\Erp;

use InvalidArgumentException;

/** Parse one product row from the import grid, a stored delivery or the ERP. */
final readonly class ProductFields
{
    // Check thousands groups before removing spaces. Accepting "1 2" would silently turn it into
    // 12.
    private const PRICE_PATTERN = <<<'REGEX'
        ~^
            (?<whole>
                [0-9]{1,8}
                | [0-9]{1,3} [ ] [0-9]{3}
                | [0-9]{1,2} [ ] [0-9]{3} [ ] [0-9]{3}
            )
            (?: [,.] (?<fraction> [0-9]{1,2}) )?
            (?: [ ]? € )?
        $~xD
        REGEX;

    /** @param array<mixed> $row */
    public function __construct(private array $row)
    {
    }

    /** Accept up to eight digits with no sign, fraction or thousands separator. */
    public function stock(): int
    {
        $stock = $this->text('stock');
        if (!preg_match('/^\d{1,8}$/D', $stock)) {
            throw new InvalidArgumentException('Le stock doit être entier et positif ou nul.');
        }

        return (int) $stock;
    }

    /**
     * Read a text cell or an integer from a stored row. Reject invalid UTF-8 even for optional
     * labels.
     */
    public function text(string $key): string
    {
        $value = $this->row[$key] ?? null;
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('Donnée manquante ou non textuelle.');
        }

        // A pasted cell may include a byte order mark at either edge. Keep internal spaces,
        // which carry meaning in both labels and prices.
        return preg_replace('/^[\s\x{feff}]+|[\s\x{feff}]+$/u', '', (string) $value)
            ?? throw new InvalidArgumentException('Encodage de cellule invalide.');
    }

    /**
     * Convert a French or decimal-point price to the two-place decimal format used in delivery
     * records.
     */
    public function price(): string
    {
        // French Excel exports use both regular and narrow non-breaking spaces.
        $value = str_replace(["\u{00a0}", "\u{202f}"], ' ', $this->text('price'));
        if (!preg_match(self::PRICE_PATTERN, $value, $parts)) {
            throw new InvalidArgumentException('Prix HT invalide. Vérifiez les espaces et les décimales.');
        }

        // Once grouping is valid, pad the fraction as text to avoid floating-point rounding.
        $euros = (int) str_replace(' ', '', $parts['whole']);

        return $euros . '.' . str_pad($parts['fraction'] ?? '', 2, '0');
    }
}

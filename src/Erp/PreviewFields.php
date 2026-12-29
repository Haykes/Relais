<?php

declare(strict_types=1);

namespace App\Erp;

use InvalidArgumentException;

/**
 * Preserve the distinction between an omitted field and an explicit null in older previews.
 */
final readonly class PreviewFields
{
    /** @param array<mixed> $row */
    public function __construct(private array $row)
    {
    }

    /** Read the local delivery version. A new SKU has no previous delivery. */
    public function version(): ?int
    {
        return $this->positiveVersion('version');
    }

    /**
     * Require an explicit stock field. Zero is a known quantity and null represents a missing
     * value.
     */
    public function stock(): ?int
    {
        return $this->required('stock');
    }

    /** Both the local registry and the ERP number versions from one. */
    private function positiveVersion(string $field): ?int
    {
        $version = $this->required($field);
        if ($version !== null && $version < 1) {
            throw new InvalidArgumentException('Version de l’aperçu incorrecte.');
        }

        return $version;
    }

    /**
     * Accept null as a recorded absence. A missing key would silently discard a concurrency
     * check.
     */
    private function required(string $field): ?int
    {
        if (!array_key_exists($field, $this->row)) {
            throw new InvalidArgumentException('Aperçu incomplet. Vérifiez le tableau avant l’envoi.');
        }
        $value = $this->row[$field];
        if ($value !== null && !is_int($value)) {
            throw new InvalidArgumentException('Entier ou valeur nulle attendu dans l’aperçu.');
        }

        return $value;
    }

    /**
     * Older clients omit the ERP version. When supplied, it must agree with stock about whether
     * the ERP product exists.
     */
    public function erpVersion(?int $stock): ?int
    {
        if (!array_key_exists('erpVersion', $this->row)) {
            return null;
        }

        $version = $this->positiveVersion('erpVersion');
        if (isset($version) !== isset($stock)) {
            throw new InvalidArgumentException('Le stock et la version ERP de l’aperçu sont incohérents.');
        }

        return $version;
    }
}

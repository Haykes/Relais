<?php

declare(strict_types=1);

namespace App\Erp;

use PDO;

/** SQLite storage for the demo ERP. Each SKU's delivery version can only increase. */
final readonly class LocalCatalogue
{
    public function __construct(private PDO $db)
    {
        $db->exec('PRAGMA busy_timeout = 4000');
        $db->exec('CREATE TABLE IF NOT EXISTS items (sku TEXT PRIMARY KEY, version INTEGER NOT NULL, data TEXT NOT NULL)');
    }

    /**
     * Use the delivery ID as the ERP version. A retry of the current version is a duplicate,
     * while an older version has already been superseded.
     */
    public function apply(Product $product, int $version): WriteResult
    {
        return match (true) {
            $version < 1 => throw new \InvalidArgumentException('Version incorrecte.'),
            $this->writeIfNewer($product, $version) => WriteResult::Applied,
            $this->versionOf($product->sku) === $version => WriteResult::Duplicate,
            default => WriteResult::Obsolete,
        };
    }

    /**
     * Compare and write in the same SQLite statement. Replaying a delivery after a manual stock
     * correction must preserve the corrected quantity.
     */
    private function writeIfNewer(Product $product, int $version): bool
    {
        $upsert = $this->db->prepare(<<<'SQL'
            INSERT INTO items (sku, version, data) VALUES (?, ?, ?)
            ON CONFLICT (sku) DO UPDATE
            SET data = excluded.data, version = excluded.version
            WHERE excluded.version > items.version
            SQL);
        $upsert->execute([$product->sku, $version, json_encode($product->toArray(), JSON_THROW_ON_ERROR)]);

        return $upsert->rowCount() > 0;
    }

    /**
     * After a skipped upsert, the row exists and its version can only stay the same or increase.
     */
    private function versionOf(string $sku): int
    {
        $current = $this->db->prepare('SELECT version FROM items WHERE sku = ?');
        $current->execute([$sku]);

        return (int) $current->fetchColumn();
    }

    /**
     * Leave the delivery version unchanged. Clients that supply the previous stock also guard
     * against intervening manual edits.
     */
    public function changeStock(StockChange $change): void
    {
        // Check and update in one statement so two editors working on the same version cannot
        // both replace the same observed quantity.
        $update = $this->db->prepare(<<<'SQL'
            UPDATE items
            SET data = json_set(data, '$.stock', CAST(:stock AS INTEGER))
            WHERE sku = :sku AND version = :version
              AND (:previous IS NULL OR json_extract(data, '$.stock') = CAST(:previous AS INTEGER))
            SQL);
        $update->execute($change->toArray());
        if (!$update->rowCount()) {
            throw new \InvalidArgumentException('Produit absent ou version modifiée.');
        }
    }

    /**
     * Return a complete catalogue in SKU order, failing the read if a stored product is corrupt.
     *
     * @return list<array<string, int|string>>
     */
    public function all(): array
    {
        $rows = $this->db->query('SELECT sku, version, data FROM items ORDER BY sku')
            ?: throw new \RuntimeException('Lecture du catalogue impossible.');

        // FETCH_FUNC passes columns to entry() in SELECT order, irrespective of the default
        // fetch mode.
        /** @var list<array<string, int|string>> $products */
        $products = $rows->fetchAll(PDO::FETCH_FUNC, $this->entry(...));

        return $products;
    }

    /** @return array<string, int|string> */
    private function entry(string $sku, int $version, string $data): array
    {
        $entry = new CatalogueEntry(ProductFactory::fromJson($data, $sku), $version);

        return $entry->toArray();
    }
}

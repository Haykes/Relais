<?php

declare(strict_types=1);

namespace App\Import;

/** Suggest at most one source column per ERP field. The editor resolves ties. */
final readonly class ColumnMatcher
{
    /** Try explicit fields first. A price excluding tax takes precedence over a generic price. */
    private const HEADERS = [
        'sku' => [
            'sku', 'reference', 'reference produit', 'reference article', 'ref', 'ref produit',
            'ref article', 'code article', 'code produit', 'code sku', 'product code', 'product sku',
            'item code', 'item number', 'part number', 'product id', 'code', 'reference fournisseur',
            'ref fournisseur', 'ean', 'code barres', 'barcode', 'identifier', 'identifiant produit',
        ],
        'name' => [
            'nom', 'nom produit', 'nom du produit', 'nom article', 'nom de l article',
            'designation', 'designation article', 'designation produit', 'libelle', 'libelle article',
            'libelle produit', 'product name', 'item name', 'name', 'produit', 'article', 'product',
            'titre', 'title', 'intitule', 'description',
        ],
        'category' => [
            'categorie', 'categorie produit', 'categorie article', 'category', 'categories',
            'product category', 'famille', 'famille produit', 'famille article', 'product family',
            'family', 'rayon', 'groupe', 'gamme', 'type produit', 'type',
        ],
        'price' => [
            'prix ht', 'prix unitaire ht', 'prix vente ht', 'prix de vente ht', 'pu ht', 'p u ht',
            'puht', 'tarif ht', 'prix hors taxes', 'price excl tax', 'price ex vat', 'net price',
            'prix unitaire', 'unit price', 'prix', 'price', 'prix de vente', 'prix vente', 'tarif',
            'pu', 'p u', 'sale price', 'retail price',
        ],
        'stock' => [
            'stock', 'stock disponible', 'stock actuel', 'stock physique', 'quantite en stock',
            'qte en stock', 'quantite disponible', 'qte disponible', 'qte stock', 'quantite stock',
            'en stock', 'stock reel', 'stock quantity', 'available stock', 'stock qty', 'quantity',
            'on hand', 'quantity on hand', 'inventory', 'in stock', 'qty', 'qte', 'quantite',
            'nombre', 'disponible',
        ],
    ];

    /** @var array<string, ?int> */
    public array $mapping;

    /** @var list<string> */
    public array $warnings;

    /**
     * Resolve each field once. An unmatched column stays blank, while a tie also tells the
     * user exactly which columns need a decision. A tie must never select the first match.
     *
     * @param list<string> $columns Original headings, before the grid numbers duplicate names.
     */
    public function __construct(array $columns)
    {
        $matches = array_map((new ColumnIndex($columns))->bestMatches(...), self::HEADERS);
        $this->mapping = array_map(self::uniquePosition(...), $matches);
        $this->warnings = self::ambiguities($matches);
    }

    /** @param list<int> $matches */
    private static function uniquePosition(array $matches): ?int
    {
        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * @param array<string, list<int>> $matches
     * @return list<string>
     */
    private static function ambiguities(array $matches): array
    {
        $ties = array_filter($matches, static fn (array $positions): bool => count($positions) > 1);

        return array_values(array_map(self::ambiguity(...), $ties));
    }

    /** @param list<int> $matches */
    private static function ambiguity(array $matches): string
    {
        // Only the user-facing column numbers start at one.
        $numbers = array_map(static fn (int $index): int => $index + 1, $matches);

        return 'Colonnes ' . implode(', ', $numbers) . ' équivalentes. Vérifiez leur association.';
    }
}

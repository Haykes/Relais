<?php

declare(strict_types=1);

namespace App\Import;

use Normalizer;

/** Index original zero-based positions by normalized heading, including duplicate matches. */
final readonly class ColumnIndex
{
    /** Order matters here. For example, “P.U. H.T. (€)” becomes “p u ht”. */
    private const CLEANUP = [
        '/\p{Mn}+/u' => '',
        '/[^a-z0-9]+/' => ' ',
        '/\b(?:eur|euros?|unites?|units?|pcs)\b/' => '',
        '/\bh t\b/' => 'ht',
        '/ +/' => ' ',
    ];

    /** @var array<array-key, non-empty-list<int>> */
    private array $positions;

    /** @param list<string> $columns */
    public function __construct(array $columns)
    {
        $positions = [];
        foreach ($columns as $index => $column) {
            // Dropping a currency symbol could silently turn a dollar price into a euro price.
            if (preg_match('/(?!€)\p{Sc}/u', $column)) {
                continue;
            }
            $positions[self::normalize($column)][] = $index;
        }
        $this->positions = $positions;
    }

    /**
     * Return every candidate for the highest-priority alias present in the file.
     * If two columns tie, a less specific alias cannot resolve the ambiguity.
     *
     * @param list<string> $aliases
     * @return list<int>
     */
    public function bestMatches(array $aliases): array
    {
        foreach ($aliases as $alias) {
            if (isset($this->positions[$alias])) {
                return $this->positions[$alias];
            }
        }

        return [];
    }

    private static function normalize(string $name): string
    {
        // Split “ProductName” before lowercasing and decompose accents before removing them.
        $words = preg_replace('/(\p{Ll})(\p{Lu})/u', '$1 $2', $name);
        $decomposed = Normalizer::normalize($words ?? $name, Normalizer::FORM_D);
        if (!is_string($decomposed)) {
            return '';
        }

        $normalized = preg_replace(
            array_keys(self::CLEANUP),
            array_values(self::CLEANUP),
            mb_strtolower($decomposed, 'UTF-8'),
        );

        return trim($normalized ?? '');
    }
}

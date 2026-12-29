<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Store every call and each distinct label in SQLite so both counts survive a worker restart. */
final readonly class CarrierLedger implements Carrier, CarrierAudit
{
    private const string SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS labels (
            id INTEGER PRIMARY KEY,
            request_key TEXT UNIQUE NOT NULL,
            parcel TEXT NOT NULL,
            body TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS calls (
            id INTEGER PRIMARY KEY,
            parcel TEXT NOT NULL,
            label_id INTEGER NOT NULL REFERENCES labels(id)
        );
        SQL;

    private \PDO $db;

    /**
     * Open a separate SQLite connection in each process. Keep the existing ledger when the
     * replacement worker starts.
     */
    public function __construct(string $filename)
    {
        $this->db = new \PDO('sqlite:' . $filename, options: [\PDO::ATTR_TIMEOUT => 2]);
        $this->db->exec(self::SCHEMA);
    }

    /** Record the call and its label in one transaction so a crash cannot leave a partial audit trail. */
    public function buy(LabelPurchase $purchase, string $key): int
    {
        $this->db->beginTransaction();
        try {
            $number = $this->findOrCreateLabel($purchase, $key);
            $this->query('INSERT INTO calls(parcel, label_id) VALUES(?, ?)', [$purchase->parcel, $number]);
            $this->db->commit();

            return $number;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Reuse a label only when the key still refers to the same purchase. */
    private function findOrCreateLabel(LabelPurchase $purchase, string $key): int
    {
        if (trim($key) === '') {
            throw new \InvalidArgumentException('Une clé d’achat est requise.');
        }

        // The no-op update returns the existing ID on replay. A conflicting body
        // fails the WHERE clause, so RETURNING yields no row.
        $body = json_encode($purchase->payload(), JSON_THROW_ON_ERROR);
        $number = $this->query(<<<'SQL'
            INSERT INTO labels(request_key, parcel, body)
            VALUES (?, ?, ?)
            ON CONFLICT(request_key) DO UPDATE SET request_key = excluded.request_key
                WHERE labels.body = excluded.body
            RETURNING id
            SQL, [$key, $purchase->parcel, $body])->fetchColumn();

        if (!is_int($number)) {
            throw new \DomainException('Clé déjà attribuée à une opération différente.');
        }

        return $number;
    }

    /**
     * Count requests and unique labels separately. A correct replay increases the first count
     * only.
     *
     * @return array{calls:int, purchases:int}
     */
    public function totals(string $parcel): array
    {
        // Read both counts from one snapshot even if a purchase is in progress.
        $row = $this->query(
            'SELECT (SELECT COUNT(*) FROM calls WHERE parcel = ?) AS calls,
                    (SELECT COUNT(*) FROM labels WHERE parcel = ?) AS purchases',
            [$parcel, $parcel],
        )->fetch(\PDO::FETCH_ASSOC);

        return [
            'calls' => self::count($row['calls'] ?? null),
            'purchases' => self::count($row['purchases'] ?? null),
        ];
    }

    /** A missing measurement invalidates the run. Substituting zero would hide a failed read. */
    private static function count(mixed $value): int
    {
        if (!is_int($value)) {
            throw new \RuntimeException('Comptage des achats indisponible.');
        }

        return $value;
    }

    /** @param list<string|int> $parameters */
    private function query(string $sql, array $parameters): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }
}

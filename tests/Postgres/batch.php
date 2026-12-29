<?php

declare(strict_types=1);

use App\Erp\ImportBatch;
use App\Erp\PostgresBatchRepository;
use App\Erp\PostgresConnection;
use App\Erp\Product;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$pdo = new PDO('pgsql:host=db;dbname=relais', 'relais', null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$batches = new PostgresBatchRepository(new PostgresConnection($pdo));

// Copy the constraints and create independent identity sequences. The extra constraint forces
// PostgreSQL to reject the second product after accepting the first.
$pdo->exec('CREATE TEMP TABLE batches (LIKE public.batches INCLUDING ALL)');
$pdo->exec('CREATE TEMP TABLE deliveries (LIKE public.deliveries INCLUDING ALL)');
$pdo->exec("ALTER TABLE pg_temp.deliveries ADD CONSTRAINT refuse_middle CHECK (sku <> '002')");

$products = [];
foreach (['003', '002', '001'] as $sku) {
    $products[] = new Product($sku, 'Lampe', 'Bureau', '12.30', 5);
}
$batch = new ImportBatch('batch-rollback-001', 'Trois articles.csv', $products, null);
$verifyEmpty = static function (array $latest): void {
    if ($latest !== []) {
        throw new RuntimeException('Une livraison partielle a survécu au refus du lot.');
    }
};

try {
    $batches->submit($batch, $verifyEmpty);
    throw new RuntimeException('La contrainte sur le deuxième produit aurait dû refuser le lot.');
} catch (PDOException $error) {
    if ($error->getCode() !== '23514' || !str_contains($error->getMessage(), 'refuse_middle')) {
        throw $error;
    }
}

$written = $pdo->query('SELECT (SELECT count(*) FROM pg_temp.batches) + (SELECT count(*) FROM pg_temp.deliveries)');
if (!$written || $written->fetchColumn() !== 0) {
    throw new RuntimeException('Un lot refusé ne doit laisser aucune ligne.');
}

// The request key remains available after rollback, even if sequence values were consumed.
$pdo->exec('ALTER TABLE pg_temp.deliveries DROP CONSTRAINT refuse_middle');
$id = $batches->submit($batch, $verifyEmpty);
$again = $batches->submit($batch, static function (): never {
    throw new RuntimeException('Un rejeu identique ne doit pas revérifier un ancien aperçu.');
});
$rows = $pdo->query('SELECT sku FROM pg_temp.deliveries ORDER BY id');
if ($id !== $again || !$rows || $rows->fetchAll(PDO::FETCH_COLUMN) !== ['003', '002', '001']) {
    throw new RuntimeException('Le rejeu doit conserver les trois références dans leur ordre initial.');
}

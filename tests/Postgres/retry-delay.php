<?php

declare(strict_types=1);

use App\Erp\DeliveryState;
use App\Erp\PostgresConnection;
use App\Erp\PostgresDeliveryOutbox;
use App\Erp\PostgresDeliveryRegistry;
use App\Erp\Product;
use App\Erp\ProductImported;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$pdo = new PDO('pgsql:host=db;dbname=relais', 'relais', null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db = new PostgresConnection($pdo);
$outbox = new PostgresDeliveryOutbox($db);

// The temporary tables disappear when this connection closes. Both publisher and worker see the
// local deliveries table for the duration of this test.
$pdo->exec('CREATE TEMP TABLE deliveries AS TABLE public.deliveries WITH NO DATA');
$pdo->exec('CREATE TEMP TABLE responses (service text PRIMARY KEY, received_at timestamptz)');
$product = new Product('DELAI', 'Lampe', 'Bureau', '12.30', 5);
$db->query(<<<'SQL'
    INSERT INTO pg_temp.deliveries (id, sku, product, state, attempts, ready_at)
    VALUES (1, ?, ?, 'queued', 0, now())
    SQL, [$product->sku, json_encode($product->toArray(), JSON_THROW_ON_ERROR)]);

// Measure both responses on the database clock to avoid relying on Docker timing.
$outbox->publishOne(static function (ProductImported $message) use ($pdo): void {
    $pdo->exec("INSERT INTO responses VALUES ('kafka', clock_timestamp())");
});
$registry = new PostgresDeliveryRegistry($db);
$registry->consume(new ProductImported(1, $product), 0, static function (int $attempt) use ($pdo): DeliveryState {
    $pdo->exec("INSERT INTO responses VALUES ('erp', clock_timestamp())");

    return DeliveryState::afterFailure($attempt);
});

$verified = $db->query(<<<'SQL'
    SELECT count(*)
    FROM pg_temp.deliveries
    WHERE id = 1
       AND published_at >= (SELECT received_at FROM responses WHERE service = 'kafka')
       AND processed_at >= (SELECT received_at FROM responses WHERE service = 'erp')
       AND ready_at = processed_at + interval '5 seconds'
       AND state = 'queued' AND attempts = 1
    SQL)->fetchColumn();
if ($verified !== 1) {
    throw new RuntimeException('Les horodatages doivent tenir compte du temps de réponse des services.');
}

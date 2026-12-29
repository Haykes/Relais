<?php

declare(strict_types=1);

use App\Erp\PostgresConnection;
use App\Kafka\Record;
use App\Messenger\PostgresQuarantine;
use App\Messenger\RejectedRecord;
use App\Messenger\RejectionReason;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$pdo = new PDO('pgsql:host=db;dbname=relais', 'relais', null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db = new PostgresConnection($pdo);
$pdo->exec('CREATE TEMP TABLE kafka_quarantine (LIKE public.kafka_quarantine INCLUDING ALL)');
$quarantine = new PostgresQuarantine($db);

// Simulate a lost Kafka offset commit after the quarantine write, including at offset zero.
$binary = new Record("\xff\0", 'catalogue', 0, 0, "\0\xfe");
$missing = new Record(null, 'catalogue', 0, 1, null);
$empty = new Record('', 'catalogue', 0, 2, '');
foreach ([$binary, $missing, $empty] as $record) {
    $rejection = new RejectedRecord($record, RejectionReason::InvalidJson);
    $quarantine->store($rejection);
    $quarantine->store($rejection);
}

// A recreated topic can reuse an offset. A collision must leave the original bytes intact.
$collision = new Record('autre message', 'catalogue', 0, 0, $binary->key);
try {
    $quarantine->store(new RejectedRecord($collision, RejectionReason::InvalidJson));
    throw new LogicException('La réutilisation d’une position aurait dû être refusée.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'autre message en quarantaine')) {
        throw $error;
    }
}

$copies = $db->query(<<<'SQL'
    SELECT encode(record_key, 'hex'), encode(payload, 'hex')
    FROM pg_temp.kafka_quarantine ORDER BY kafka_offset
    SQL)->fetchAll(PDO::FETCH_NUM);
if ($copies !== [['00fe', 'ff00'], [null, null], ['', '']]) {
    throw new RuntimeException('Contenu modifié ou dupliqué pendant la mise à l’écart.');
}

$history = $quarantine->recent();
if (count($history) !== 3 || array_intersect(['payload', 'record_key'], array_keys($history[0]))) {
    throw new RuntimeException('Historique incorrect ou contenu brut exposé.');
}

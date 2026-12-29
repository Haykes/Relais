<?php

declare(strict_types=1);

use App\BeforeAck\CarrierLedger;
use App\BeforeAck\LabelPurchase;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// Each server starts with a new token even if the OS reuses a port.
// Both workers for this variant receive it through the environment.
$token = getenv('BA_TOKEN');
$received = $_SERVER['HTTP_X_BA_TOKEN'] ?? null;
if ('cli-server' !== PHP_SAPI || !$token || !is_string($received) || !hash_equals($token, $received)
    || $_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== '/labels') {
    http_response_code(404);

    return;
}

header('Content-Type: application/json');
try {
    $request = json_decode((string) file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
    if (!is_array($request) || !is_string($key)) {
        throw new InvalidArgumentException();
    }

    // If the first response was lost, retrying the same purchase must return the original label.
    $ledger = new CarrierLedger(getenv('BA_DIR') . '/ledger.sqlite');
    $number = $ledger->buy(LabelPurchase::fromArray($request), $key);
    echo json_encode(['label' => $number], JSON_THROW_ON_ERROR);
} catch (DomainException) {
    http_response_code(409);
    echo '{"error":"La clé désigne une autre opération."}';
} catch (InvalidArgumentException|JsonException) {
    http_response_code(400);
    echo '{"error":"Demande invalide."}';
}

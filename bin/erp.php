<?php

declare(strict_types=1);

use App\Erp\LocalCatalogue;
use App\Erp\LocalCatalogueController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    // Keep the simulated ERP independent of the application database, including on rollback.
    $store = new LocalCatalogue(new PDO('sqlite:' . dirname(__DIR__) . '/var/erp/catalogue.sqlite'));
    $response = (new LocalCatalogueController($store))(Request::createFromGlobals());
} catch (Throwable $e) {
    error_log('Catalogue local — ' . $e::class . ' dans ' . basename($e->getFile()) . ' ligne ' . $e->getLine());
    $response = new JsonResponse(['error' => 'Erreur du catalogue local.'], 500);
}
$response->send();

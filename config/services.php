<?php

declare(strict_types=1);

use App\BeforeAck\RunCommand;
use App\BeforeAck\RunExecutor;
use App\BeforeAck\RunScheduler;
use App\BeforeAck\RunStore;
use App\Erp\BatchRepository;
use App\Erp\CatalogueCommands;
use App\Erp\CatalogueGateway;
use App\Erp\CatalogueOverview;
use App\Erp\CatalogueReader;
use App\Erp\CatalogueReadModel;
use App\Erp\CatalogueView;
use App\Erp\CatalogueWriter;
use App\Erp\Client;
use App\Erp\DeliveryOutbox;
use App\Erp\DeliveryPublisher;
use App\Erp\DeliveryRegistry;
use App\Erp\ErpHealth;
use App\Erp\Heartbeat;
use App\Erp\HeartbeatStore;
use App\Erp\Pipeline;
use App\Erp\PostgresBatchRepository;
use App\Erp\PostgresCatalogueReadModel;
use App\Erp\PostgresConnection;
use App\Erp\PostgresDeliveryOutbox;
use App\Erp\PostgresDeliveryRegistry;
use App\Erp\PostgresHeartbeat;
use App\Erp\ProductWriter;
use App\Erp\QueryExecutor;
use App\Erp\ServiceHeartbeat;
use App\Erp\TransactionalConnection;
use App\Http\ValidatedInput;
use App\Import\FileTable;
use App\Messenger\KafkaTransportFactory;
use App\Messenger\PostgresQuarantine;
use App\Messenger\Quarantine;
use App\Messenger\QuarantineHistory;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('App\\Command\\', '../src/Command/');
    $services->load('App\\Controller\\', '../src/Controller/')->tag('controller.service_arguments');
    $services->load('App\\MessageHandler\\', '../src/MessageHandler/');
    $services->load('App\\EventListener\\', '../src/EventListener/');
    $services->set(KafkaTransportFactory::class);
    $services->set(ValidatedInput::class);
    $services->set(FileTable::class);
    $services->set(RunCommand::class);
    $services->set(RunStore::class);
    $services->alias(RunExecutor::class, RunStore::class);
    $services->alias(RunScheduler::class, RunStore::class);

    $services->set(PDO::class, PDO::class)->args(['pgsql:host=db;dbname=relais;connect_timeout=4', 'relais', null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]]);
    $services->set(PostgresConnection::class);
    $services->alias(TransactionalConnection::class, PostgresConnection::class);
    $services->alias(QueryExecutor::class, PostgresConnection::class);
    $services->set(PostgresQuarantine::class);
    $services->alias(Quarantine::class, PostgresQuarantine::class);
    $services->alias(QuarantineHistory::class, PostgresQuarantine::class);
    $services->set(Client::class)->arg('$client', service('erp.client'));
    // The probe, read model, editor and worker use separate contracts backed by the same HTTP
    // client.
    $services->alias(ErpHealth::class, Client::class);
    $services->alias(CatalogueReader::class, Client::class);
    $services->alias(CatalogueGateway::class, Client::class);
    $services->alias(ProductWriter::class, Client::class);

    // Reading the catalogue requires neither publishing nor retrying a delivery.
    $services->set(PostgresCatalogueReadModel::class);
    $services->alias(CatalogueReadModel::class, PostgresCatalogueReadModel::class);
    $services->set(CatalogueOverview::class);
    $services->alias(CatalogueView::class, CatalogueOverview::class);

    // HTTP requests persist a batch. The publisher and worker process its deliveries
    // independently.
    $services->set(PostgresBatchRepository::class);
    $services->alias(BatchRepository::class, PostgresBatchRepository::class);
    $services->set(CatalogueWriter::class);
    $services->alias(CatalogueCommands::class, CatalogueWriter::class);

    $services->set(PostgresDeliveryOutbox::class);
    $services->alias(DeliveryOutbox::class, PostgresDeliveryOutbox::class);
    $services->set(PostgresDeliveryRegistry::class);
    $services->alias(DeliveryRegistry::class, PostgresDeliveryRegistry::class);
    $services->set(PostgresHeartbeat::class);
    $services->alias(HeartbeatStore::class, PostgresHeartbeat::class);
    $services->set(ServiceHeartbeat::class)->lazy();
    $services->alias(Heartbeat::class, ServiceHeartbeat::class);
    $services->set(DeliveryPublisher::class)->lazy();
    $services->set(Pipeline::class)->lazy();
};

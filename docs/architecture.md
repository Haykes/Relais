# From a spreadsheet row to an ERP write

Consider `ARC-014`, a shelf in the [sample catalogue](../examples/catalogue.csv). The sheet says six units. An operator sees seven in the ERP. Correcting that discrepancy exercises the same delivery path as an import.

```mermaid
flowchart LR
    UI[Editor] -->|preview and confirm| API[Symfony API]
    API -->|batch + outbox| DB[(PostgreSQL)]
    DB -->|reserve one row| P[Publisher]
    P -->|ProductImported| K[Kafka]
    K -->|catalogue transport| W[Messenger worker]
    W -->|versioned write| E[Demo ERP]
    W -->|outcome or quarantine| DB
    API -->|compare stock| E
```

## 1. Capture what the operator saw

[CatalogueOverview](../src/Erp/CatalogueOverview.php) materialises the PostgreSQL cursor before querying the ERP. That order matters. An import could complete during the HTTP call. Reading the local version later could pair a new delivery ID with an older ERP product.

[CatalogueComparison](../src/Erp/CatalogueComparison.php) compares every expected product against one complete response. An empty response means the ERP has no products. A failed or partial response leaves the comparison unknown. The [overview tests](../tests/Erp/CatalogueOverviewTest.php) reproduce all three cases.

The browser sends a product and its preview at the same index. [ImportBatchFactory](../src/Erp/ImportBatchFactory.php) builds the selection, and [Preview](../src/Erp/Preview.php) checks three observations under the catalogue lock.

| Field | What a change tells us |
| --- | --- |
| `version` | Relais has received a newer delivery for this SKU. |
| `erpVersion` | A previously failed delivery may have reached the ERP since the preview. |
| `stock` | Someone may have edited the quantity manually without changing the ERP delivery version. |

A conflict rejects the whole batch with HTTP 409. This is an optimistic check across two stores. A transaction in PostgreSQL cannot freeze a remote ERP.

## 2. Make accepting a batch atomic

[PostgresBatchRepository](../src/Erp/PostgresBatchRepository.php) takes a transaction-scoped advisory lock for catalogue changes. A row lock alone cannot cover the first import of a SKU that does not exist yet. The broader lock also limits concurrent submissions, an acceptable trade-off for this single-operator demo.

A lost HTTP response can cause the browser to retry. The repository checks the request key and [fingerprint of the ordered products](../src/Erp/BatchPayload.php) before validating the preview. Otherwise the first successful submission could invalidate its own retry. The same key and payload return the original batch ID. Reusing the key for other products fails.

[BatchStorage](../src/Erp/BatchStorage.php) writes the batch and deliveries together. PostgreSQL either accepts them all or rolls them all back. An HTTP success means the batch is stored. The ERP may still be offline.

## 3. Publish and consume independently

The [publisher command](../src/Command/PublishCommand.php) calls [DeliveryPublisher](../src/Erp/DeliveryPublisher.php). It reserves an eligible row with `FOR UPDATE SKIP LOCKED` and dispatches [ProductImported](../src/Erp/ProductImported.php) through Messenger. The [catalogue transport](../src/Messenger/KafkaTransport.php) writes JSON to `relais-products` with the normalized SKU as the Kafka key.

An empty producer queue can also follow a failed send. [Publisher](../src/Kafka/Publisher.php) checks the delivery callback as well as the flush result. A timeout discards the client. A late callback from that client cannot confirm its replacement's send.

The broker can accept a record just before the database commit fails. The publisher may then send it again. The outbox closes the gap between accepting a batch and scheduling its publication, but duplicates remain possible.

## 4. Decide what can be acknowledged

The `relais-erp` group receives one record at a time. [CatalogueDecoder](../src/Messenger/CatalogueDecoder.php) checks the JSON and the product key. A [local stamp](../src/Messenger/KafkaRecordStamp.php) keeps the original record available even when middleware replaces the envelope.

The [handler](../src/MessageHandler/ProductImportedHandler.php) uses [PostgresDeliveryRegistry](../src/Erp/PostgresDeliveryRegistry.php) to lock the delivery, verify the payload and record the outcome. The lock can be held during an ERP request. This simplifies races between workers at the cost of longer transactions.

| Failure window | Observable behaviour |
| --- | --- |
| The ERP applies a write but the response is lost. | A retry carries the same ID. The [demo ERP](../src/Erp/LocalCatalogue.php) recognises the version and preserves a later manual correction. |
| The ERP is unavailable. | [Pipeline](../src/Erp/Pipeline.php) persists a retry decision. The group can advance after that transaction succeeds. |
| The input is permanently invalid. | The original bytes go to [quarantine](operations.md). If storage fails, consumption stops at that record. |
| The worker dies after handling but before committing. | Another worker can see the same offset. [BeforeAck](beforeack.md) makes that window reproducible. |

The producer's confirmation, the Messenger `handled` event and the group offset are three different observations. [Worker diagnostics](operations.md) shows how to check them independently.

[Back to Relais](../README.md)

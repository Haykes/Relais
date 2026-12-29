# <img src="public/assets/logo.svg" alt="" width="34" height="34" align="absmiddle"> Relais

**Import supplier spreadsheets, reconcile ERP stock and watch a Symfony worker recover from a crash.**

[![Verify](https://github.com/Haykes/Relais/actions/workflows/verify.yml/badge.svg?branch=main)](https://github.com/Haykes/Relais/actions/workflows/verify.yml)
&nbsp; PHP 8.4 · Symfony 7.4 · Messenger · Apache Kafka · PostgreSQL 17

A supplier sends a price list. You correct the rows that need attention, preview the changes and send them to an ERP. Relais tracks each delivery so you can see which products arrived, which ones need another attempt and where the live stock differs from the import.

[Run locally](#run-locally) · [Follow a delivery](docs/architecture.md) · [Reproduce a crash](docs/beforeack.md) · [Inspect the tests](tests/stack.mjs)

## What happens if the worker dies after the write?

**BeforeAck** is a small experiment built around that failure. A carrier issues a shipping label. The supervisor kills the worker before it commits its Kafka offset. A replacement joins the same group and reads the same record.

Both workers call the carrier. With a fresh key on each attempt, the carrier sells two labels. With a stable key for the purchase, it returns the first label on the second call.

[![BeforeAck compares the same crash with two key strategies. Two HTTP calls produce two labels on the left and one on the right.](docs/images/beforeack.png)](docs/beforeack.md)

The detail that matters is the **second parcel**. Both parcels belong to one order. Using the order ID alone would prevent the duplicate and also suppress a legitimate purchase. The [business key](src/BeforeAck/LabelPurchase.php) includes the order, parcel and operation. The [recovery check](src/BeforeAck/RecoveryEvidence.php) verifies the worker PIDs, broker offsets and carrier records before accepting the result.

## Run locally

Install Docker with Compose v2 and Linux containers. The first build downloads the PHP dependencies and compiles the Kafka extension.

```sh
git clone https://github.com/Haykes/Relais.git
cd Relais
docker compose build web
docker compose up -d --no-build --wait --wait-timeout 180
```

Open **[Relais on localhost](http://127.0.0.1:8765/)**. On Windows, [Demarrer.cmd](Demarrer.cmd) builds the app and opens the browser. Run `docker compose down` to stop the stack and keep the named data volumes.

Kafka, PostgreSQL and the PHP workers run locally. The ERP and carrier are separate simulated HTTP services backed by SQLite. There are no external accounts or real purchases. The interface and example data are in French.

### Try it with the sample workbook

| Where | What to try | What to look for |
| --- | --- | --- |
| [Import editor](docs/images/import.png) | Choose **Importer un fichier → Excel · 2 feuilles → Ouvrir le tableau**. | The `Catalogue` sheet has 12 products. Switch to `À corriger` to inspect four invalid rows. |
| [ERP catalogue](docs/images/reconciliation.png) | Return to `Catalogue`, select **Envoyer à l’ERP** and confirm the preview. Change the ERP stock of `ARC-014` from 6 to 7 with the pencil. | **Comparer** shows the difference. **Corriger cet écart** submits the original value as a new delivery. |
| [BeforeAck](docs/beforeack.md) | Click **Lancer un test**, then open **Preuves Kafka et processus**. | Check that the PID changed, the offset was replayed and each parcel received exactly one label in the corrected run. |

## Inside the delivery path

| Boundary | Decision | Code |
| --- | --- | --- |
| Spreadsheet → product | Keep references as text, resolve header aliases by priority and ask the operator to break ties. | [ColumnMatcher](src/Import/ColumnMatcher.php) · [ProductFactory](src/Erp/ProductFactory.php) |
| HTTP → PostgreSQL | Check the preview under a catalogue lock. Commit the batch and its outbox rows together. | [PostgresBatchRepository](src/Erp/PostgresBatchRepository.php) |
| PostgreSQL → Kafka | Reserve one row with `SKIP LOCKED`. Wait for a delivery report before marking it sent. | [Outbox](src/Erp/PostgresDeliveryOutbox.php) · [Publisher](src/Kafka/Publisher.php) |
| Kafka → Messenger | Preserve the original record through dispatch. Commit the next offset only after handling succeeds. | [Transport](src/Messenger/KafkaTransport.php) · [Consumer](src/Kafka/Consumer.php) |
| Worker → ERP | Reuse the delivery version on retries. Persist the outcome or the retry schedule before acknowledgement. | [Pipeline](src/Erp/Pipeline.php) · [Delivery registry](src/Erp/PostgresDeliveryRegistry.php) |

Delivery is **at least once**. The ERP enforces versions per SKU. The carrier recognises a repeated purchase key. Those downstream contracts make retries safe in this demo.

## Verify the behaviour

With Node.js 24 and Docker running, execute the same checks as [GitHub Actions](.github/workflows/verify.yml).

```sh
npm ci --ignore-scripts
npm run verify
```

The suite runs the grid tests, Composer validation, Symfony container lint, PHP CS Fixer, PHPStan at its highest level, PHPUnit and HTTP checks. [Twelve integration scenarios](tests/stack.mjs) exercise real processes on a temporary Compose project, including a failed quarantine write, an ERP outage and the worker crash. The test project has its own broker, port and volumes.

## Scope

Relais is a local demonstration with a single broker, one partition per topic and no user authentication. Keep the web endpoint on loopback and use trusted sample files. A production integration would need an access model, retention rules, a tested ERP contract and a plan for partitioning and recovery.

[Import rules and file limits](docs/import.md) · [Architecture and trade-offs](docs/architecture.md) · [Worker diagnostics](docs/operations.md) · [Quality checks](docs/quality.md)

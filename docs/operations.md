# Worker diagnostics

Start with the product and its batch in **Catalogue ERP → Historique des lots**. A batch can have several deliveries with different outcomes. A zero Kafka lag only says that the group has caught up with its topic.

![The expected stock of six and the actual stock of seven for ARC-014](images/reconciliation.png)

## Trace one delivery

Run these commands from the [running project](../README.md#run-locally).

```sh
docker compose ps
docker compose logs --tail=80 publisher worker
docker compose exec -T worker php bin/console debug:messenger
docker compose exec -T kafka /opt/kafka/bin/kafka-consumer-groups.sh --bootstrap-server kafka:9092 --describe --group relais-erp
docker compose exec -T web php bin/console relais:quarantine
```

The `schema` container exits after applying the schema. Exit code zero is expected. The publisher and worker report their activity independently of product traffic.

1. The publisher waits for the broker to accept the record. A timeout leaves the outbox entry available for another attempt.
2. [CatalogueMessageListener](../src/EventListener/CatalogueMessageListener.php) logs `catalogue.received`, `catalogue.handled` or `catalogue.failed` with the delivery ID and Kafka coordinates. A handler can finish by scheduling an ERP retry.
3. The worker commits the **next** offset. After processing offset 7, a committed position of 8 means the next poll can resume there. The broker may redeliver the record if the process exits between handling and acknowledgement.

## Choose a recovery path

| Observation | Interpretation and next step |
| --- | --- |
| ERP unavailable | PostgreSQL schedules up to three attempts, with five seconds after each failed call before the next attempt. Restore the ERP and use **Relancer** for current failures. A later import supersedes an older failure. |
| `invalid_json` | The record is null, unreadable or missing named fields. Inspect the producing system's serialization. |
| `invalid_product` | Check the delivery ID, product fields and exact Kafka key, including any leading zeroes. |
| `registry_mismatch` | The delivery is missing from PostgreSQL or disagrees with the stored product. Check the source of the event before resubmitting. |
| Storage error and stalled offset | Restore PostgreSQL and inspect worker logs. If the worker has stopped, run `docker compose start worker`. Verify both the broker position and the batch result. |

A delivery marked `sent` without a worker outcome for 30 minutes becomes eligible for publication again with its original ID. Quarantine does not rewrite delivery history.

## Inspect rejected records safely

The [console command](../src/Command/QuarantineCommand.php) reads the most recent 20 rejections by last observation in UTC. It works while the consumer is stopped. It prints only the topic, partition, offset, timestamp and reason.

[PostgresQuarantine](../src/Messenger/PostgresQuarantine.php) preserves the raw key and payload as binary data. Null, empty bytes and invalid UTF-8 stay distinct. An identical replay refreshes the stored timestamp. Different bytes at the same position stop the worker. Check whether a topic was recreated while keeping the database.

The quarantine table can contain catalogue data. There is no automatic purge or replay. The [stack tests](../tests/stack.mjs) temporarily make the table unavailable, verify that the offset stays put, restore storage and check that the next valid record goes through.

## Stop the application

```sh
docker compose down
```

The named volumes retain PostgreSQL, Kafka, the local ERP and the last lab report. A browser draft lives separately in IndexedDB. To choose another HTTP port, set `RELAIS_PORT` before starting Compose. The Windows launchers use port 8765.

[Back to Relais](../README.md)

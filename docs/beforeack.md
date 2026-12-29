# BeforeAck · a reproducible worker crash

A shipping label has already been paid for. The worker dies before committing the Kafka offset. Will a replacement buy the label again?

BeforeAck runs the same purchase against two strategies in the same experiment. Each variant has its own topic, consumer group, HTTP carrier and SQLite ledger. The two workers within a variant share those resources. The experiment leaves the catalogue alone.

![Two label purchases in the control run and one in the corrected run](images/beforeack.png)

## Run the experiment

From the [running application](../README.md#run-locally), open [BeforeAck](http://127.0.0.1:8765/#beforeack) and select **Lancer un test**. For a previous run the button reads **Relancer le test**. Expand **Preuves Kafka et processus** to see offsets and process IDs. **Rapport JSON** downloads the measurements.

You can also run just the lab from the repository root.

```sh
docker compose build web
docker compose up -d --no-build --wait --wait-timeout 180 beforeack
docker compose exec -T beforeack php bin/console beforeack:run
docker compose exec -T beforeack cat var/beforeack/report.json
```

The CLI returns `0` when the control reproduces the duplicate and the corrected variant buys one label per parcel. Code `1` means the observed business result was unexpected. Code `2` means the run was already claimed, interrupted or inconclusive.

## Read the evidence

| Observation per run | Fresh key per call | Stable purchase key |
| --- | ---: | ---: |
| Kafka publications for P-42 | 1 | 1 |
| HTTP calls for P-42 | 2 | 2 |
| Labels issued for P-42 | 2 | 1 |
| Calls and labels for P-43 | 1 each | 1 each |

The [key strategy](../src/BeforeAck/Variant.php) is the only intentional difference. For the corrected strategy, `C-180/P-42/initial` identifies one operation. The carrier reuses the issued label when both key and body match. A different body with that key is a conflict. The second parcel uses `C-180/P-43/initial`.

1. [ExperimentSuite](../src/BeforeAck/ExperimentSuite.php) starts the variants in phases. Each publishes one purchase before starting the first worker.
2. [BuyLabel](../src/BeforeAck/BuyLabel.php) calls the local carrier. [WorkerProbe](../src/BeforeAck/WorkerProbe.php) pauses the child inside `WorkerMessageHandledEvent`, after the response and before acknowledgement.
3. [Experiment](../src/BeforeAck/Experiment.php) checks the purchase in the [carrier ledger](../src/BeforeAck/CarrierLedger.php). An [independent observer](../src/Kafka/GroupPosition.php) queries the broker without subscribing. The group must have no committed offset before or after the child receives `SIGKILL`.
4. A replacement joins the same group. [DeliveryProof](../src/BeforeAck/DeliveryProof.php) checks the process and purchase identity. The replacement must read the same offset, then commit the next one.
5. The supervisor publishes P-43 only after the replay. It verifies the second purchase, group progress and a clean worker exit.

On a fresh topic the initial and replay offsets are both `0`. The next committed offsets are `1` after P-42 and `2` after P-43. [RecoveryEvidence](../src/BeforeAck/RecoveryEvidence.php) checks process, offset and call evidence. [Verdict](../src/BeforeAck/Verdict.php) evaluates purchase counts only when that evidence is complete.

## Interrupted runs

Web and CLI requests share a non-blocking lock. The [supervisor](../bin/lab.php) claims a web request by ticket. A second click cannot start a second suite. A damaged ticket blocks new runs and keeps the previous report available.

[RunStore](../src/BeforeAck/RunStore.php) validates the report against the run ID and replaces the previous file atomically. An abandoned active marker indicates interruption after the lock is released. Check the report timestamp before treating it as evidence for a new run.

```sh
docker compose logs --tail=80 beforeack
docker compose exec -T beforeack php vendor/bin/phpunit tests/BeforeAck
```

The broker, processes and HTTP requests are real. The carrier is simulated. The result depends on the carrier's idempotency contract. A provider with no such contract would need a way to look up an earlier purchase before retrying.

[Back to Relais](../README.md)

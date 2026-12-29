# Checking a change

[GitHub Actions](../.github/workflows/verify.yml) runs the same command as a local checkout. Use Node.js 24 and Docker with the Compose v2 plugin. No global installation of PHP, Kafka or Composer is required.

```sh
npm ci --ignore-scripts
npm run verify
```

The script checks formatting, runs the browser model tests, builds the application image and starts a dedicated Compose project. The broker, database, HTTP port and volumes are separate from the demo. The [stack runner](../tests/stack.mjs) tears down that project when the run finishes.

## Where to start

| Change | Fast check | What the full run adds |
| --- | --- | --- |
| Grid, selection or drafts | `npm test` | The HTTP suite imports and reopens edited CSV and Excel files. |
| Product parsing or validation | `docker compose exec -T -u www-data web vendor/bin/phpunit tests/Erp` | PostgreSQL rollback, concurrent submissions and stale previews. |
| Publication or consumption | `docker compose exec -T -u www-data web vendor/bin/phpunit tests/Messenger` | Real broker offsets, lost replies and unavailable quarantine storage. |
| Crash recovery | `docker compose exec -T -u www-data web vendor/bin/phpunit tests/BeforeAck` | An interrupted process, an actual replacement and a separate carrier ledger. |

The focused PHP checks require the [running stack](../README.md#run-locally). The image contains a copy of the source. Rebuild and recreate the services after editing PHP, or run the full suite from the checkout.

```sh
docker compose exec -T -u www-data -e COMPOSER_HOME=/tmp/composer web composer check
npm run check
```

`composer check` runs Composer validation, Symfony container lint, PHP CS Fixer, PHPStan and PHPUnit. `npm run check` checks formatting and exercises the grid and the local HTTP API. The HTTP checks do not submit catalogue batches. Use `npm run verify` for the separate integration scenarios that write data and stop services.

## Architecture review

On Windows with Docker running, [analyse.ps1](../tools/architecture/analyse.ps1) builds a separate image using the [locked analyser](../tools/architecture/composer.lock). The analysis runs offline against a read-only mount of the project. Each run writes HTML and JSON to a new directory under `var/architecture`.

```powershell
.\tools\architecture\analyse.ps1
```

After two runs, compare their reports locally.

```powershell
$reports = @(Get-ChildItem -LiteralPath .\var\architecture -Directory |
    Sort-Object Name -Descending | Select-Object -First 2)
if ($reports.Count -lt 2) { throw "Run the analysis twice before comparing results." }
node tools/review.mjs "$($reports[1].FullName)/json/report.json" "$($reports[0].FullName)/json/report.json" .\var\review.html
```

[The comparison tool](../tools/review.mjs) keeps the original scores. It groups exact duplicate findings and matches methods by file and name. A renamed file appears separately. Effort thresholds move with the project average, so a change in the finding count needs a closer look at the affected methods.

Documentation coverage counts public methods for which the analyser reports a boolean `hasDocBlock`. This includes interfaces and enums, and excludes magic methods. It measures the presence of PHPDoc. Reading the explanation and exercising the behaviour still require separate checks.

[Back to Relais](../README.md)

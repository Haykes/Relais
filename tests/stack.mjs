// Each run owns its Compose project, broker, volumes and HTTP port.
import { test } from 'node:test';
import { preview } from '../public/assets/model.js';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { createServer } from 'node:net';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));

async function localPort() {
  const server = createServer();
  await new Promise((resolve, reject) => server.on('error', reject).listen(0, '127.0.0.1', resolve));
  const port = server.address().port;
  await new Promise((resolve) => server.close(resolve));
  return port;
}

async function until(description, read, condition, timeout = 45000) {
  const deadline = Date.now() + timeout;
  let last;
  do {
    last = await read();
    if (condition(last)) return last;
    await delay(450);
  } while (Date.now() < deadline);
  assert.fail(description + ' timed out. Last state ' + JSON.stringify(last).slice(0, 1600));
}

test('Relais on an isolated Docker stack', async (t) => {
  const port = await localPort();
  const project = 'relais-test-' + randomUUID();
  const env = { ...process.env, RELAIS_PORT: String(port), RELAIS_IMAGE: 'relais-qa:local' };
  const runCompose = (args, input) =>
    execFileSync('docker', ['compose', '-f', 'compose.yaml', '-p', project, ...args], {
      cwd: root,
      env,
      encoding: 'utf8',
      // A clean CI runner has to compile PHP extensions before starting the first service.
      timeout: args[0] === 'build' ? 900_000 : 300_000,
      input,
      // A cold build can emit more logs than execFileSync can buffer. Stream compilation as it runs.
      stdio: args[0] === 'build' ? 'inherit' : ['pipe', 'pipe', 'pipe'],
    })?.trim() ?? '';
  const compose = (...args) => runCompose(args);
  const sql = (statement) =>
    compose(
      'exec',
      '-T',
      'db',
      'psql',
      '-XAt',
      '-v',
      'ON_ERROR_STOP=1',
      '-U',
      'relais',
      '-d',
      'relais',
      '-c',
      statement,
    );

  // Inject malformed bytes directly into the temporary broker. The normal publisher would reject
  // them before sending.
  const publishRecords = (records) =>
    runCompose(
      [
        'exec',
        '-T',
        'kafka',
        '/opt/kafka/bin/kafka-console-producer.sh',
        '--bootstrap-server',
        'kafka:9092',
        '--topic',
        'relais-products',
        '--property',
        'parse.key=true',
        '--property',
        'key.separator=|',
      ],
      records.join('\n') + '\n',
    );

  const workerEvents = () =>
    compose('logs', '--no-log-prefix', '--no-color', 'worker')
      .split(/\r?\n/)
      .filter((line) => line.includes('{"event":"catalogue.'))
      .map((line) => JSON.parse(line.slice(line.indexOf('{"event"'))));

  // Messenger emits handled before the commit. Ask Kafka which offset the group will read next.
  function assertCommitted(nextOffset, endOffset = nextOffset) {
    const position = compose(
      'exec',
      '-T',
      'kafka',
      '/opt/kafka/bin/kafka-consumer-groups.sh',
      '--bootstrap-server',
      'kafka:9092',
      '--describe',
      '--group',
      'relais-erp',
    );
    const row = position
      .split(/\r?\n/)
      .map((line) => line.trim().split(/\s+/))
      .find(
        ([group, topic, partition]) =>
          group === 'relais-erp' && topic === 'relais-products' && partition === '0',
      );
    assert.ok(row, position);
    const [committed, end, lag] = row.slice(3, 6).map(Number);
    assert.deepEqual([committed, end, lag], [nextOffset, endOffset, endOffset - nextOffset], position);
  }

  async function api(route, input, expected = 200) {
    const response = await fetch('http://127.0.0.1:' + port + '/api/' + route, {
      method: input === undefined ? 'GET' : 'POST',
      body: input === undefined ? undefined : JSON.stringify(input),
      headers: { 'X-Relais': '1', 'Content-Type': 'application/json' },
      signal: AbortSignal.timeout(15000),
      redirect: 'error',
    });
    const data = await response.json();
    assert.equal(response.status, expected, route + ' — ' + JSON.stringify(data).slice(0, 400));
    return data;
  }
  const overview = () => api('overview');
  const batch = (product, basis) => ({
    key: randomUUID(),
    filename: 'Essai isolé.csv',
    rows: [product],
    basis,
  });
  const ready = async (id, field = 'done') =>
    until('Traitement du lot ' + id, overview, (data) =>
      data.batches.some((b) => b.id === id && b[field] === 1),
    );
  const product = { sku: 'ESSAI-001', name: 'Lampe', category: 'Bureau', stock: 10, price: '15.90' };
  const create = batch(product, [{ version: null, stock: null }]);
  console.log('Temporary Compose project ' + project + ' on 127.0.0.1:' + port);

  // The finally block tears down only this temporary project.
  compose('build', 'web');
  try {
    compose('up', '-d', '--no-build', '--wait', '--wait-timeout', '140');
    assert.equal(compose('port', 'web', '80'), '127.0.0.1:' + port);
    console.log(
      compose(
        'exec',
        '-T',
        '-u',
        'www-data',
        '-e',
        'COMPOSER_HOME=/tmp/composer',
        'web',
        'composer',
        'check',
      ),
    );
    // Run the HTTP suite against the port assigned to this test instance.
    const childEnv = { ...env };
    delete childEnv.NODE_TEST_CONTEXT;
    console.log(
      execFileSync(process.execPath, ['--test', 'tests/integration.mjs'], {
        cwd: root,
        env: childEnv,
        encoding: 'utf8',
        timeout: 90000,
      }),
    );
    assert.deepEqual((await overview()).items, []);
    assert.equal((await api('status')).online, true);

    await t.test('Numeric object keys cannot stand in for a list of rows', async () => {
      await api('batches', { ...create, rows: { 0: product } }, 422);
      await api('batches', { ...create, basis: { 0: create.basis[0] } }, 422);
      const empty = await overview();
      assert.deepEqual(empty.batches, []);
      assert.deepEqual(empty.items, []);
    });

    await t.test('Rejecting the second row rolls back the batch and leaves the request key reusable', () => {
      compose('exec', '-T', '-u', 'www-data', 'web', 'php', 'tests/Postgres/batch.php');
    });

    await t.test('The retry delay starts when the ERP responds', () => {
      compose('exec', '-T', '-u', 'www-data', 'web', 'php', 'tests/Postgres/retry-delay.php');
    });

    await t.test('Submitting twice creates a single batch even with the worker stopped', async () => {
      compose('stop', 'worker');
      const [first, again] = await Promise.all([api('batches', create), api('batches', create)]);
      assert.deepEqual(first, again);
      await until('Publication Kafka', overview, (data) => data.items[0]?.state === 'sent');
      await api('batches', batch(product), 409);
      await api('batches', { ...create, rows: [{ ...product, stock: 14 }] }, 422);
      await api('batches', batch({ ...product, price: '1 2' }), 422);
      compose('start', 'worker');
      const result = await ready(first.batch);
      assert.equal(result.batches.length, 1);
      assert.equal(result.items[0].actual.stock, 10);
      assert.deepEqual(result.items[0].diff, []);
      const events = await until(
        'Événements du worker Messenger',
        workerEvents,
        (logs) => logs.some((entry) => entry.event === 'catalogue.handled'),
        10000,
      );
      const coordinates = {
        delivery: result.items[0].version,
        topic: 'relais-products',
        partition: 0,
        offset: 0,
      };
      assert.deepEqual(events, [
        { event: 'catalogue.received', ...coordinates },
        { event: 'catalogue.handled', ...coordinates },
      ]);
      await until('Signal de vie du worker', overview, (data) => data.services.worker === true);
      assertCommitted(1);
      assert.deepEqual(await api('batches', create), first);
    });

    await t.test('An outdated preview cannot overwrite a stock change or a newer version', async () => {
      const { version } = (await overview()).items[0];
      const drift = { sku: product.sku, stock: 0, version, previous: 10 };
      await api('drift', drift);
      await api('drift', { ...drift, stock: 15 }, 422);
      assert.deepEqual((await overview()).items[0].diff, ['stock']);
      await api('batches', batch(product, [{ version, stock: 10 }]), 409);
      const competing = await Promise.all(
        [1, 2].map(async () => {
          const response = await fetch('http://127.0.0.1:' + port + '/api/batches', {
            method: 'POST',
            headers: { 'X-Relais': '1', 'Content-Type': 'application/json' },
            body: JSON.stringify(batch(product, [{ version, stock: 0 }])),
            signal: AbortSignal.timeout(15000),
          });
          return { status: response.status, body: await response.json() };
        }),
      );
      assert.deepEqual(competing.map((r) => r.status).sort(), [200, 409]);
      const updated = await ready(competing.find((r) => r.status === 200).body.batch);
      assert.deepEqual(updated.items[0].diff, []);
      await api('batches', batch(product, [{ version, stock: 10 }]), 409);
      assert.equal((await overview()).batches.length, 2);
    });

    await t.test('A Kafka replay preserves stock corrected after delivery', async () => {
      const current = (await overview()).items[0];
      const { version, actual, expected } = current;
      await api('drift', { sku: expected.sku, stock: 7, previous: actual.stock, version });
      const before = await overview();
      const lastOffset = before.batches.find((entry) => entry.id === current.batch).last_offset;
      assert.equal(lastOffset, 1);
      const replayOffset = lastOffset + 1;
      const snapshot = () =>
        sql('SELECT id, state, attempts, kafka_offset, processed_at FROM deliveries ORDER BY id');
      const deliveries = snapshot();

      // Replay the same delivery at a fresh offset to simulate a lost confirmation. The CLI
      // producer connects only to the temporary broker.
      const duplicate = JSON.stringify({ id: version, product: expected });
      publishRecords([expected.sku + '|' + duplicate]);

      await until('Acquittement du doublon', workerEvents, (events) =>
        events.some(
          (event) =>
            event.event === 'catalogue.handled' &&
            event.offset === replayOffset &&
            event.delivery === version,
        ),
      );
      assertCommitted(replayOffset + 1);
      assert.equal(snapshot(), deliveries);
      const after = await overview();
      assert.equal(after.items[0].actual.stock, 7);
      assert.deepEqual(after.items, before.items);
      assert.deepEqual(after.batches, before.batches);
    });

    await t.test('Quarantine retains the original bytes across a lost acknowledgement', () => {
      compose('exec', '-T', '-u', 'www-data', 'web', 'php', 'tests/Postgres/quarantine.php');
      assert.equal(sql('SELECT count(*) FROM kafka_quarantine'), '0');
    });

    await t.test('An unsaved rejection prevents the group from advancing', async () => {
      const current = (await overview()).items[0];
      const message = { id: current.version, product: current.expected };
      compose('stop', 'worker');
      publishRecords([
        'cle-privee|{"incomplet":',
        'mauvaise-cle|' + JSON.stringify(message),
        product.sku + '|' + JSON.stringify({ ...message, product: { ...current.expected, stock: 91 } }),
        product.sku + '|' + JSON.stringify({ ...message, id: 999999 }),
      ]);

      // Make storage unavailable without deleting rows. A single worker with automatic restart
      // disabled lets us inspect the failed commit boundary.
      sql('ALTER TABLE kafka_quarantine RENAME TO quarantine_indisponible');
      try {
        assert.throws(
          () =>
            compose(
              'run',
              '--rm',
              '--no-deps',
              'worker',
              'php',
              'bin/console',
              'messenger:consume',
              'catalogue',
              '--limit=1',
              '--time-limit=20',
              '--no-interaction',
            ),
          (error) => /sans confirmation Kafka|kafka_quarantine/.test(error.stdout + error.stderr),
        );
        assertCommitted(3, 7);
      } finally {
        sql('ALTER TABLE quarantine_indisponible RENAME TO kafka_quarantine');
        compose('start', 'worker');
      }
    });

    await t.test(
      'After recovery the worker quarantines four records and processes the next valid product',
      async () => {
        await until(
          'Archivage des quatre rejets',
          workerEvents,
          (events) => events.filter((event) => event.event === 'catalogue.quarantined').length >= 4,
        );
        assertCommitted(7);
        assert.equal(
          sql('SELECT kafka_offset, reason FROM kafka_quarantine ORDER BY kafka_offset'),
          '3|invalid_json\n4|invalid_product\n5|registry_mismatch\n6|registry_mismatch',
        );
        assert.equal(
          sql("SELECT convert_from(payload, 'UTF8') FROM kafka_quarantine WHERE kafka_offset=3"),
          '{"incomplet":',
        );
        const report = compose(
          'exec',
          '-T',
          'worker',
          'php',
          'bin/console',
          'relais:quarantine',
          '--no-ansi',
        );
        assert.equal(report.split('relais-products').length - 1, 4);
        assert.doesNotMatch(report, /cle-privee|incomplet|ESSAI-001|Lampe/);
        const before = await overview();
        assert.equal(before.items[0].actual.stock, 7);
        assert.equal(before.batches.length, 2);
        const next = await api('batches', batch({ ...product, stock: 13 }));
        const updated = await ready(next.batch);
        assert.equal(updated.items[0].actual.stock, 13);
        assertCommitted(8);

        // Upgrading a populated volume must preserve both registries.
        compose('run', '--rm', '--no-deps', 'schema');
        assert.equal(sql('SELECT count(*) FROM kafka_quarantine'), '4');
        assert.deepEqual((await overview()).batches, updated.batches);
      },
    );

    // The retry for ESSAI-001 keeps stock at 13 and changes only its category. A newer batch
    // supersedes the other product during the outage.
    let oldSelection;
    await t.test('After an ERP outage only failures that are still current are retried', async () => {
      // Submit without a preview to exercise the publisher while the ERP is offline.
      compose('stop', 'erp');
      assert.equal((await api('status')).online, false);
      const next = { ...product, sku: 'ESSAI-002' };
      const change = { ...product, stock: 13, category: 'Maison' };
      const attempt = await api('batches', { ...batch(product), rows: [change, next] });
      await until(
        'Épuisement des reprises',
        overview,
        (data) => data.batches.find((b) => b.id === attempt.batch)?.failed === 2,
        65000,
      );
      compose('start', 'erp');
      await until(
        'Redémarrage ERP',
        () => api('status'),
        (data) => data.online,
      );
      const edited = { ...product, category: '', price: '14.00', stock: 13 };
      const [before] = preview([edited], (await overview()).items, true);
      assert.equal(before.row.category, 'Bureau');
      oldSelection = batch(before.row, [before.basis]);
      const newer = await api('batches', batch({ ...next, stock: 32 }));
      await ready(newer.batch);
      const retry = await api('retry', { batch: attempt.batch });
      assert.deepEqual(retry, { count: 1, obsolete: 1 });
      const result = await ready(attempt.batch);
      assert.equal(result.items.length, 2);
      assert.equal(result.items.find((x) => x.expected.sku === next.sku).actual.stock, 32);
      assert.ok(result.items.every((x) => x.state === 'done' && x.diff.length === 0));
      assert.equal((await api('retry', { batch: attempt.batch })).count, 0);
    });

    await t.test('A category change invalidates a preview even when stock is unchanged', async () => {
      const current = await overview();
      const [after] = preview(oldSelection.rows, current.items, true);
      const [before] = oldSelection.basis;
      assert.equal(after.basis.version, before.version);
      assert.equal(after.basis.stock, before.stock);
      assert.notEqual(after.basis.erpVersion, before.erpVersion);
      assert.equal(after.row.category, 'Maison');

      // A stale second row must roll back the entire batch, including the valid first row.
      const refused = await api(
        'batches',
        {
          ...oldSelection,
          rows: [{ ...product, sku: 'NE-PAS-CREER' }, ...oldSelection.rows],
          basis: [{ version: null, erpVersion: null, stock: null }, before],
        },
        409,
      );
      assert.match(refused.error, /ESSAI-001 a changé/);
      const unchanged = await overview();
      assert.deepEqual(unchanged.items, current.items);
      assert.deepEqual(unchanged.batches, current.batches);

      // The rejected submission must leave its key available for the refreshed confirmation.
      const fresh = { ...oldSelection, rows: [after.row], basis: [after.basis] };
      const accepted = await api('batches', fresh);
      const saved = await ready(accepted.batch);
      const { actual } = saved.items.find((item) => item.expected.sku === product.sku);
      assert.equal(actual.category, 'Maison');
      assert.equal(actual.price, '14.00');
      assert.deepEqual(await api('batches', fresh), accepted);
    });

    await t.test('BeforeAck interrupts and replaces workers without touching the catalogue', async () => {
      const before = (await overview()).items;
      await api('beforeack', {});
      await until(
        'Début du test',
        () => api('beforeack'),
        (state) => state.busy,
      );
      await api('beforeack', {});
      const state = await until(
        'Rapport BeforeAck',
        () => api('beforeack'),
        (state) => !state.busy,
        170000,
      );
      assert.equal(state.report?.ok, true, JSON.stringify(state));
      const [legacy, fixed] = state.report.cases;
      assert.deepEqual([legacy.purchases, fixed.purchases, fixed.secondPurchases], [2, 1, 1]);
      assert.equal(fixed.offset, fixed.replayedOffset);
      assert.equal(fixed.finalOffset, fixed.offset + 2);
      assert.notEqual(fixed.firstPid, fixed.restartPid);
      assert.deepEqual((await overview()).items, before);
    });
  } finally {
    compose('down', '--volumes', '--timeout', '8');
  }
});

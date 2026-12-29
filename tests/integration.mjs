// Run against a running instance with npm run test:http. These checks read data or work in memory
// and never submit a catalogue batch.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { inspect } from '../public/assets/model.js';

const port = Number(process.env.RELAIS_PORT || 8765);
const api = `http://127.0.0.1:${port}/api/`;
const example = (format) => readFile(new URL(`../examples/catalogue.${format}`, import.meta.url));

test('Invalid requests return JSON and leave the catalogue untouched', async () => {
  for (const [route, body, status, token = '1'] of [
    ['inconnue', undefined, 404],
    ['retry', undefined, 405],
    ['retry', '{}', 403, null],
    ['retry', '{"batch":"0"}', 422],
    ['retry', '{"batch":', 422],
    ['drift', '{"sku":"ESSAI","stock":-1,"version":1}', 422],
  ]) {
    const response = await fetch(api + route, {
      method: body === undefined ? 'GET' : 'POST',
      headers: { 'Content-Type': 'application/json', ...(token && { 'X-Relais': token }) },
      body,
      redirect: 'error',
      signal: AbortSignal.timeout(10000),
    });
    assert.equal(response.status, status, route);
    const data = await response.json();
    assert.deepEqual(Object.keys(data), ['error']);
    assert.ok(data.error);
  }
});

test('Numeric object keys cannot pass as a grid range on export', async () => {
  for (const patch of [{ columns: { 0: 'Nom' } }, { rows: { 0: ['A'] } }, { rows: [{ 0: 'A' }] }]) {
    const response = await fetch(api + 'export', {
      method: 'POST',
      headers: { 'X-Relais': '1', 'Content-Type': 'application/json' },
      body: JSON.stringify({ columns: ['Nom'], rows: [['A']], format: 'csv', ...patch }),
      signal: AbortSignal.timeout(10000),
    });
    assert.equal(response.status, 422);
    assert.ok((await response.json()).error);
  }
});

test('Both examples in the importer match the bundled files', async () => {
  for (const format of ['xlsx', 'csv']) {
    const url = new URL('/examples/catalogue.' + format, api);
    const response = await fetch(url, { redirect: 'error', signal: AbortSignal.timeout(10000) });
    assert.equal(response.status, 200);
    assert.deepEqual(Buffer.from(await response.arrayBuffer()), await example(format));
  }
});

async function post(route, body, headers = {}) {
  const response = await fetch(api + route, {
    method: 'POST',
    headers: { 'X-Relais': '1', ...headers },
    body,
    redirect: 'error',
    signal: AbortSignal.timeout(15000),
  });
  if (!response.ok) assert.fail(`${route} — HTTP ${response.status} — ${await response.text()}`);
  return response;
}

async function openFile(format, bytes, sheet = 0) {
  const form = new FormData();
  form.append('file', new Blob([bytes]), `catalogue.${format}`);
  form.append('sheet', String(sheet));
  return (await post('import', form)).json();
}

test('CSV and Excel produce the same twelve products', async () => {
  const csv = await openFile('csv', await example('csv'));
  const excel = await openFile('xlsx', await example('xlsx'));
  assert.equal(csv.delimiter, ';');
  assert.deepEqual(csv.mapping, { sku: 0, name: 1, category: 2, price: 3, stock: 4 });
  assert.deepEqual(csv.rows[0], ['NOM-001', 'Lampe articulée Noma', 'Éclairage', '89,90', '12', 'A-01']);
  assert.equal(csv.rows[5][1], 'Tapis de souris Sol; naturel');
  assert.equal(csv.rows.length, 12);
  assert.equal(excel.sheet, 0);
  assert.deepEqual(excel.columns, csv.columns);
  assert.deepEqual(excel.mapping, csv.mapping);
  assert.deepEqual(inspect(excel).issues, {});
  assert.deepEqual(inspect(excel).products, inspect(csv).products);
  assert.deepEqual(
    excel.rows.map((row) => row[5]),
    csv.rows.map((row) => row[5]),
  );
});

test('The second worksheet contains four rows that need a correction', async () => {
  const doc = await openFile('xlsx', await example('xlsx'), 1);
  assert.deepEqual(doc.sheets, ['Catalogue', 'À corriger']);
  assert.equal(doc.sheet, 1);
  assert.equal(doc.rows.length, 5);
  assert.deepEqual(Object.keys(inspect(doc).issues), ['1', '2', '3', '4']);
  doc.rows[1][3] = '19,95';
  doc.rows[2][4] = '0';
  doc.rows[3][0] = 'CAL-002';
  doc.rows[4][1] = 'Chaise Oslo';
  assert.deepEqual(inspect(doc).issues, {});
});

for (const format of ['csv', 'xlsx']) {
  test(`Edited cells survive the ${format.toUpperCase()} round trip`, async () => {
    const source = format === 'csv' ? 'xlsx' : 'csv';
    const { columns, rows, mapping } = await openFile(source, await example(source));
    rows[0][0] = '00042';
    rows[0][1] = 'Étagère "Été" ; modèle A';
    rows[0][5] = '=1+2';
    const body = JSON.stringify({ columns, rows, format });
    const response = await post('export', body, { 'Content-Type': 'application/json' });
    assert.equal(response.headers.get('content-disposition'), `attachment; filename="relais.${format}"`);
    const reopened = await openFile(format, await response.arrayBuffer());
    // The CSV writer prefixes cells that a spreadsheet might interpret as formulas.
    if (format === 'csv') rows[0][5] = '\t=1+2';
    assert.deepEqual(reopened.columns, columns);
    assert.deepEqual(reopened.mapping, mapping);
    assert.deepEqual(reopened.rows, rows);
  });
}

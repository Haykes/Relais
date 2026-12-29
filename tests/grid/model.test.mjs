import test from 'node:test';
import assert from 'node:assert/strict';
import {
  sample,
  inspect,
  setColumn,
  paste,
  preview,
  parsePrice,
  checkTable,
} from '../../public/assets/model.js';

test('Prices allow spaces only at thousands boundaries and around the euro sign', () => {
  assert.equal(parsePrice('12\u202f345\u00a0678,9 €'), '12345678.90');
  assert.equal(parsePrice('0.00'), '0.00');
  for (const price of ['1 2', '2 51.00', '1, 5', '4.0 0', '123 456 789', '4,555', '-1']) {
    assert.equal(parsePrice(price), '');
  }
});

test('The sample has two cells to correct', () => {
  const doc = sample();
  assert.deepEqual(Object.keys(inspect(doc).issues), ['3', '6']);
  doc.rows[3][4] = '0';
  doc.rows[6][3] = '1 095,70 €';
  const { issues, products } = inspect(doc);
  assert.deepEqual(issues, {});
  assert.equal(products[6].price, '1095.70');
});
test('Normalized product references can collide', () => {
  const doc = sample();
  doc.rows[1][0] = ' nom-001 ';
  const { issues } = inspect(doc);
  assert.ok(issues[0][0] && issues[1][0]);
});
test('Normalization keeps ß distinct from SS in product references', () => {
  const doc = sample();
  doc.rows[0][0] = 'ß-42';
  assert.ok(inspect(doc).issues[0][0]);
});
test('Bulk edit limits include UTF-8 bytes and column titles', () => {
  const doc = { columns: ['A'], rows: Array(256).fill(['é'.repeat(16384)]) };
  assert.throws(() => checkTable(doc), /8 Mio/);
  doc.rows.pop();
  assert.doesNotThrow(() => checkTable(doc));
  for (const s of ['\u0000', '\ud800', 'a'.repeat(32768)]) {
    assert.throws(() => checkTable({ columns: ['A'], rows: [[s]] }), /cellule/);
  }
  assert.doesNotThrow(() => checkTable({ columns: ['A'], rows: [['𝄞\nligne 2']] }));
});
test('Renaming and inserting columns keeps headings distinct', () => {
  const doc = sample();
  assert.throws(() => setColumn(doc, 1, 'rename', 'référence'), /déjà/);
  setColumn(doc, 1, 'rename', 'Colonne 6');
  setColumn(doc, 0, 'insert');
  assert.equal(doc.columns[1], 'Colonne 7');
});
test('Moving a column carries the data and its ERP mapping', () => {
  const doc = sample();
  setColumn(doc, 1, 'insert');
  setColumn(doc, 0, 'right');
  assert.equal(inspect(doc).products[0].name, 'Lampe articulée Noma');
  assert.equal(doc.mapping.price, 4);
  setColumn(doc, 1, 'delete');
  assert.deepEqual(inspect(doc).missing, ['sku']);
});
test('A paste follows filtered order and rejects overflow', () => {
  const doc = sample();
  paste(doc, [2, 0], 2, 4, [['40'], ['44']], true);
  assert.equal(doc.rows[0][4], '44');
  assert.equal(doc.rows[2][4], '40');
  assert.throws(() => paste(doc, [2, 0], 0, 4, [['0'], ['5']], true));
});
test('A paste grows the grid in both dimensions', () => {
  const doc = sample(true);
  paste(
    doc,
    [0],
    0,
    4,
    [
      ['5', 'A'],
      ['3', 'B'],
    ],
    false,
  );
  assert.equal(doc.rows[1][5], 'B');
  assert.equal(doc.columns.length, 6);
});
test('The preview keeps an existing category when no category column is mapped', () => {
  const row = inspect(sample()).products[0];
  const snapshot = [{ expected: row, actual: row, state: 'done', diff: [] }];
  assert.equal(preview([row], [], false)[0].status, 'create');
  assert.equal(preview([row], snapshot, false)[0].status, 'same');
  assert.deepEqual(preview([{ ...row, stock: 10, category: '' }], snapshot, true)[0].changes, ['stock']);
  assert.equal(preview([row], [{ ...snapshot[0], state: 'queued' }], false)[0].status, 'busy');
});
test('Each preview row preserves the observed version and stock, including zero', () => {
  const row = inspect(sample()).products[0];
  const snapshot = [
    { expected: row, actual: { ...row, stock: 0, version: 4 }, version: 4, state: 'done', diff: ['stock'] },
  ];
  const changes = preview([row, { ...row, sku: 'NOUVEAU' }], snapshot, false);
  assert.deepEqual(
    changes.map((item) => item.basis),
    [
      { version: 4, erpVersion: 4, stock: 0 },
      { version: null, erpVersion: null, stock: null },
    ],
  );
});

test('A retry can change the retained category without changing stock or the delivery ID', () => {
  const row = { ...inspect(sample()).products[0], price: '12.30', category: '' };
  const failed = {
    version: 28,
    state: 'failed',
    expected: { ...row, category: 'Maison' },
    actual: { ...row, category: 'Bureau', version: 27 },
    diff: ['category'],
  };
  const done = { ...failed, state: 'done', actual: { ...failed.expected, version: 28 }, diff: [] };
  const [before] = preview([row], [failed], true);
  const [after] = preview([row], [done], true);
  assert.equal(before.row.category, 'Bureau');
  assert.equal(after.row.category, 'Maison');
  assert.deepEqual(before.basis, { version: 28, erpVersion: 27, stock: row.stock });
  assert.deepEqual(after.basis, { version: 28, erpVersion: 28, stock: row.stock });
});

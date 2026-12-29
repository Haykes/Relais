import test from 'node:test';
import assert from 'node:assert/strict';
import { createDraftStore, DraftConflict, importedDraft } from '../../public/assets/draft.js';
import { checkTable, sample } from '../../public/assets/model.js';

// Small test double for the IndexedDB calls used by createDraftStore. Requests
// run inside each transaction, with writes visible only after a successful commit.
function sharedStore(seed) {
  let data = new Map([['current', seed]]);
  const db = {
    transaction() {
      const queries = [];
      let aborted = false;
      const store = {
        get(key) {
          const query = {};
          queries.push([key, query]);
          return query;
        },
        put(value, key) {
          draft.set(key, structuredClone(value));
        },
        delete(key) {
          draft.delete(key);
        },
      };
      const tx = {
        objectStore: () => store,
        abort() {
          aborted = true;
        },
      };
      let draft;
      queueMicrotask(() => {
        draft = new Map(data);
        for (const [key, query] of queries) {
          query.result = structuredClone(draft.get(key));
          query.onsuccess?.();
        }
        if (aborted) return tx.onabort();
        data = draft;
        tx.oncomplete();
      });
      return tx;
    },
  };
  return () => createDraftStore(async () => db);
}

test('A legacy draft opens and consecutive saves keep the latest edit', async () => {
  const doc = sample();
  const open = sharedStore(doc);
  const tab = open();
  assert.deepEqual(await tab(), doc);
  const next = { ...doc, filename: 'Version suivante' };
  await Promise.all([tab(doc), tab(next)]);
  assert.deepEqual(await open()(), next);
});

test('An invalid edit during a save leaves the accepted revision intact', async () => {
  const open = sharedStore(sample());
  const tab = open();
  const doc = await tab();
  doc.rows[0][1] = 'Lampe corrigée';
  const saving = tab(doc);
  doc.rows[0][1] = '\u0001';
  assert.throws(() => checkTable(doc), /cellule/);
  await saving;
  assert.equal((await open()()).rows[0][1], 'Lampe corrigée');
});

test('Changing sheets preserves the draft if generated headings exceed 8 MiB', async () => {
  const current = sample();
  const open = sharedStore(current);
  const tab = open();
  await tab();
  const second = {
    columns: ['A', 'A'],
    rows: [...Array(256).fill(['x'.repeat(32767), '']), ['x'.repeat(254), '']],
    sheets: ['Catalogue', 'Descriptions'],
    sheet: 1,
    mapping: {},
    warnings: [],
  };
  // The two original headings bring this sheet to exactly 8 MiB.
  checkTable(second);
  second.columns[1] = 'A (2)';
  assert.throws(() => tab(importedDraft(second, 'produits.xlsx')), /8 Mio/);
  assert.deepEqual(await open()(), current);
});

test('Reopening a valid sheet preserves the worksheet index and workbook name', async () => {
  const open = sharedStore();
  const tab = open();
  await tab();
  const next = importedDraft({ ...sample(), sheet: 1, sheets: ['Stock', 'Prix'] }, 'produits.xlsx');
  await tab(next);
  const doc = await open()();
  assert.equal(doc.filename, 'produits.xlsx');
  assert.equal(doc.sheets[doc.sheet], 'Prix');
  assert.equal(doc.demo, false);
});

test('A stale tab cannot overwrite or delete a newer draft', async () => {
  const open = sharedStore();
  const first = open(),
    second = open();
  await Promise.all([first(), second()]);
  await first(sample());
  await assert.rejects(second(sample(true)), DraftConflict);
  await assert.rejects(second(null), DraftConflict);
  assert.deepEqual(await second(), sample());
  await second(null);
  await assert.rejects(first(sample()), DraftConflict);
  assert.equal(await first(), undefined);
});

test('A damaged field mapping never triggers an automatic rewrite', async () => {
  const bad = sample();
  bad.mapping.sku = 500;
  const tab = sharedStore(bad)();
  await assert.rejects(tab(), /illisible/);
  await assert.rejects(tab(sample()), /inaccessible/);
});

test('Concurrent saves from different tabs cannot both commit', async () => {
  const open = sharedStore();
  const tabs = [open(), open()];
  await Promise.all(tabs.map((tab) => tab()));
  const documents = [sample(), sample(true)];
  const results = await Promise.allSettled(tabs.map((tab, i) => tab(documents[i])));
  const successes = results.filter((item) => item.status === 'fulfilled');
  assert.equal(successes.length, 1);
  assert.ok(results.find((item) => item.status === 'rejected').reason instanceof DraftConflict);
  assert.deepEqual(await open()(), documents[results.indexOf(successes[0])]);
});

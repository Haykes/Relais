import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Grid, parseClipboard, serializeClipboard } from '../../public/assets/grid.js';

test('Opening a multiline cell without editing preserves line endings and undo history', () => {
  const edits = [];
  const grid = Object.assign(Object.create(Grid.prototype), {
    active: { r: 3, c: 5, raw: 'A\r\nB' },
    editor: { value: 'A\nB' },
    drawValue() {},
    cb: { onEdit: (...args) => edits.push(args) },
  });
  assert.equal(grid.hasPendingEdit, false);
  grid.commit();
  assert.deepEqual(edits, []);
  grid.editor = { value: 'A\nC' };
  assert.equal(grid.hasPendingEdit, true);
  grid.commit();
  assert.deepEqual(edits, [[3, 5, 'A\nC']]);
});

function pasteIntoGrid(editor, text) {
  const active = { r: 0, c: 1, raw: 'Ancien nom', focus() {} };
  const writes = [];
  const grid = Object.assign(Object.create(Grid.prototype), {
    active,
    anchor: active,
    state: { indices: [0, 1] },
    editor,
    drawValue() {},
    showTip(cell, message) {
      this.warning = message;
    },
    cb: { onPaste: (...args) => writes.push(args), onEdit: (...args) => writes.push(args) },
  });
  let prevented = false;
  grid.paste({
    target: { closest: () => active },
    clipboardData: { getData: () => text },
    preventDefault() {
      prevented = true;
    },
  });
  return { grid, writes, prevented };
}

test('A multiline paste in the editor replaces only the selected text', () => {
  const editor = { value: 'Mon texte', selectionStart: 4, selectionEnd: 9, maxLength: 9 };
  // A textarea normalizes CRLF to a single newline. The normalized text fits exactly at the limit.
  const { grid, writes, prevented } = pasteIntoGrid(editor, 'A\r\nB\tC');
  assert.equal(prevented, false);
  assert.equal(grid.editor, editor);
  assert.equal(grid.hasPendingEdit, true);
  assert.deepEqual(writes, []);
});

test('An oversized paste leaves the current edit and adjacent cells untouched', () => {
  const editor = { value: 'Nom', selectionStart: 3, selectionEnd: 3, maxLength: 32767 };
  const { grid, writes, prevented } = pasteIntoGrid(editor, '\n' + 'x'.repeat(32764));
  assert.equal(prevented, true);
  assert.match(grid.warning, /32 767/);
  assert.equal(grid.editor.value, 'Nom');
  assert.deepEqual(writes, []);
});

test('The same paste outside the editor fills multiple cells', () => {
  const { writes, prevented } = pasteIntoGrid(null, 'A\r\nB\tC');
  assert.equal(prevented, true);
  assert.deepEqual(writes, [[0, 1, [['A'], ['B', 'C']]]]);
});

test('Excel clipboard data preserves French decimal separators and blank cells', () => {
  const text = '\uFEFFRéférence\tPrix HT\tStock\r\nLAM-041\t45,99\t\r\n\t26,30\t8\r\n';
  assert.deepEqual(parseClipboard(text), [
    ['Référence', 'Prix HT', 'Stock'],
    ['LAM-041', '45,99', ''],
    ['', '26,30', '8'],
  ]);
  assert.deepEqual(parseClipboard('A;B;C'), [['A;B;C']]);
});

test('Clipboard round trips preserve tabs, quotes and multiline cells', () => {
  const cells = [
    ['Texte\tavec tabulation', 'Écran 24"'],
    ['Une\nligne', '"test"'],
    ['0', ''],
  ];
  assert.deepEqual(parseClipboard(serializeClipboard(cells)), cells);
  assert.deepEqual(parseClipboard('"OK"\t"Désignation ""bleu"""\n'), [['OK', 'Désignation "bleu"']]);
});

test('Copying a formula-like value keeps it inert', () => {
  const texts = ['=1+1', '  +A2', '@SOMME(A1)', '-5+2', '\t=1', '\uFEFF=1', '＝C2'];
  const source = [texts, ['-13,5', '20', 'T-12', 'fiche.pdf', 'Étagère', "L'article", '']];
  const copy = parseClipboard(serializeClipboard(source));
  assert.deepEqual(
    copy[0],
    texts.map((text) => "'" + text),
  );
  assert.deepEqual(copy[1], source[1]);
});

test('An oversized paste is rejected in full', () => {
  assert.throws(() => parseClipboard('x'.repeat(5 * 1024 * 1024 + 1)), /Mio/);
  assert.throws(() => parseClipboard('x'.repeat(32768)), /cellule/);
  assert.throws(() => parseClipboard('x\t'.repeat(60)), /colonnes/);
  assert.throws(() => parseClipboard('x\n'.repeat(3001)), /lignes/);
  assert.equal(parseClipboard('x\n'.repeat(3000)).length, 3000);
  assert.equal(parseClipboard('x\t'.repeat(59))[0].length, 60);
});

import { parsePrice } from './model.js';

const euros = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });
// The grid owns only transient UI state. Row keys always refer to the source
// array, even when the caller displays a sorted or filtered page.
const FIELDS = {
  sku: 'Référence (SKU)',
  name: 'Désignation',
  category: 'Catégorie',
  price: 'Prix HT',
  stock: 'Stock',
};

const PATH = {
  down: 'M6 9l6 6 6-6',
  asc: 'M12 19V5m-6 6 6-6 6 6',
  desc: 'M12 5v14m-6-6 6 6 6-6',
  sort: 'M8 20V4L4 8m12-4v16l4-4',
  more: 'M5 12h.2M12 12h.2M19 12h.2',
  check: 'M5 12l5 5L20 7',
  left: 'M20 12H4m7-7-7 7 7 7',
  right: 'M4 12h16m-7-7 7 7-7 7',
  insert: 'M12 4v16M4 12h16',
  duplicate: 'M9 9h11v11H9zM5 15H4V4h11v1',
  delete: 'M4 6h16M9 6V3h6v3m-9 0 1 15h10l1-15m-8 5v5m4-5v5',
  error: 'M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18m0 5v5m0 3v.1',
};

function elem(tag, className = '', text) {
  const el = document.createElement(tag);
  if (className) el.className = className;
  if (text !== undefined) el.textContent = text;
  return el;
}

function icon(name) {
  const ns = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(ns, 'svg');
  svg.setAttribute('viewBox', '0 0 24 24');
  svg.setAttribute('aria-hidden', 'true');
  const path = document.createElementNS(ns, 'path');
  path.setAttribute('d', PATH[name]);
  if (name === 'more') path.setAttribute('stroke-width', '4');
  svg.append(path);
  return svg;
}

function button(name, label, caption = false) {
  const el = elem('button', caption ? 'rg-option' : 'rg-icon');
  el.type = 'button';
  el.append(icon(name));
  if (caption) el.append(label);
  else {
    el.setAttribute('aria-label', label);
    el.title = label;
  }
  return el;
}

function checkbox(label) {
  const el = elem('input', 'rg-check');
  el.type = 'checkbox';
  el.setAttribute('aria-label', label);
  return el;
}

// Spreadsheet clipboard data is TSV, with CSV-style quoting of embedded
// newlines, tabs and quotes. A semicolon or comma alone is just cell text.
export function parseClipboard(text) {
  if (text.length > 5 * 1024 * 1024) throw new RangeError('Le collage dépasse 5 Mio.');
  const input = text
    .replace(/^\uFEFF/, '')
    .replace(/\r\n?/g, '\n')
    .replace(/\n$/, '');
  const rows = [];
  let row = [],
    value = '',
    quoted = false;
  for (let i = 0; i <= input.length; i++) {
    const ch = input[i];
    if (ch === undefined || (!quoted && (ch === '\t' || ch === '\n'))) {
      if (row.length === 60) throw new RangeError('Le collage dépasse 60 colonnes.');
      if (value.length > 32767 && [...value].length > 32767) {
        throw new RangeError('Une cellule dépasse la limite Excel de 32 767 caractères.');
      }
      row.push(value);
      value = '';
      if (ch !== '\t') {
        if (rows.length === 3000) throw new RangeError('Le collage dépasse 3 000 lignes.');
        rows.push(row);
        row = [];
      }
    } else if (ch === '"' && quoted && input[i + 1] === '"') {
      value += '"';
      i++;
    } else if (ch === '"' && quoted && [undefined, '\n', '\t'].includes(input[i + 1])) {
      quoted = false;
    } else if (ch === '"' && !quoted && !value && input.indexOf('"', i + 1) !== -1) {
      quoted = true;
    } else {
      value += ch;
    }
  }
  if (quoted) throw new RangeError('Guillemets non fermés dans le texte collé.');
  return rows;
}

export function serializeClipboard(rows) {
  return rows
    .map((row) =>
      row
        .map((cell) => {
          let text = String(cell ?? '');
          // Keep literal formulas inert when the clipboard is opened by Excel.
          if (
            /^[\t\r\n]/.test(text) ||
            (/^[\p{C}\p{Z}]*[=+@＝＋＠－-]/u.test(text) && !/^-\d+(?:[.,]\d+)?$/.test(text))
          ) {
            text = "'" + text;
          }
          return /["\t\r\n]/.test(text) ? '"' + text.replaceAll('"', '""') + '"' : text;
        })
        .join('\t'),
    )
    .join('\r\n');
}

let nextId = 0;

export class Grid {
  constructor(host, callbacks) {
    this.host = host;
    this.cb = callbacks;
    this.id = 'rg-' + ++nextId;
    this.cells = new Map();
    this.tints = new Map();
    this.head = elem('thead');
    this.body = elem('tbody');
    this.sizes = elem('colgroup');
    this.table = elem('table', 'rg-table');
    this.table.setAttribute('role', 'grid');
    this.table.setAttribute('aria-label', 'Données à importer');
    this.table.setAttribute('aria-multiselectable', 'true');
    this.table.setAttribute('aria-describedby', this.id + '-help');
    const help = elem(
      'span',
      'rg-sr',
      'Entrée ou double-clic pour modifier. Maj et flèches pour sélectionner une plage. Ctrl+C et Ctrl+V pour copier et coller.',
    );
    help.id = this.id + '-help';
    this.table.append(this.sizes, this.head, this.body);
    host.classList.add('rg-grid');
    host.replaceChildren(help, this.table);

    this.body.addEventListener('pointerdown', (e) => this.startRange(e));
    this.body.addEventListener('dblclick', (e) => {
      const td = e.target.closest('.rg-cell');
      if (td && !this.editor) {
        this.focusCell(td.r, td.c);
        this.edit();
      }
    });
    this.body.addEventListener('keydown', (e) => this.key(e));
    this.body.addEventListener('copy', (e) => this.copy(e));
    this.body.addEventListener('cut', (e) => this.copy(e));
    this.body.addEventListener('paste', (e) => this.paste(e));
    this.body.addEventListener('focusin', (e) => {
      const td = e.target.closest('.rg-cell');
      if (!td || this.editor || td === this.active) return;
      this.select(td, false, false);
    });
    this.body.addEventListener('focusout', (e) => {
      if (e.target === this.editor) this.commit();
      if (!this.body.contains(e.relatedTarget)) this.hideTip();
    });
    host.addEventListener('scroll', () => this.hideTip(), { passive: true });
  }

  reset() {
    this.cancelEdit();
    this.hideTip();
    this.closeMenu();
    this.active = this.anchor = null;
    this.marked = null;
    this.tints.clear();
    this.cells.clear();
    this.body.replaceChildren();
    this.host.scrollLeft = 0;
  }

  render(state) {
    if (this.menu) this.closeMenu();
    this.hideTip();
    const { columns, rows, indices, mapping, issues, selected, sort } = state;
    const prev = this.active;
    const hadFocus = this.body.contains(document.activeElement);
    const previousIndices = this.state?.indices ?? [];
    const previousPosition = previousIndices.indexOf(prev?.r);
    // A sort can move unrelated rows between the two selection endpoints.
    // Collapse the range so the next cut/delete still targets the active cell.
    if (indices.length !== previousIndices.length || indices.some((r, i) => previousIndices[i] !== r)) {
      this.anchor = null;
    }
    this.state = state;
    this.fields = columns.map((_, c) => Object.keys(FIELDS).find((key) => mapping[key] === c));
    const signature = JSON.stringify([columns, this.fields, sort]);
    if (signature !== this.headerSignature) {
      this.headerSignature = signature;
      this.drawHeader();
    }
    const count = indices.filter((r) => selected.has(r)).length;
    this.all.checked = count > 0 && count === indices.length;
    this.all.indeterminate = count > 0 && count < indices.length;
    this.all.disabled = indices.length === 0;

    // Retaining the existing DOM nodes keeps the next click and keyboard focus
    // intact if a synchronous commit triggers render() during a blur event.
    const visible = new Set(indices);
    for (const [r, tr] of this.cells) {
      if (!visible.has(r) || tr.dataCells.length !== columns.length) {
        if (this.editor && tr.contains(this.editor)) this.cancelEdit();
        tr.remove();
        this.cells.delete(r);
      }
    }
    indices.forEach((r, position) => {
      let tr = this.cells.get(r);
      if (!tr) {
        tr = this.makeRow(r);
        this.cells.set(r, tr);
      }
      if (this.body.rows[position] !== tr) this.body.insertBefore(tr, this.body.rows[position] ?? null);
      tr.check.checked = selected.has(r);
      tr.classList.toggle('rg-selected', selected.has(r));
      tr.dataCells.forEach((td, c) => {
        const value = String(rows[r][c] ?? '');
        const issue = issues?.[r]?.[c] || '';
        const field = this.fields[c] ?? '';
        if (td.raw === value && td.error === issue && td.field === field && td.label === columns[c]) return;
        td.raw = value;
        td.error = issue;
        td.field = field;
        td.dataset.field = field;
        td.label = columns[c];
        td.classList.toggle('rg-num', field === 'price' || field === 'stock');
        td.classList.toggle('rg-sku', field === 'sku');
        td.classList.toggle('rg-bad', !!issue);
        td.setAttribute('aria-invalid', String(!!issue));
        td.setAttribute(
          'aria-label',
          this.cellLabel(td) + (value ? ', ' + value : ', vide') + (issue ? ', ' + issue : ''),
        );
        td.title = issue || value;
        if (!this.editor || !td.contains(this.editor)) this.drawValue(td);
      });
    });
    const fallback = indices[Math.max(0, Math.min(previousPosition, indices.length - 1))];
    const target =
      this.cell(prev?.r, prev?.c) ?? this.cell(fallback, Math.min(prev?.c ?? 0, columns.length - 1));
    if (!target) {
      this.anchor = this.active = null;
    } else if (prev !== target || !this.anchor || !this.body.contains(this.anchor)) {
      this.select(target, false, hadFocus);
    } else {
      this.paintRange();
      if (hadFocus && !this.editor && !this.body.contains(document.activeElement))
        target.focus({ preventScroll: true });
    }
  }

  drawHeader() {
    const { columns, sort } = this.state;
    const tr = elem('tr');
    this.all = checkbox('Sélectionner toutes les lignes de cette page');
    this.all.onchange = () => this.cb.onSelect([...this.state.indices], this.all.checked);
    const start = elem('th', 'rg-start');
    start.append(this.all);
    tr.append(start, elem('th', 'rg-number', 'N°'));
    const widths = [
      [39, 32],
      [39, 29],
    ];
    columns.forEach((title, c) => {
      const th = elem('th');
      th.scope = 'col';
      const field = this.fields[c];
      th.dataset.field = field || '';
      const sorted = sort?.col === c;
      const order = sorted ? (sort.dir === 1 ? 'asc' : 'desc') : 'sort';
      if (sorted) th.setAttribute('aria-sort', order === 'asc' ? 'ascending' : 'descending');
      const wrap = elem('div', 'rg-heading');
      const by = elem('button', 'rg-sort');
      by.type = 'button';
      by.title = 'Trier par ' + title + (field ? ' · ERP — ' + FIELDS[field] : '');
      by.setAttribute('aria-label', by.title);
      const symbol = { sku: '#', name: 'Aa', category: '≡', price: '€', stock: '#' }[field];
      if (symbol) {
        const mark = elem('b', 'rg-symbol', symbol);
        mark.setAttribute('aria-hidden', 'true');
        by.append(mark);
      }
      by.append(elem('span', '', title), icon(order));
      by.onclick = () => this.cb.onSort(c);
      const menu = button('down', 'Options de la colonne ' + title);
      menu.setAttribute('aria-haspopup', 'dialog');
      menu.onclick = () => this.columnMenu(c, menu);
      wrap.append(by, menu);
      th.append(wrap);
      tr.append(th);
      const base = { sku: 133, name: 230, category: 142, price: 123, stock: 105 }[field] ?? 143;
      const compact = { sku: 101, name: 188, category: 105, price: 103, stock: 91 }[field] ?? 119;
      widths.push([Math.max(base, Math.min(250, title.length * 6 + (field ? 72 : 54))), compact]);
    });
    const end = elem('th', 'rg-end');
    end.setAttribute('aria-label', 'Actions de ligne');
    tr.append(end);
    widths.push([44, 35]);
    this.sizes.replaceChildren(
      ...widths.map(([wide, compact]) => {
        const col = elem('col');
        col.style.setProperty('--wide', wide + 'px');
        col.style.setProperty('--compact', compact + 'px');
        return col;
      }),
    );
    this.table.style.setProperty('--wide', widths.reduce((n, w) => n + w[0], 0) + 'px');
    this.table.style.setProperty('--compact', widths.reduce((n, w) => n + w[1], 0) + 'px');
    this.head.replaceChildren(tr);
  }

  makeRow(r) {
    const tr = elem('tr');
    tr.check = checkbox('Sélectionner la ligne ' + (r + 1));
    tr.check.onchange = () => this.cb.onSelect([r], tr.check.checked);
    const start = elem('td', 'rg-start');
    start.append(tr.check);
    tr.append(start, elem('th', 'rg-number', String(r + 1)));
    tr.dataCells = this.state.columns.map((_, c) => {
      const td = elem('td', 'rg-cell');
      td.r = r;
      td.c = c;
      td.tabIndex = -1;
      td.setAttribute('role', 'gridcell');
      tr.append(td);
      return td;
    });
    const end = elem('td', 'rg-end');
    const menu = button('more', 'Options de la ligne ' + (r + 1));
    menu.setAttribute('aria-haspopup', 'dialog');
    menu.onclick = () => this.rowMenu(r, menu);
    end.append(menu);
    tr.append(end);
    return tr;
  }

  cell(r, c) {
    return this.cells.get(r)?.dataCells[c];
  }
  cellLabel(td) {
    return td.label + ', ligne ' + (td.r + 1);
  }

  drawValue(td) {
    const price = td.field === 'price' && parsePrice(td.raw);
    // The editor, clipboard and files always use the source string.
    td.replaceChildren(elem('span', 'rg-value', price ? euros.format(price) : td.raw));
    if (td.field === 'category' && td.raw) {
      const family = td.raw.trim().toLowerCase();
      if (!this.tints.has(family)) this.tints.set(family, [2, 0, 3, 1, 4, 5][this.tints.size % 6]);
      td.dataset.tint = String(this.tints.get(family));
    } else delete td.dataset.tint;
    if (td.error) td.append(icon('error'));
  }

  focusCell(rowIndex, colIndex) {
    const td = this.cell(rowIndex, colIndex);
    if (!td) return;
    this.commit();
    const current = this.cell(rowIndex, colIndex);
    if (current) this.select(current);
  }

  select(td, extend = false, focus = true) {
    if (!extend || !this.anchor) this.anchor = td;
    if (this.active) this.active.tabIndex = -1;
    this.active = td;
    td.tabIndex = 0;
    this.paintRange();
    if (focus) {
      td.focus({ preventScroll: true });
      this.reveal(td);
    }
    this.hideTip();
    if (focus && td.error) this.showTip(td, td.error);
  }

  range() {
    const { indices } = this.state;
    const a = indices.indexOf(this.anchor.r),
      b = indices.indexOf(this.active.r);
    const start = Math.min(this.anchor.c, this.active.c);
    const end = Math.max(this.anchor.c, this.active.c);
    return { rows: indices.slice(Math.min(a, b), Math.max(a, b) + 1), start, end };
  }

  paintRange() {
    const { rows, start, end } = this.range();
    const marked = new Set();
    for (const r of rows) {
      for (let c = start; c <= end; c++) {
        const td = this.cell(r, c);
        marked.add(td);
        td.setAttribute('aria-selected', 'true');
      }
    }
    for (const td of this.marked ?? []) if (!marked.has(td)) td.removeAttribute('aria-selected');
    this.marked = marked;
  }

  reveal(td) {
    const viewport = this.host.getBoundingClientRect();
    const rect = td.getBoundingClientRect();
    const top = viewport.top + this.head.offsetHeight;
    const bottom = viewport.top + this.host.clientHeight;
    const right = viewport.left + this.host.clientWidth;
    if (rect.top < top) this.host.scrollTop += rect.top - top;
    else if (rect.bottom > bottom) this.host.scrollTop += rect.bottom - bottom;
    if (rect.left < viewport.left) this.host.scrollLeft += rect.left - viewport.left;
    else if (rect.right > right) this.host.scrollLeft += rect.right - right;
  }

  startRange(e) {
    const td = e.target.closest('.rg-cell');
    if (!td || e.button !== 0 || e.target === this.editor) return;
    this.commit();
    if (!td.isConnected) return;
    if (e.pointerType === 'touch') {
      // Allow native touch scrolling. A tap opens the editor on pointerup.
      const controller = new AbortController();
      td.addEventListener('pointercancel', () => controller.abort(), { signal: controller.signal });
      td.addEventListener(
        'pointerup',
        () => {
          controller.abort();
          this.select(td);
          this.edit();
        },
        { signal: controller.signal },
      );
      return;
    }
    e.preventDefault();
    this.select(td, e.shiftKey);
    const controller = new AbortController();
    const options = { signal: controller.signal };
    this.body.addEventListener(
      'pointerover',
      (move) => {
        const next = move.target.closest('.rg-cell');
        if (move.buttons === 1 && next && next !== this.active) this.select(next, true);
      },
      options,
    );
    for (const name of ['pointerup', 'pointercancel', 'blur']) {
      window.addEventListener(name, () => controller.abort(), options);
    }
  }

  edit(initial) {
    const td = this.active;
    if (!td || this.editor) return;
    this.anchor = td;
    this.paintRange();
    const field = elem('textarea', 'rg-input');
    field.rows = 1;
    field.maxLength = Math.max(32767, td.raw.length);
    field.spellcheck = false;
    field.setAttribute('aria-label', 'Modifier ' + this.cellLabel(td));
    field.value = initial ?? td.raw;
    this.editor = field;
    td.replaceChildren(field);
    field.focus({ preventScroll: true });
    if (initial === undefined) field.select();
  }

  cancelEdit() {
    if (!this.editor) return;
    this.editor = null;
    this.drawValue(this.active);
  }

  get hasPendingEdit() {
    // A textarea normalizes Excel's CRLF line breaks even when merely focused.
    return !!this.editor && this.editor.value !== this.active.raw.replace(/\r\n?/g, '\n');
  }

  commit() {
    if (!this.editor) return;
    const td = this.active;
    const value = this.editor.value;
    const changed = this.hasPendingEdit;
    this.cancelEdit();
    if (changed) this.cb.onEdit(td.r, td.c, value);
  }

  key(e) {
    if (!e.target.closest('.rg-cell') || e.isComposing || !this.active) return;
    const key = e.key;
    const mod = e.ctrlKey || e.metaKey;
    const { indices, columns } = this.state;
    const current = this.active;
    let row = indices.indexOf(current.r),
      col = current.c;
    if (this.editor) {
      if (key === 'Escape') {
        e.preventDefault();
        this.cancelEdit();
        current.focus({ preventScroll: true });
        return;
      }
      if (key !== 'Tab' && (key !== 'Enter' || e.altKey)) {
        if (key === 'Enter' && e.altKey) {
          e.preventDefault();
          this.editor.setRangeText('\n', this.editor.selectionStart, this.editor.selectionEnd, 'end');
        }
        e.stopPropagation();
        return;
      }
    } else if (mod && ['z', 'y', 'a'].includes(key.toLowerCase())) {
      e.preventDefault();
      e.stopPropagation();
      if (key.toLowerCase() === 'a') {
        this.anchor = this.cell(indices[0], 0);
        this.select(this.cell(indices.at(-1), columns.length - 1), true);
      } else if (key.toLowerCase() === 'y' || e.shiftKey) this.cb.onRedo();
      else this.cb.onUndo();
      return;
    } else if (key === 'Enter' || key === 'F2') {
      e.preventDefault();
      this.edit();
      return;
    } else if (key === 'Delete' || key === 'Backspace') {
      e.preventDefault();
      this.replaceSelection('');
      return;
    } else if (key === 'Escape') {
      this.select(current);
      return;
    } else if (!mod && !e.altKey && key.length === 1) {
      e.preventDefault();
      this.edit(key);
      return;
    }
    switch (key) {
      case 'Tab':
        col += e.shiftKey ? -1 : 1;
        if (col < 0) {
          col = columns.length - 1;
          row--;
        }
        if (col === columns.length) {
          col = 0;
          row++;
        }
        if (row < 0 || row >= indices.length) return;
        break;
      case 'Enter':
        row += e.shiftKey ? -1 : 1;
        break;
      case 'ArrowUp':
        row = mod ? 0 : row - 1;
        break;
      case 'ArrowDown':
        row = mod ? indices.length - 1 : row + 1;
        break;
      case 'ArrowLeft':
        col = mod ? 0 : col - 1;
        break;
      case 'ArrowRight':
        col = mod ? columns.length - 1 : col + 1;
        break;
      case 'Home':
        col = 0;
        if (mod) row = 0;
        break;
      case 'End':
        col = columns.length - 1;
        if (mod) row = indices.length - 1;
        break;
      default:
        return;
    }
    e.preventDefault();
    const r = indices[Math.max(0, Math.min(row, indices.length - 1))];
    this.commit();
    const next = this.cell(r, Math.max(0, Math.min(col, columns.length - 1))) ?? this.active;
    if (next) this.select(next, e.shiftKey && key !== 'Tab' && key !== 'Enter');
  }

  replaceSelection(value) {
    const { rows, start, end } = this.range();
    if (rows.length === 1 && start === end) this.cb.onEdit(rows[0], start, value);
    else
      this.cb.onPaste(
        rows[0],
        start,
        rows.map(() => Array(end - start + 1).fill(value)),
      );
  }

  copy(e) {
    if (!e.target.closest('.rg-cell') || !this.active || !e.clipboardData) return;
    const { rows, start, end } = this.range();
    const source = this.editor
      ? [[this.editor.value.slice(this.editor.selectionStart, this.editor.selectionEnd)]]
      : rows.map((r) => this.state.rows[r].slice(start, end + 1));
    e.preventDefault();
    e.clipboardData.setData('text/plain', serializeClipboard(source));
    if (e.type === 'cut') {
      if (this.editor)
        this.editor.setRangeText('', this.editor.selectionStart, this.editor.selectionEnd, 'end');
      else this.replaceSelection('');
    }
  }

  paste(e) {
    if (!e.target.closest('.rg-cell') || !this.active || !e.clipboardData) return;
    const text = e.clipboardData.getData('text/plain');
    if (!text) return;
    if (this.editor) {
      // While editing, let the browser paste at the caret and manage undo. Embedded tabs and
      // newlines belong to this cell.
      const { value, selectionStart, selectionEnd, maxLength } = this.editor;
      const length = text.replace(/\r\n?/g, '\n').length;
      if (value.length + length - (selectionEnd - selectionStart) > maxLength) {
        e.preventDefault();
        this.showTip(this.active, 'Une cellule dépasse la limite Excel de 32 767 caractères.');
      }
      return;
    }
    e.preventDefault();
    try {
      const data = parseClipboard(text);
      if (data.length === 1 && data[0].length === 1) this.replaceSelection(data[0][0]);
      else {
        const { rows, start } = this.range();
        this.cb.onPaste(rows[0], start, data);
      }
      this.active?.focus({ preventScroll: true });
    } catch (error) {
      if (!(error instanceof RangeError)) throw error;
      this.showTip(this.active, error.message);
    }
  }

  rowMenu(r, trigger) {
    const content = this.popup(trigger, 'Ligne ' + (r + 1));
    if (!content) return;
    for (const [action, label] of [
      ['insert', 'Insérer en dessous'],
      ['duplicate', 'Dupliquer'],
      ['delete', 'Supprimer la ligne'],
    ]) {
      const item = button(action, label, true);
      item.onclick = () => {
        this.closeMenu(true);
        this.cb.onRow(r, action);
      };
      content.append(item);
    }
    this.place(content, trigger);
    content.firstElementChild.focus({ preventScroll: true });
  }

  columnMenu(c, trigger) {
    const { columns } = this.state;
    const content = this.popup(trigger, 'Colonne ' + columns[c]);
    if (!content) return;
    const run = (action, value) => {
      this.closeMenu(true);
      this.cb.onColumn(c, action, value);
    };
    const rename = elem('form', 'rg-rename');
    const input = elem('input');
    input.type = 'text';
    input.required = true;
    input.value = columns[c];
    input.setAttribute('aria-label', 'Nom de la colonne');
    const save = button('check', 'Renommer la colonne');
    save.type = 'submit';
    rename.append(input, save);
    rename.onsubmit = (e) => {
      e.preventDefault();
      if (input.value.trim()) run('rename', input.value.trim());
      else input.focus();
    };
    const label = elem('label', 'rg-assignment', 'Champ ERP');
    const select = elem('select');
    for (const [value, caption] of Object.entries({ '': 'Non associé', ...FIELDS })) {
      select.add(new Option(caption, value));
    }
    select.value = this.fields[c] ?? '';
    select.onchange = () => run('map', select.value);
    label.append(select);
    content.append(rename, label, elem('hr'));
    for (const [action, caption, disabled] of [
      ['left', 'Déplacer à gauche', c === 0],
      ['right', 'Déplacer à droite', c === columns.length - 1],
      ['insert', 'Insérer à droite', columns.length >= 60],
      ['delete', 'Supprimer la colonne', columns.length <= 1],
    ]) {
      const item = button(action, caption, true);
      item.disabled = disabled;
      item.onclick = () => run(action);
      content.append(item);
    }
    this.place(content, trigger);
    input.focus({ preventScroll: true });
    input.select();
  }

  popup(trigger, title) {
    const wasOpen = trigger === this.trigger;
    this.closeMenu();
    if (wasOpen) return;
    this.hideTip();
    this.trigger = trigger;
    trigger.setAttribute('aria-expanded', 'true');
    const panel = elem('div', 'rg-popover');
    this.menu = panel;
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', title);
    document.body.append(panel);
    this.menuEvents = new AbortController();
    const options = { signal: this.menuEvents.signal, capture: true };
    const closeOutside = (e) => {
      if (!panel.contains(e.target) && !trigger.contains(e.target)) this.closeMenu();
    };
    document.addEventListener('pointerdown', closeOutside, options);
    document.addEventListener('focusin', closeOutside, options);
    document.addEventListener('scroll', closeOutside, options);
    window.addEventListener('resize', () => this.closeMenu(), options);
    panel.onkeydown = (e) => {
      e.stopPropagation();
      if (e.key === 'Escape') {
        e.preventDefault();
        this.closeMenu(true);
      }
    };
    return panel;
  }

  closeMenu(restore = false) {
    if (!this.menu) return;
    this.menuEvents.abort();
    this.menu.remove();
    this.trigger.setAttribute('aria-expanded', 'false');
    if (restore) this.trigger.focus({ preventScroll: true });
    this.menu = this.trigger = null;
  }

  place(panel, trigger) {
    const box = trigger.getBoundingClientRect();
    const x = Math.min(
      box.right - panel.offsetWidth,
      document.documentElement.clientWidth - panel.offsetWidth - 8,
    );
    const top = box.bottom + 5;
    const y = top + panel.offsetHeight < window.innerHeight - 8 ? top : box.top - panel.offsetHeight - 5;
    panel.style.left = Math.max(8, x) + 'px';
    panel.style.top = Math.max(8, y) + 'px';
  }

  showTip(td, message) {
    this.hideTip();
    this.tip = elem('div', 'rg-tip', message);
    this.tip.id = this.id + '-tip';
    this.tip.setAttribute('role', 'alert');
    document.body.append(this.tip);
    this.place(this.tip, td);
    this.tipEvents = new AbortController();
    const options = { signal: this.tipEvents.signal, capture: true };
    window.addEventListener('scroll', () => this.hideTip(), options);
    window.addEventListener('resize', () => this.hideTip(), options);
  }

  hideTip() {
    this.tipEvents?.abort();
    this.tip?.remove();
    this.tip = this.tipEvents = null;
  }
}

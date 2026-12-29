export const fields = {
  sku: 'Référence',
  name: 'Désignation',
  category: 'Catégorie',
  price: 'Prix HT',
  stock: 'Stock',
};
export function sample(empty = false) {
  return {
    columns: ['Référence', 'Désignation', 'Catégorie', 'Prix HT (€)', 'Stock'],
    rows: empty
      ? [Array(5).fill('')]
      : [
          ['NOM-001', 'Lampe articulée Noma', 'Éclairage', '89,90', '12'],
          ['NOM-002', 'Applique Noma en frêne', 'Éclairage', '64,50', '8'],
          ['PLI-010', 'Porte-documents Pli', 'Rangement', '28,00', '23'],
          ['PLI-012', 'Corbeille à courrier Pli', 'Rangement', '18,75', '-2'],
          ['SOL-003', 'Sous-main Sol en liège', 'Accessoires', '32,00', '17'],
          ['SOL-004', 'Tapis de souris Sol', 'Accessoires', '12,60', '34'],
          ['LIN-201', 'Carnet Lin A5 à points', 'Papeterie', 'à définir', '40'],
          ['LIN-202', 'Bloc Lin A4 détachable', 'Papeterie', '9,50', '21'],
          ['ARC-014', 'Étagère de bureau Arc', 'Mobilier', '119,00', '6'],
          ['ARC-020', 'Bureau assis-debout Arc', 'Mobilier', '649,90', '3'],
          ['PAS-101', 'Repose-pieds Pas', 'Ergonomie', '54,90', '11'],
          ['PAS-102', 'Rehausseur d’écran Pas', 'Ergonomie', '78,00', '7'],
        ],
    filename: empty ? 'Nouveau tableau' : 'Catalogue mobilier.xlsx',
    demo: !empty,
    mapping: { sku: 0, name: 1, category: 2, price: 3, stock: 4 },
    warnings: [],
    sheets: [],
    sheet: 0,
  };
}
export const fold = (s) => String(s).normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

const encoder = new TextEncoder();
// The server applies the same budget to column titles and cell text on export.
// Check it before serializing a large bulk edit into the undo stack or IndexedDB.
export function checkTable({ columns, rows }) {
  if (
    !Array.isArray(columns) ||
    !columns.length ||
    columns.length > 60 ||
    !Array.isArray(rows) ||
    rows.length > 3000
  ) {
    throw Error('Limite de 3 000 lignes et 60 colonnes.');
  }
  let remaining = 8 * 1024 * 1024;
  for (const row of [columns, ...rows]) {
    if (!Array.isArray(row) || row.length !== columns.length)
      throw Error('Ligne incomplète dans le tableau.');
    for (const text of row) {
      if (typeof text !== 'string' || /[\x00-\x08\x0b\x0c\x0e-\x1f]|\p{Cs}/u.test(text)) {
        throw Error('Une cellule contient du texte invalide ou un caractère de contrôle.');
      }
      if (text.length > 32767 && (text.length > 65534 || [...text].length > 32767)) {
        throw Error('Une cellule dépasse la limite Excel de 32 767 caractères.');
      }
      remaining -= /[^\x00-\x7f]/.test(text) ? encoder.encode(text).length : text.length;
      if (remaining < 0)
        throw Error('Le tableau dépasserait 8 Mio de texte. Réduisez la sélection ou la valeur.');
    }
  }
}

// Keep restored drafts compatible with the original, unversioned document.
export function checkDraft(doc) {
  checkTable(doc);
  const { mapping, columns, warnings, sheets, filename } = doc;
  const invalid = () => {
    throw Error('Brouillon local illisible. Le brouillon existant est conservé.');
  };
  if (
    !mapping ||
    typeof mapping !== 'object' ||
    Array.isArray(mapping) ||
    typeof filename !== 'string' ||
    ![warnings, sheets].every((list) => Array.isArray(list) && list.every((v) => typeof v === 'string'))
  )
    invalid();
  const assigned = new Set();
  for (const [field, col] of Object.entries(mapping)) {
    if (!Object.hasOwn(fields, field)) invalid();
    if (col == null) continue;
    if (!Number.isInteger(col) || col < 0 || col >= columns.length || assigned.has(col)) invalid();
    assigned.add(col);
  }
}
// Never turn an accidental space between two digits into a larger amount.
export function parsePrice(raw) {
  const value = String(raw)
    .trim()
    .replace(/[ \u00a0\u202f]/g, ' ');
  const m = /^(\d{1,8}|\d{1,3}(?: \d{3}){1,2})(?:[,.](\d{1,2}))?(?: ?€)?$/.exec(value);
  if (!m) return '';
  const whole = m[1].replaceAll(' ', '');
  return whole.length <= 8 ? Number(whole) + '.' + (m[2] || '').padEnd(2, '0') : '';
}

/**
 * Translate source cells into ERP products while keeping each error indexed by its source row
 * and column.
 */
export function inspect({ rows, mapping }) {
  const missing = Object.keys(fields).filter((f) => f !== 'category' && !Number.isInteger(mapping[f]));
  const issues = {},
    products = [],
    seen = new Map();
  function mark(r, f, reason) {
    if (mapping[f] != null) (issues[r] ??= {})[mapping[f]] = reason;
  }
  rows.forEach((row, i) => {
    const read = (f) => String(row[mapping[f]] ?? '').trim();
    const sku = read('sku').replace(/[a-z]/g, (c) => c.toUpperCase()),
      name = read('name'),
      category = read('category');
    const price = parsePrice(read('price')),
      stock = read('stock');
    if (!/^[A-Z0-9][A-Z0-9._/-]{0,63}$/.test(sku))
      mark(i, 'sku', 'Référence requise, 64 caractères max. Lettres, chiffres, point, /, tiret ou _.');
    else if (seen.has(sku)) {
      const j = seen.get(sku);
      mark(i, 'sku', 'Référence identique à la ligne ' + (j + 1) + '.');
      mark(j, 'sku', 'Référence identique à la ligne ' + (i + 1) + '.');
    } else seen.set(sku, i);
    if (!name || [...name].length > 160 || /[\x00-\x1f]/.test(name))
      mark(i, 'name', 'Désignation requise, sur une ligne de 160 caractères max.');
    if ([...category].length > 80 || /[\x00-\x1f]/.test(category))
      mark(i, 'category', 'Catégorie sur une ligne de 80 caractères max.');
    if (!price) mark(i, 'price', 'Prix HT positif ou nul, deux décimales au maximum.');
    if (!/^\d{1,8}$/.test(stock)) mark(i, 'stock', 'Quantité entière entre 0 et 99 999 999.');
    products.push({ sku, name, category, price, stock: Number(stock) });
  });
  return { issues, products, missing };
}

// A retry can change the category without changing the stock or delivery ID. Both screens must
// confirm the same snapshot.
export function previewBasis(item) {
  return {
    version: item?.version ?? null,
    erpVersion: item?.actual?.version ?? null,
    stock: item?.actual?.stock ?? null,
  };
}

/**
 * Compare only the product fields. When the sheet omits categories the existing ERP category
 * can be kept.
 */
export function preview(products, catalogue, keepCategory) {
  const bySku = new Map(catalogue.map((x) => [x.expected.sku, x]));
  return products.map((product) => {
    const item = bySku.get(product.sku),
      old = item?.actual;
    const row = { ...product };
    if (keepCategory && old) row.category = old.category;
    const changes = old ? Object.keys(fields).filter((f) => row[f] !== old[f]) : [];
    const status =
      item && ['queued', 'sent'].includes(item.state)
        ? 'busy'
        : !old
          ? 'create'
          : changes.length || item.state === 'failed' || item.diff.length
            ? 'update'
            : 'same';
    return { row, status, changes, old, basis: previewBasis(item) };
  });
}
export function moveColumn(doc, from, to) {
  const order = doc.columns.map((_, i) => i);
  order.splice(to, 0, order.splice(from, 1)[0]);
  doc.columns = order.map((i) => doc.columns[i]);
  doc.rows = doc.rows.map((row) => order.map((i) => row[i]));
  for (const key in doc.mapping)
    if (doc.mapping[key] != null) doc.mapping[key] = order.indexOf(doc.mapping[key]);
}

/**
 * Keep the visible headings, each row and the ERP field mapping aligned after a structural
 * edit.
 */
export function setColumn(doc, index, action, value) {
  let { columns, rows, mapping } = doc;
  if (action === 'rename') {
    const title = value.trim();
    if (!title || title.length > 160) throw Error('Choisissez un titre de 1 à 160 caractères.');
    if (columns.some((v, i) => i !== index && v.toLowerCase() === title.toLowerCase()))
      throw Error('Ce titre est déjà utilisé par une autre colonne.');
    columns[index] = title;
  } else if (action === 'map') {
    for (const f in mapping) if (mapping[f] === index) mapping[f] = null;
    if (value && Object.hasOwn(fields, value)) mapping[value] = index;
  } else if (action === 'left' || action === 'right') {
    const next = index + (action === 'left' ? -1 : 1);
    if (next >= 0 && next < columns.length) moveColumn(doc, index, next);
  } else if (action === 'insert') {
    if (columns.length >= 60) throw Error('Limite de 60 colonnes atteinte.');
    const used = new Set(columns.map((title) => title.toLowerCase()));
    let number = columns.length + 1;
    while (used.has('colonne ' + number)) number++;
    columns.splice(index + 1, 0, 'Colonne ' + number);
    rows.forEach((row) => row.splice(index + 1, 0, ''));
    for (const f in mapping) if (mapping[f] > index) mapping[f]++;
  } else if (action === 'delete') {
    if (columns.length === 1) throw Error('Conservez au moins une colonne.');
    columns.splice(index, 1);
    rows.forEach((row) => row.splice(index, 1));
    for (const f in mapping) {
      if (mapping[f] === index) mapping[f] = null;
      else if (mapping[f] > index) mapping[f]--;
    }
  }
}

/**
 * Target visible rows in display order. A filtered or sorted view cannot safely append hidden
 * rows.
 */
export function paste(doc, indices, r, c, data, constrained) {
  const pos = indices.indexOf(r);
  if (pos === -1) throw Error('La ligne n’est plus visible.');
  const extra = Math.max(0, data.length - (indices.length - pos));
  if (extra && constrained)
    throw Error('Le collage dépasse les lignes visibles. Retirez les filtres et le tri.');
  const width = Math.max(...data.map((row) => row.length));
  if (c + width > 60 || doc.rows.length + extra > 3000)
    throw Error('Le collage dépasse 3 000 lignes ou 60 colonnes.');
  while (doc.columns.length < c + width) setColumn(doc, doc.columns.length - 1, 'insert');
  data.forEach((line, i) => {
    const row = doc.rows[indices[pos + i]] ?? Array(doc.columns.length).fill('');
    if (indices[pos + i] == null) doc.rows.push(row);
    line.forEach((value, j) => (row[c + j] = value));
  });
}

import { $, esc, icon, api, toast, modal, saveBlob } from './ui.js';
import { Grid } from './grid.js';
import { fields, sample, inspect, fold, preview, paste, setColumn, checkTable } from './model.js';
import { draft, DraftConflict, importedDraft } from './draft.js';
import { openErp } from './erp.js';
import { openLab } from './lab.js';

document.querySelectorAll('[data-icon]').forEach((node) => (node.outerHTML = icon(node.dataset.icon)));
const MAX_IMPORT_BYTES = 5 * 1024 * 1024;
const filters = [...document.querySelectorAll('[data-filter]')];
const selected = new Set();
let doc,
  sourceFile = null,
  sort = null,
  page = 0,
  filter = 'all',
  active = [],
  check,
  revision = 0;
let undo = [],
  redo = [],
  cleanup,
  unsaved = false,
  saveWarning = '',
  routeVersion = 0;
const plural = (n, one, many = one + 's') => n + ' ' + (n === 1 ? one : many);
try {
  doc = await draft();
  if (doc) $('saved').textContent = 'Brouillon local';
} catch {
  saveWarning = 'Brouillon inaccessible. Exportez vos modifications avant de quitter.';
  $('saved').textContent = 'Brouillon indisponible';
  toast(saveWarning, true);
}
doc ??= sample();
const grid = new Grid($('grid'), {
  onEdit: (r, c, value) => {
    if (doc.rows[r][c] !== value) change(() => (doc.rows[r][c] = value));
  },
  onPaste: (r, c, data) =>
    change(() => paste(doc, active, r, c, data, Boolean(sort || filter !== 'all' || $('search').value))),
  onSelect: (indices, choose) => {
    indices.forEach((i) => (choose ? selected.add(i) : selected.delete(i)));
    render();
  },
  onSort: (col) => {
    sort = sort?.col !== col ? { col, dir: 1 } : sort.dir === 1 ? { col, dir: -1 } : null;
    page = 0;
    render();
  },
  onColumn: (col, action, value) => {
    const execute = () =>
      change(() => {
        setColumn(doc, col, action, value);
        sort = null;
      });
    if (action === 'delete')
      confirmDelete('Supprimer la colonne « ' + doc.columns[col] + ' » et ses valeurs ?', execute);
    else execute();
  },
  onRow: rowAction,
  onUndo: () => historyMove(undo, redo),
  onRedo: () => historyMove(redo, undo),
});
const size = () => Number($('limit').value);
const blank = () => Array(doc.columns.length).fill('');
window.addEventListener('beforeunload', (event) => {
  if (!unsaved && !grid.hasPendingEdit) return;
  event.preventDefault();
  event.returnValue = true;
});
function resetView() {
  filter = 'all';
  sort = null;
  page = 0;
  selected.clear();
  $('search').value = '';
  $('grid').scrollTop = 0;
}
function confirmDelete(text, action) {
  modal({
    title: 'Confirmer la suppression',
    body: '<p>' + esc(text) + '</p>',
    ok: 'Supprimer',
    onOk: action,
  });
}

/**
 * Only the latest save may clear the unsaved indicator. Earlier writes can finish after the
 * next edit.
 */
function persist() {
  const rev = ++revision;
  unsaved = true;
  $('saved').textContent = 'Enregistrement…';
  draft(doc)
    .then(() => {
      if (rev !== revision) return;
      unsaved = false;
      saveWarning = '';
      $('saved').textContent = 'Enregistré localement';
    })
    .catch((error) => {
      if (rev !== revision) return;
      const warning =
        error instanceof DraftConflict
          ? error.message
          : 'Enregistrement impossible. Exportez vos modifications avant de quitter.';
      $('saved').textContent = 'Non enregistré · exportez le fichier';
      if (saveWarning !== warning) toast(warning, true);
      saveWarning = warning;
    });
}

/**
 * Bound both the number and total length of snapshots, keeping at least one undo step for a
 * large paste.
 */
function remember(stack, state) {
  stack.push(state);
  while (stack.length > 1 && (stack.length > 35 || stack.reduce((sum, v) => sum + v.length, 0) > 12000000))
    stack.shift();
}

/**
 * Treat a multi-cell edit as one action. Restore the entire document if any cell breaks the
 * table limits.
 */
function change(action) {
  const before = JSON.stringify(doc);
  try {
    action();
    checkTable(doc);
  } catch (e) {
    doc = JSON.parse(before);
    toast(e.message, true);
    render();
    return;
  }
  remember(undo, before);
  redo = [];
  persist();
  render();
}

/** Move a document snapshot between undo and redo. Row indexes from the old view may be stale. */
function historyMove(from, to) {
  if (!from.length) return;
  remember(to, JSON.stringify(doc));
  doc = JSON.parse(from.pop());
  resetView();
  persist();
  render();
}
function removeRows(list) {
  confirmDelete(
    'Retirer ' + list.length + ' ligne(s) du tableau local ? Le catalogue ERP restera intact.',
    () =>
      change(() => {
        const ids = new Set(list);
        doc.rows = doc.rows.filter((_, i) => !ids.has(i));
        selected.clear();
      }),
  );
}
function rowAction(r, action) {
  if (action === 'delete') return removeRows([r]);
  if (doc.rows.length >= 3000) return toast('Limite de 3 000 lignes atteinte.', true);
  const position = r + 1;
  change(() => {
    const values = action === 'duplicate' ? [...doc.rows[r]] : blank();
    doc.rows.splice(position, 0, values);
    resetView();
    page = Math.floor(position / size());
  });
  grid.focusCell(position, 0);
}
function render() {
  check = inspect(doc);
  const { issues, missing } = check;
  const count = doc.rows.length;
  const errors = Object.keys(issues).length;
  const query = fold($('search').value.trim());
  active = doc.rows
    .map((_, i) => i)
    .filter((i) => {
      if (filter === 'valid' && (missing.length || issues[i])) return false;
      if (filter === 'invalid' && !issues[i]) return false;
      return !query || doc.rows[i].some((v) => fold(v).includes(query));
    });
  if (sort) {
    const { col, dir } = sort;
    const collator = new Intl.Collator('fr', { numeric: true, sensitivity: 'base' });
    const numeric = [doc.mapping.stock, doc.mapping.price].includes(col);
    const number = (x) => Number(x.replace(/[ €\u00a0\u202f]/g, '').replace(',', '.'));
    active.sort((a, b) => {
      const x = doc.rows[a][col],
        y = doc.rows[b][col];
      const n = numeric ? number(x) - number(y) : NaN;
      return dir * (Number.isFinite(n) ? n : collator.compare(x, y));
    });
  }
  page = Math.min(page, Math.max(0, Math.ceil(active.length / size()) - 1));
  const start = page * size(),
    indices = active.slice(start, start + size());
  grid.render({ ...doc, indices, issues, selected, sort });
  $('range').textContent =
    (indices.length ? start + 1 + '–' + (start + indices.length) : '0') + ' sur ' + active.length;
  $('previous').disabled = page === 0;
  $('next').disabled = start + size() >= active.length;
  $('empty').hidden = !!indices.length;
  $('empty').textContent = count
    ? 'Aucune ligne pour ce filtre.'
    : 'Tableau vide. Ajoutez une ligne ou importez un fichier.';
  $('title').textContent = doc.filename;
  $('demo').hidden = !doc.demo;
  $('dimensions').textContent =
    count +
    ' ligne' +
    (count !== 1 ? 's' : '') +
    ' · ' +
    doc.columns.length +
    ' colonne' +
    (doc.columns.length > 1 ? 's' : '');
  $('sheets').hidden = !sourceFile || doc.sheets.length < 2;
  if (!$('sheets').hidden) {
    $('sheets').replaceChildren(...doc.sheets.map((v, i) => new Option(v, i, false, i === doc.sheet)));
  }
  $('undo').disabled = !undo.length;
  $('redo').disabled = !redo.length;
  filters.forEach((b, i) => {
    b.setAttribute('aria-pressed', String(filter === b.dataset.filter));
    b.querySelector('span').textContent = [count, missing.length ? 0 : count - errors, errors][i];
  });
  $('selection').hidden = !selected.size;
  if (selected.size) {
    $('selection').innerHTML =
      '<strong>' +
      plural(selected.size, 'ligne sélectionnée', 'lignes sélectionnées') +
      '</strong><button id="allVisible">Sélectionner tout le résultat (' +
      active.length +
      ')</button><button id="fill">Modifier en lot</button><button id="remove" class="danger">Supprimer</button><button id="none">Désélectionner</button>';
    $('none').onclick = () => {
      selected.clear();
      render();
    };
    $('allVisible').onclick = () => {
      selected.clear();
      active.forEach((i) => selected.add(i));
      render();
    };
    $('remove').onclick = () => removeRows([...selected]);
    $('fill').onclick = fillRows;
  }
  const msg = missing.length ? 'À associer pour l’ERP — ' + missing.map((f) => fields[f]).join(', ') : '';
  const warning = [msg, ...doc.warnings].filter(Boolean).join(' · ');
  $('notice').hidden = !warning;
  if (warning) {
    $('notice').innerHTML =
      icon('warn') +
      '<span>' +
      esc(warning) +
      '</span><button>' +
      (msg ? 'Associer' : 'Masquer') +
      '</button>';
    $('notice').querySelector('button').onclick = msg
      ? mapColumns
      : () => {
          doc.warnings = [];
          render();
        };
  }
}
function columnOptions(value) {
  return doc.columns
    .map(
      (name, i) =>
        '<option value="' +
        i +
        '" ' +
        (i === value ? 'selected' : '') +
        '>' +
        (i + 1) +
        ' · ' +
        esc(name) +
        '</option>',
    )
    .join('');
}
function fillRows() {
  modal({
    title: 'Modifier ' + selected.size + ' ligne(s)',
    body:
      '<label class="field">Colonne<select id="fillCol">' +
      columnOptions(0) +
      '</select></label><label class="field">Nouvelle valeur<input id="fillValue" maxlength="32000" placeholder="Laissez vide pour effacer"></label>',
    ok: 'Appliquer',
    onOk: () =>
      change(() => selected.forEach((i) => (doc.rows[i][Number($('fillCol').value)] = $('fillValue').value))),
  });
}
function mapColumns() {
  const body =
    '<p>Associez chaque champ à une colonne. Les colonnes libres sont conservées dans le tableau et les exports.</p>' +
    Object.keys(fields)
      .map(
        (f) =>
          '<label class="field">' +
          fields[f] +
          (f === 'category' ? ' (facultatif)' : '') +
          '<select id="map-' +
          f +
          '"><option value="">Non associé</option>' +
          columnOptions(doc.mapping[f]) +
          '</select></label>',
      )
      .join('');
  modal({
    title: 'Correspondance avec l’ERP',
    body,
    ok: 'Enregistrer',
    onOk: () => {
      const mapping = {},
        used = new Set();
      for (const f in fields) {
        const value = $('map-' + f).value;
        if (value !== '' && used.has(value)) throw Error('Chaque colonne ne peut servir qu’une fois.');
        if (value !== '') used.add(value);
        mapping[f] = value === '' ? null : Number(value);
      }
      change(() => {
        doc.mapping = mapping;
        filter = 'all';
      });
    },
  });
}

/**
 * Start a fresh undo history when changing files or worksheets so an undo cannot cross document
 * boundaries.
 */
function switchDoc(next, file) {
  doc = next;
  sourceFile = file;
  undo = [];
  redo = [];
  grid.reset();
  resetView();
  persist();
  render();
}
function replaceDialog(next, title) {
  modal({
    title,
    body: '<p>Le tableau actif et son historique local seront remplacés. Exportez-le d’abord si vous souhaitez le conserver.</p>',
    ok: 'Remplacer',
    onOk: async () => {
      if (next) switchDoc(next, null);
      else {
        await draft(null);
        doc = sample();
        sourceFile = null;
        undo = [];
        redo = [];
        ++revision;
        unsaved = false;
        saveWarning = '';
        grid.reset();
        resetView();
        $('saved').textContent = '';
        render();
      }
    },
  });
}

/** Ignore a slow upload response if the user has left the editor in the meantime. */
async function loadFile(file, sheet = 0, origin = routeVersion) {
  if (!file) throw Error('Sélectionnez un fichier Excel ou CSV.');
  if (file.size > MAX_IMPORT_BYTES) throw Error('Limite de 5 Mio par fichier.');
  const form = new FormData();
  form.set('file', file);
  form.set('sheet', String(sheet));
  const data = await api('import', form);
  if (origin !== routeVersion) return;
  switchDoc(importedDraft(data, file.name), file);
  toast(plural(data.rows.length, 'ligne importée', 'lignes importées') + ' dans le tableau.');
}
function importPicker(file) {
  let choice = file;
  const d = modal({
    title: 'Importer un fichier',
    ok: 'Ouvrir le tableau',
    body:
      '<label class="pick-file">' +
      icon('upload') +
      '<strong>Glissez un fichier ou parcourez votre PC</strong>' +
      '<input type="file" id="file" accept=".xlsx,.xls,.csv"><span id="picked" aria-live="polite"></span>' +
      '<small>CSV, XLSX ou XLS · 5 Mio · 3 000 lignes · 60 colonnes</small></label>' +
      '<div class="examples"><span>Essayer un exemple</span>' +
      '<button class="btn small" type="button" data-example="xlsx" aria-pressed="false">' +
      icon('sheet') +
      ' Excel · 2 feuilles</button>' +
      '<button class="btn small" type="button" data-example="csv" aria-pressed="false">' +
      icon('file') +
      ' CSV</button></div>' +
      '<p>La première ligne donne les noms des colonnes. Vous pourrez changer de feuille après l’ouverture.</p>' +
      '<p>Le tableau actuel sera remplacé. L’ERP ne sera modifié qu’après confirmation.</p>',
    onOk: async () => {
      if (typeof choice !== 'string') return loadFile(choice);
      const origin = routeVersion;
      const name = 'catalogue.' + choice;
      const response = await fetch('/examples/' + name);
      if (!response.ok) throw Error('Exemple indisponible. Ouvrez le fichier depuis le dossier examples.');
      return loadFile(new File([await response.blob()], name), 0, origin);
    },
  });
  const pick = d.querySelector('.pick-file');
  const examples = d.querySelectorAll('[data-example]');
  function choose(f) {
    if (!f) return;
    choice = f;
    $('file').value = '';
    $('picked').textContent = typeof f === 'string' ? 'Exemple · catalogue.' + f : f.name;
    examples.forEach((b) => b.setAttribute('aria-pressed', String(f === b.dataset.example)));
  }
  examples.forEach((b) => (b.onclick = () => choose(b.dataset.example)));
  if (file) choose(file);
  $('file').onchange = (e) => choose(e.target.files[0]);
  pick.ondragover = (e) => {
    e.preventDefault();
    pick.classList.add('drag');
  };
  pick.ondragleave = () => pick.classList.remove('drag');
  pick.ondrop = (e) => {
    e.preventDefault();
    e.stopPropagation();
    pick.classList.remove('drag');
    choose(e.dataTransfer.files[0]);
  };
}
function exportPicker() {
  const ids = [...selected].sort((a, b) => a - b);
  modal({
    title: 'Exporter le tableau',
    ok: 'Télécharger',
    body:
      '<label class="field">Format<select id="format"><option value="xlsx">Excel (.xlsx)</option><option value="csv">CSV UTF-8 (.csv)</option></select></label>' +
      '<label class="field">Lignes<select id="scope"><option value="all">Toutes (' +
      doc.rows.length +
      ')</option><option value="shown">Résultat du filtre, dans l’ordre actuel (' +
      active.length +
      ')</option>' +
      (ids.length ? '<option value="selected">Sélection (' + ids.length + ')</option>' : '') +
      '</select></label>' +
      '<p>La feuille active sera exportée sous forme de valeurs textuelles, avec toutes ses colonnes. Les formules ne seront pas exécutées.</p>',
    onOk: async () => {
      const scope = $('scope').value,
        format = $('format').value;
      const rows = scope === 'all' ? doc.rows : (scope === 'shown' ? active : ids).map((i) => doc.rows[i]);
      const data = await api('export', { columns: doc.columns, rows, format }, true);
      saveBlob(data, doc.filename.replace(/\.(xlsx?|csv)$/i, '') + '-relais.' + format);
      if (data.size > MAX_IMPORT_BYTES) {
        toast('Fichier exporté. Il dépasse 5 Mio et ne pourra pas être rouvert dans Relais.', true);
      }
    },
  });
}
function options() {
  const choices = [
    ['plus', 'Ajouter une colonne', () => change(() => setColumn(doc, doc.columns.length - 1, 'insert'))],
    ['sheet', 'Nouveau tableau', () => replaceDialog(sample(true), 'Créer un tableau vide ?')],
    ['edit', 'Renommer le tableau', rename],
    [
      'filter',
      'Effacer le tri et les filtres',
      () => {
        resetView();
        render();
      },
    ],
    [
      'refresh',
      'Effacer le brouillon et revoir l’exemple',
      () => replaceDialog(null, 'Effacer le brouillon local ?'),
    ],
  ];
  const d = modal({
    title: 'Actions du tableau',
    body: choices
      .map(([i, label]) => '<button type="button" class="option-line">' + icon(i) + esc(label) + '</button>')
      .join(''),
    ok: null,
    cancel: 'Fermer',
  });
  d.querySelectorAll('.option-line').forEach(
    (btn, i) =>
      (btn.onclick = () => {
        d.close();
        choices[i][2]();
      }),
  );
}
function rename() {
  modal({
    title: 'Renommer le tableau',
    body:
      '<label class="field">Nom<input id="rename" maxlength="180" required value="' +
      esc(doc.filename) +
      '"></label>',
    onOk: () => {
      const name = $('rename').value.trim();
      if (!name) throw Error('Saisissez un nom.');
      change(() => (doc.filename = name));
    },
  });
}

/**
 * Preview the exact selection the operator will confirm. A filter alone never narrows the
 * submission.
 */
async function sync() {
  if (check.missing.length) return mapColumns();
  const ids = selected.size ? [...selected] : doc.rows.map((_, i) => i);
  if (!ids.length) return toast('Ajoutez au moins une ligne.', true);
  const errors = ids.filter((i) => check.issues[i]);
  if (errors.length) {
    const d = modal({
      title: 'Corrections nécessaires',
      ok: 'Voir les erreurs',
      body:
        '<p>' +
        plural(errors.length, 'ligne à corriger', 'lignes à corriger') +
        '. Cliquez sur une erreur pour la modifier. Vous pouvez aussi cocher les lignes prêtes pour les envoyer séparément.</p><div class="diff">' +
        errors
          .slice(0, 20)
          .map(
            (i) =>
              '<button type="button" class="jump" data-line="' +
              i +
              '"><span>Ligne ' +
              (i + 1) +
              '<small>' +
              esc(Object.values(check.issues[i]).join(' ')) +
              '</small></span>' +
              icon('right') +
              '</button>',
          )
          .join('') +
        '</div>',
      onOk: () => {
        filter = 'invalid';
        page = 0;
        $('search').value = '';
        render();
      },
    });
    d.querySelectorAll('.jump').forEach(
      (button) =>
        (button.onclick = () => {
          const row = Number(button.dataset.line),
            col = Number(Object.keys(check.issues[row])[0]);
          d.close();
          resetView();
          page = Math.floor(row / size());
          render();
          grid.focusCell(row, col);
          grid.edit();
        }),
    );
    return;
  }
  $('sync').disabled = true;
  const rev = revision,
    chosen = selected.size > 0,
    origin = routeVersion;
  try {
    const { items, online } = await api('overview');
    if (origin !== routeVersion || $('modal').open) return;
    if (!online) throw Error('L’ERP de démonstration ne répond pas.');
    const changedSelection = chosen
      ? selected.size !== ids.length || ids.some((i) => !selected.has(i))
      : selected.size > 0;
    if (grid.editor || rev !== revision || changedSelection)
      throw Error('Tableau ou sélection modifiés. Relancez la prévisualisation.');
    const list = preview(
      ids.map((i) => check.products[i]),
      items,
      doc.mapping.category == null,
    );
    if (list.some((x) => x.status === 'busy'))
      throw Error('Ces références sont déjà en cours de traitement. Consultez le catalogue puis réessayez.');
    const count = (status) => list.filter((x) => x.status === status).length;
    const edits = list.filter((x) => x.status !== 'same');
    const key = crypto.randomUUID();
    const changes = edits
      .slice(0, 40)
      .map(
        ({ row, changes, old }) =>
          '<div><strong>' +
          esc(row.sku) +
          '</strong> · ' +
          esc(row.name) +
          '<small>' +
          (!old
            ? 'Nouvel article'
            : changes.map((f) => esc(fields[f]) + ' — ' + esc(old[f]) + ' → ' + esc(row[f])).join(' · ') ||
              'Réconciliation du catalogue') +
          '</small></div>',
      )
      .join('');
    modal({
      title: 'Synchroniser avec l’ERP local',
      ok: edits.length ? 'Envoyer ' + plural(edits.length, 'article') : null,
      cancel: edits.length ? 'Annuler' : 'Terminer',
      body:
        '<p>' +
        (chosen
          ? 'Sélection de ' + ids.length + ' ligne(s), y compris hors page.'
          : 'Tout le tableau, y compris les lignes masquées par les filtres.') +
        ' Les articles absents de l’import resteront dans l’ERP.</p>' +
        '<div class="review"><div><b>' +
        count('create') +
        '</b>Créations</div><div><b>' +
        count('update') +
        '</b>Modifications</div><div><b>' +
        count('same') +
        '</b>Identiques</div></div>' +
        (edits.length
          ? '<div class="diff">' +
            changes +
            (edits.length > 40 ? '<small>Et ' + (edits.length - 40) + ' autres modifications.</small>' : '') +
            '</div>'
          : '<p>Aucun changement à envoyer.</p>') +
        '<p>Seules les colonnes associées sont transmises. Prix en euros HT, stocks en unités.</p>',
      onOk: async () => {
        if (!edits.length) return;
        const result = await api('batches', {
          key,
          filename: doc.filename,
          rows: edits.map((x) => x.row),
          basis: edits.map((x) => x.basis),
        });
        if (origin !== routeVersion) return;
        selected.clear();
        render();
        location.hash = 'erp';
        toast('Lot n° ' + result.batch + ' enregistré. Suivi dans le catalogue.');
      },
    });
  } catch (e) {
    toast(e.message, true);
  } finally {
    $('sync').disabled = false;
  }
}

$('upload').onclick = () => importPicker();
$('export').onclick = exportPicker;
$('map').onclick = mapColumns;
$('options').onclick = options;
$('title').onclick = rename;
$('sync').onclick = sync;
$('add').onclick = () => rowAction(doc.rows.length - 1, 'insert');
$('undo').onclick = () => historyMove(undo, redo);
$('redo').onclick = () => historyMove(redo, undo);
$('search').oninput = () => {
  page = 0;
  render();
};
$('limit').onchange = () => {
  page = 0;
  render();
};
$('previous').onclick = () => {
  page--;
  render();
  $('grid').scrollTop = 0;
};
$('next').onclick = () => {
  page++;
  render();
  $('grid').scrollTop = 0;
};
$('sheets').onchange = () => {
  const sheet = Number($('sheets').value);
  $('sheets').value = String(doc.sheet);
  modal({
    title: 'Changer de feuille ?',
    body:
      '<p>Les modifications de la feuille actuelle seront remplacées par les valeurs de « ' +
      esc(doc.sheets[sheet]) +
      ' ». Exportez d’abord la feuille si nécessaire.</p>',
    ok: 'Ouvrir la feuille',
    onOk: () => loadFile(sourceFile, sheet),
  });
};
filters.forEach(
  (b) =>
    (b.onclick = () => {
      filter = b.dataset.filter;
      page = 0;
      render();
    }),
);
document.addEventListener('keydown', (e) => {
  if (
    e.defaultPrevented ||
    $('workspace').hidden ||
    $('modal').open ||
    e.target.closest('input,textarea,select,[contenteditable=true]')
  )
    return;
  if ((e.ctrlKey || e.metaKey) && ['y', 'z'].includes(e.key.toLowerCase())) {
    e.preventDefault();
    if (e.shiftKey || e.key.toLowerCase() === 'y') historyMove(redo, undo);
    else historyMove(undo, redo);
  }
});
window.addEventListener('dragover', (e) => {
  if (e.dataTransfer.types.includes('Files')) {
    e.preventDefault();
    if (!$('modal').open && !$('workspace').hidden) $('drop').hidden = false;
  }
});
window.addEventListener('dragleave', (e) => {
  if (!e.relatedTarget) $('drop').hidden = true;
});
window.addEventListener('drop', (e) => {
  e.preventDefault();
  $('drop').hidden = true;
  if (!e.dataTransfer.files.length || $('modal').open || $('workspace').hidden) return;
  importPicker(e.dataTransfer.files[0]);
});
$('help').onclick = () =>
  modal({
    title: 'Utiliser Relais',
    body:
      '<h3>1 · Préparer</h3><p>Glissez un CSV ou un classeur. La détection des colonnes se fait à partir des en-têtes. Contrôlez les associations dans « Associer les colonnes ».</p>' +
      '<h3>2 · Modifier</h3><p>Double-cliquez sur une cellule ou commencez à écrire. Utilisez Entrée, Tab, Ctrl + C, Ctrl + V et Ctrl + Z. Ouvrez les menus des colonnes pour les déplacer ou les renommer. Cochez des lignes pour une modification en lot.</p>' +
      '<h3>3 · Synchroniser</h3><p>Après confirmation, les articles transitent par Kafka. Retrouvez les écarts et l’historique dans le catalogue ERP. BeforeAck teste séparément une interruption réelle sur des colis fictifs.</p>' +
      '<h3>Confidentialité</h3><p>Le dernier tableau est conservé dans ce navigateur, sans le classeur source. Rouvrez le fichier pour accéder aux autres feuilles après rechargement. Le menu … permet d’effacer le brouillon. Les données envoyées à l’ERP restent dans les volumes Docker locaux.</p>',
    ok: 'Compris',
    cancel: null,
  });

/**
 * Dispose of background polling and invalidate outstanding requests before mounting the next
 * screen.
 */
function route() {
  ++routeVersion;
  const key = ['erp', 'beforeack'].includes(location.hash.slice(1)) ? location.hash.slice(1) : 'import';
  if ($('modal').open) $('modal').close();
  cleanup?.();
  cleanup = null;
  $('other').replaceChildren();
  $('workspace').hidden = key !== 'import';
  $('other').hidden = key === 'import';
  document.querySelectorAll('nav a').forEach((a) => {
    if (a.dataset.view === key) a.setAttribute('aria-current', 'page');
    else a.removeAttribute('aria-current');
  });
  document.title =
    'Relais • ' + { import: 'Atelier d’import', erp: 'Catalogue ERP', beforeack: 'BeforeAck' }[key];
  if (key !== 'import') cleanup = (key === 'erp' ? openErp : openLab)($('other'));
  else render();
  window.scrollTo(0, 0);
}
window.addEventListener('hashchange', route);
route();
async function ping() {
  try {
    const { online } = await api('status');
    $('status').className = online ? 'live' : 'off';
    $('status').textContent = online ? 'ERP local connecté' : 'ERP hors ligne';
  } catch {
    $('status').className = 'off';
    $('status').textContent = 'Hors ligne';
  }
}
ping();
setInterval(() => {
  if (!document.hidden) ping();
}, 30000);

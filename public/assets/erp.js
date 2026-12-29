import { api, icon, esc, toast, modal } from './ui.js';
import { previewBasis } from './model.js';

const text = (value) => esc(String(value ?? ''));
const integer = new Intl.NumberFormat('fr-FR');
const money = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });
const date = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'medium' });
const time = new Intl.DateTimeFormat('fr-FR', { timeStyle: 'medium' });
const labels = { sku: 'Référence', name: 'Produit', category: 'Catégorie', price: 'Prix HT', stock: 'Stock' };
const normalize = (value) => String(value).normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
const pending = (item) => ['sent', 'queued'].includes(item.state);
const mismatch = (item, online) => online && item.state === 'done' && item.diff.length > 0;
const stockEditable = (item) => item.state === 'done' && item.actual && item.version === item.actual.version;
const snapshot = (item) => JSON.stringify([item.version, item.expected, item.actual]);
const countAs = (count, noun, plural = noun + 's') =>
  integer.format(count) + ' ' + (Number(count) > 1 ? plural : noun);

function createdAt(value) {
  const parsed = new Date(
    String(value)
      .replace(' ', 'T')
      .replace(/([+-]\d\d)$/, '$1:00'),
  );
  return Number.isNaN(parsed.getTime()) ? text(value) : date.format(parsed);
}

function valueOf(field, value) {
  if (value === undefined || value === null || value === '') return '—';
  if (field === 'price') return money.format(value);
  if (field === 'stock') return integer.format(value);
  return text(value);
}

function status(item, online) {
  if (pending(item)) return ['running', item.state === 'sent' ? 'Publié' : 'En attente', 'clock'];
  if (item.state === 'failed') return ['bad', 'Échec', 'warn'];
  if (item.state === 'obsolete') return ['muted', 'Obsolète', 'history'];
  if (!online) return ['muted', 'Non vérifié', 'clock'];
  if (mismatch(item, online)) return ['drift', item.actual ? 'Écart' : 'Absent', 'warn'];
  return ['ok', 'Conforme', 'check'];
}

function pill([tone, title, symbol]) {
  return `<span class="erp-pill erp-${tone}">${icon(symbol)}${title}</span>`;
}

function batchStatus(batch) {
  if (Number(batch.failed)) return ['bad', 'Échec', 'warn'];
  if (Number(batch.pending)) return ['running', 'En cours', 'clock'];
  if (Number(batch.obsolete)) return ['muted', 'Versions ignorées', 'history'];
  return ['ok', 'Terminé', 'check'];
}

function batchProgress(batch) {
  const completed = batch.total - batch.pending;
  return `<div class="erp-progress">
    <progress max="${text(batch.total)}" value="${text(completed)}" aria-label="Traitements terminés"></progress>
    <span>${integer.format(completed)} / ${integer.format(batch.total)}</span>
  </div>`;
}

function lastBatch(batch) {
  if (!batch) return '';
  return `<button type="button" class="erp-latest" data-action="history">
    <span class="erp-file">${icon('history')}<span>Dernier lot · n° ${text(batch.id)}</span>
      <strong title="${text(batch.filename)}">${text(batch.filename)}</strong></span>
    ${batchProgress(batch)}
    ${pill(batchStatus(batch))}
    ${icon('arrow')}
  </button>`;
}

function comparisonText(item, online) {
  if (!online) return 'Lecture de l’ERP indisponible.';
  if (pending(item)) return 'Le traitement de cette version est en cours.';
  // The ERP may already show the write if the response was lost.
  if (item.state === 'failed') return 'L’ERP n’a pas confirmé cette version.';
  if (item.state === 'obsolete') return 'Cette version a été ignorée au profit d’une version plus récente.';
  return mismatch(item, online)
    ? 'Les valeurs surlignées diffèrent du dernier import.'
    : 'Les données correspondent au dernier import.';
}

function comparison(item, online) {
  const diff = mismatch(item, online);
  const explanation = comparisonText(item, online);
  return `<tr class="erp-details"><td colspan="8">
    <div class="erp-details-head">
      <span><strong>Lot n° ${text(item.batch)} · Version ${text(item.version)}</strong> — ${explanation}</span>
      ${diff ? `<button type="button" class="btn primary" data-action="fix" data-sku="${text(item.expected.sku)}">${icon('refresh')} Corriger cet écart</button>` : ''}
    </div>
    <div class="erp-compare">
      <strong>Champ</strong><strong>Dernier import</strong><strong>ERP local${online && item.actual ? ' · v' + text(item.actual.version) : ''}</strong>
      ${Object.entries(labels)
        .map(
          ([field, label]) => `<span>${label}</span>
        <span>${valueOf(field, item.expected[field])}</span>
        <span class="${diff && item.diff.includes(field) ? 'erp-different' : ''}">${online ? valueOf(field, item.actual?.[field]) : '—'}</span>`,
        )
        .join('')}
    </div>
  </td></tr>`;
}

function historyRows(batches, canRetry) {
  return `<thead><tr><th>Lot et fichier</th><th>Traitement</th><th>Résultats</th><th>Offset Kafka¹</th><th>État</th><th>Action</th></tr></thead>
    <tbody>${batches
      .map(
        (batch) => `<tr>
      <td><strong class="erp-filename">N° ${text(batch.id)} · ${text(batch.filename)}</strong>
        <small>${createdAt(batch.created_at)}</small></td>
      <td>${batchProgress(batch)}</td>
      <td>
        ${countAs(batch.done, 'appliqué')} · ${integer.format(batch.pending)} en cours
        <small>${integer.format(batch.failed)} en échec · ${countAs(batch.obsolete, 'obsolète')}</small>
        ${batch.fault ? `<small class="erp-error">${text(batch.fault)}</small>` : ''}
      </td>
      <td class="erp-code">${text(batch.last_offset ?? '—')}</td>
      <td>${pill(batchStatus(batch))}</td>
      <td>${Number(batch.failed) ? `<button type="button" class="btn" data-action="retry" data-id="${text(batch.id)}" ${canRetry ? '' : 'disabled'}>${icon('refresh')} Relancer</button>` : '—'}</td>
    </tr>`,
      )
      .join('')}</tbody>`;
}

function catalogueRows(items, online, selected, expanded) {
  const canSelect = items.some((item) => mismatch(item, online));
  const all = canSelect && items.every((item) => !mismatch(item, online) || selected.has(item.expected.sku));
  return `<thead><tr>
    <th class="erp-check"><input type="checkbox" aria-label="Sélectionner les écarts de cette page" data-action="select-page" ${all ? 'checked' : ''} ${canSelect ? '' : 'disabled'}></th>
    <th>Produit</th><th>Référence</th><th class="erp-number">Prix HT</th>
    <th class="erp-number">Stock prévu</th><th class="erp-number">Stock ERP</th><th>État</th><th>Comparaison</th>
  </tr></thead><tbody>${items
    .map((item) => {
      const sku = text(item.expected.sku);
      const chosen = selected.has(item.expected.sku);
      const opened = item.expected.sku === expanded;
      const diff = mismatch(item, online);
      const stockDiff = diff && item.diff.includes('stock');
      return `<tr class="${chosen || opened ? 'erp-chosen' : ''}">
      <td class="erp-check"><input type="checkbox" aria-label="Choisir la correction de ${sku}" data-sku="${sku}" data-action="select" ${chosen ? 'checked' : ''} ${diff ? '' : 'disabled'}></td>
      <td><strong class="erp-product" title="${text(item.expected.name)}">${text(item.expected.name)}</strong>
        <small>${text(item.expected.category || 'Sans catégorie')}</small></td>
      <td class="erp-code">${sku}</td>
      <td class="erp-number">${money.format(item.expected.price)}</td>
      <td class="erp-number">${integer.format(item.expected.stock)}</td>
      <td class="erp-number"><span class="erp-stock ${stockDiff ? 'erp-different' : ''}">
        ${online ? valueOf('stock', item.actual?.stock) : '—'}
        ${
          online && stockEditable(item)
            ? `<button type="button" class="erp-icon-btn" data-action="stock" data-sku="${sku}" aria-label="Modifier le stock ERP de ${sku}" title="Modifier le stock dans l’ERP de démonstration">${icon('edit')}</button>`
            : '<span class="erp-spacer"></span>'
        }
      </span></td>
      <td>${pill(status(item, online))}</td>
      <td><button type="button" class="erp-link" aria-expanded="${opened}" aria-label="${opened ? 'Replier' : 'Comparer'} ${sku}" data-action="compare" data-sku="${sku}">
        ${opened ? 'Replier' : 'Comparer'} ${icon('right')}
      </button></td>
    </tr>${opened ? comparison(item, online) : ''}`;
    })
    .join('')}</tbody>`;
}

function empty(noData, history) {
  return noData
    ? `<div class="erp-empty">${icon('box')}<h2>${history ? 'Aucun lot envoyé' : 'Votre catalogue est vide'}</h2>
        <p>Importez un fichier Excel ou CSV, vérifiez les lignes puis envoyez-les à l’ERP local.</p>
        <a class="btn primary" href="#import">${icon('plus')} Importer un fichier</a></div>`
    : `<div class="erp-empty">${icon('search')}<h2>Aucun résultat</h2>
        <button type="button" class="btn" data-action="clear">Effacer les filtres</button></div>`;
}

function services(data) {
  return [
    ['Producteur', data.services.publisher],
    ['Worker', data.services.worker],
    ['ERP local', data.online],
  ]
    .map(
      ([name, ok]) => `<span class="erp-health ${ok ? '' : 'erp-unavailable'}">
      <i aria-hidden="true"></i>${name} · ${ok ? 'actif' : 'sans signal'}
    </span>`,
    )
    .join('');
}

export function openErp(host) {
  host.innerHTML = `<section class="erp-page">
    <div class="page-top">
      <div><h1>Catalogue ERP</h1>
      <p class="sub">Comparez les produits importés avec ceux de l’ERP local.</p></div>
      <button type="button" class="btn primary" data-action="refresh">${icon('refresh')} Actualiser</button>
    </div>
    <div class="erp-notice" hidden role="alert"></div>
    <div class="erp-signals"><div class="erp-services"></div><span class="erp-checked"></span></div>
    <div class="card erp-summary" hidden></div>
    <div class="card erp-main">
      <div class="erp-loading" role="status">Lecture du catalogue…</div>
      <div class="erp-ready" hidden>
        <div class="erp-tabs" role="group" aria-label="Vue ERP">
          <button type="button" data-action="catalogue">${icon('box')} Catalogue <span class="erp-total"></span></button>
          <button type="button" data-action="history">${icon('history')} Historique des lots</button>
        </div>
        <div class="erp-toolbar">
          <label class="erp-query">${icon('search')}<input type="search" aria-label="Rechercher dans la vue en cours" autocomplete="off"></label>
          <select class="erp-filter" aria-label="État des produits">
            <option value="all">Tous les états</option>
            <option value="drift">Écarts</option>
            <option value="ok">Conformes</option>
            <option value="running">En cours</option>
            <option value="bad">Échecs</option>
          </select>
          <button type="button" class="btn erp-drift-filter" data-action="drift-filter"></button>
          <span class="erp-history-limit" hidden>Les 50 derniers lots au maximum</span>
        </div>
        <div class="erp-bulk"></div>
        <div class="erp-scroll" tabindex="0" role="region" aria-label="Résultats défilants">
          <table class="erp-table"></table>
        </div>
        <div class="erp-no-results"></div>
        <div class="erp-pages">
          <span class="erp-range"></span>
          <label>Lignes par page <select class="erp-size"><option>10</option><option>25</option><option>50</option></select></label>
          <button type="button" class="btn" data-action="previous" aria-label="Page précédente">${icon('left')}</button>
          <button type="button" class="btn" data-action="next" aria-label="Page suivante">${icon('right')}</button>
        </div>
      </div>
    </div>
    <p class="erp-hint"></p>
  </section>`;
  const root = host.querySelector('.erp-page');
  const find = (name) => root.querySelector('.erp-' + name);
  const action = (name) => root.querySelector('[data-action="' + name + '"]');
  const search = find('query').querySelector('input');
  const filter = find('filter');
  const selected = new Map();
  const controller = new AbortController();
  const { signal } = controller;
  const queries = { catalogue: '', history: '' };
  const pages = { catalogue: 0, history: 0 };
  const cache = new WeakMap();
  let data,
    failed = false,
    expanded = null,
    view = 'catalogue',
    visible = [],
    timer,
    request = 0;
  const latest = (sku) => data.items.find((item) => item.expected.sku === sku);
  const online = () => data.online && !failed;

  // Keep the search field, open details, scroll offsets and keyboard focus
  // stable while a worker is updating individual rows in the background.
  function patch(target, html) {
    if (html === cache.get(target)) return;
    const focus = target.contains(document.activeElement) ? document.activeElement : null;
    const key = focus?.dataset;
    target.innerHTML = html;
    cache.set(target, html);
    if (key?.action) {
      Array.from(target.querySelectorAll('[data-action]'))
        .find(
          (el) => el.dataset.action === key.action && el.dataset.sku === key.sku && el.dataset.id === key.id,
        )
        ?.focus({ preventScroll: true });
    }
  }

  function paint() {
    if (!data || signal.aborted) return;
    const history = view === 'history';
    const current = history ? data.batches : data.items;
    const q = normalize(queries[view].trim());
    const results = current.filter((row) => {
      if (history) return !q || normalize([row.id, row.filename].join(' ')).includes(q);
      if (filter.value !== 'all' && status(row, online())[0] !== filter.value) return false;
      return (
        !q || normalize([row.expected.sku, row.expected.name, row.expected.category].join(' ')).includes(q)
      );
    });
    const limit = Number(find('size').value);
    const lastPage = Math.max(0, Math.ceil(results.length / limit) - 1);
    pages[view] = Math.max(0, Math.min(lastPage, pages[view]));
    const start = pages[view] * limit;
    visible = results.slice(start, start + limit);
    const count = data.items.filter((item) => mismatch(item, online())).length;

    find('loading').hidden = true;
    find('ready').hidden = false;
    find('summary').hidden = history || !data.batches.length;
    patch(find('summary'), lastBatch(data.batches[0]));
    patch(find('services'), failed ? 'Dernier relevé conservé' : services(data));
    find('total').textContent = integer.format(data.items.length);
    for (const tab of ['catalogue', 'history']) {
      find('tabs')
        .querySelector('[data-action="' + tab + '"]')
        .setAttribute('aria-pressed', String(view === tab));
    }
    search.placeholder = history ? 'Rechercher un lot ou un fichier' : 'Produit, référence ou catégorie';
    filter.hidden = history;
    find('history-limit').hidden = !history;
    const drift = action('drift-filter');
    drift.hidden = history;
    drift.disabled = !online() && filter.value !== 'drift';
    drift.setAttribute('aria-pressed', String(filter.value === 'drift'));
    patch(
      drift,
      icon('filter') +
        (online() ? ` ${integer.format(count)} écart${count > 1 ? 's' : ''}` : ' Écarts non vérifiés'),
    );
    patch(
      find('bulk'),
      !history && selected.size
        ? `
      <strong>${countAs(selected.size, 'produit')} dans la sélection · toutes pages confondues</strong>
      <button type="button" class="erp-link" data-action="deselect">Désélectionner</button>
      <button type="button" class="btn primary" data-action="fix-all" ${online() ? '' : 'disabled'}>${icon('refresh')} Corriger la sélection</button>`
        : '',
    );

    find('scroll').hidden = !visible.length;
    find('pages').hidden = !visible.length;
    const table = find('table');
    table.dataset.view = history ? 'history' : 'catalogue';
    patch(
      table,
      !visible.length
        ? ''
        : history
          ? historyRows(visible, !failed)
          : catalogueRows(visible, online(), selected, expanded),
    );
    const check = action('select-page');
    if (check)
      check.indeterminate = !check.checked && visible.some((item) => selected.has(item.expected.sku));
    patch(find('no-results'), visible.length ? '' : empty(!current.length, history));
    find('range').textContent =
      `${integer.format(start + 1)}–${integer.format(start + visible.length)} sur ${integer.format(results.length)}`;
    action('previous').disabled = pages[view] === 0;
    action('next').disabled = pages[view] === lastPage;
    find('hint').textContent = history
      ? '¹ Plus grand offset observé pour le lot sur le topic relais-products. Une version obsolète est ignorée pour protéger une version plus récente.'
      : 'Pour tester un écart, modifiez le stock ERP avec le crayon. La correction réapplique les valeurs du dernier import via Kafka.';
  }

  /**
   * A manual refresh may overtake a scheduled poll. Only the latest response can repaint the
   * catalogue.
   */
  async function refresh(manual = false) {
    if (signal.aborted) return;
    clearTimeout(timer);
    const token = ++request;
    if (manual) action('refresh').disabled = true;
    try {
      const next = await api('overview');
      if (signal.aborted || token !== request) return;
      failed = false;
      data = next;
      if (data.online && selected.size) {
        const valid = new Map(
          data.items
            .filter((item) => mismatch(item, true))
            .map((item) => [item.expected.sku, snapshot(item)]),
        );
        for (const [sku, version] of selected) if (version !== valid.get(sku)) selected.delete(sku);
      }
      find('checked').textContent = 'Lecture à ' + time.format(new Date());
      find('notice').hidden = data.online;
      find('notice').textContent = data.online
        ? ''
        : 'L’ERP local est indisponible. La comparaison et les corrections sont suspendues.';
      paint();
    } catch (error) {
      if (signal.aborted || token !== request) return;
      failed = true;
      find('notice').textContent = 'Actualisation impossible. ' + error.message;
      find('notice').hidden = false;
      if (!data) find('loading').textContent = 'Nouvelle tentative automatique dans quelques secondes.';
      else paint();
    } finally {
      if (!signal.aborted && token === request) {
        action('refresh').disabled = false;
        const busy = data?.batches.some((batch) => Number(batch.pending));
        timer = setTimeout(refresh, failed ? 12000 : busy ? 1800 : 8000);
      }
    }
  }

  /**
   * Send the quantity that was on screen along with the proposed value to detect concurrent
   * corrections.
   */
  function changeStock(item) {
    if (!online() || !stockEditable(item)) return;
    const { sku, stock } = item.actual;
    const proposal = stock >= 99999999 ? stock - 1 : stock + 1;
    modal({
      title: 'Modifier le stock ERP',
      body: `<p><strong>${text(item.expected.name)} · ${text(sku)}</strong></p>
        <p>Cette simulation modifie le stock du produit dans l’ERP local uniquement. Le dernier import reste inchangé.</p>
        <p>Stock actuel dans l’ERP · <strong>${integer.format(stock)}</strong><br>
        Stock prévu par l’import · <strong>${integer.format(item.expected.stock)}</strong></p>
        <label class="erp-stock-input">Nouveau stock ERP
          <input type="number" inputmode="numeric" name="stock" min="0" max="99999999" step="1" required value="${proposal}">
        </label>`,
      ok: 'Confirmer la modification',
      onOk: async (dialog) => {
        const value = dialog.querySelector('[name="stock"]').value;
        if (!/^\d{1,8}$/.test(value)) throw new Error('Saisissez un entier entre 0 et 99 999 999.');
        if (Number(value) === stock) throw new Error('Le stock saisi est identique au stock actuel.');
        if (signal.aborted) return;
        await api('drift', { sku, stock: Number(value), version: Number(item.version), previous: stock });
        expanded = sku;
        if (filter.value === 'ok') filter.value = 'all';
        toast('Stock de ' + sku + ' modifié dans l’ERP local.');
        await refresh();
      },
    });
  }

  /**
   * Keep one request key for the confirmation dialog so submitting it twice cannot create two
   * batches.
   */
  function fix(items) {
    if (!online() || !items.length || items.some((item) => !mismatch(item, true))) return;
    const key = crypto.randomUUID();
    const filename =
      items.length === 1
        ? 'Correction ERP · ' + items[0].expected.sku
        : 'Correction ERP · ' + items.length + ' produits';
    modal({
      title: items.length === 1 ? 'Corriger cet écart' : 'Corriger les écarts sélectionnés',
      body: `<p>Un nouveau lot réappliquera les données du dernier import. Les valeurs suivantes seront remplacées dans l’ERP local.</p>
        <div class="erp-changes">${items
          .map(
            (item) => `<section>
          <strong>${text(item.expected.sku)} · ${text(item.expected.name)}</strong>
          ${item.diff.map((k) => `<div>${text(labels[k])} · ${valueOf(k, item.actual?.[k])} → <b>${valueOf(k, item.expected[k])}</b></div>`).join('')}
        </section>`,
          )
          .join('')}</div>`,
      ok: 'Envoyer la correction',
      onOk: async () => {
        if (signal.aborted) return;
        const basis = items.map(previewBasis);
        const result = await api('batches', {
          rows: items.map((item) => item.expected),
          filename,
          key,
          basis,
        });
        for (const item of items) selected.delete(item.expected.sku);
        toast('Lot de correction n° ' + result.batch + ' envoyé.');
        await refresh();
      },
    });
  }

  /** Let the server decide which failed deliveries are still current when the operator confirms. */
  function retry(id) {
    const batch = data.batches.find((row) => Number(row.id) === id);
    if (failed || !Number(batch?.failed)) return;
    modal({
      title: 'Relancer les traitements en échec',
      body: `<p>Lot n° ${text(id)} · ${text(batch.filename)}</p>
        <p>${Number(batch.failed) === 1 ? 'Seule la ligne en échec sera remise en file.' : 'Seules les ' + integer.format(batch.failed) + ' lignes en échec seront remises en file.'} Les produits déjà appliqués seront conservés.</p>`,
      ok: 'Relancer',
      onOk: async () => {
        const result = await api('retry', { batch: id });
        const retried = result.count ? countAs(result.count, 'traitement') + ' remis en file.' : '';
        const obsolete = result.obsolete
          ? countAs(result.obsolete, 'version dépassée ignorée', 'versions dépassées ignorées') + '.'
          : '';
        toast([retried, obsolete].filter(Boolean).join(' ') || 'Ce lot ne comporte plus d’échec.');
        await refresh();
      },
    });
  }

  function selectItem(item, checked) {
    if (!mismatch(item, online())) return;
    if (checked) selected.set(item.expected.sku, snapshot(item));
    else selected.delete(item.expected.sku);
  }

  function repaint(resetPage = false) {
    if (resetPage) pages[view] = 0;
    find('scroll').scrollTop = 0;
    find('scroll').scrollLeft = 0;
    paint();
  }

  search.oninput = () => {
    queries[view] = search.value;
    repaint(true);
  };
  filter.onchange = () => repaint(true);
  find('size').onchange = () => {
    pages.history = pages.catalogue = 0;
    repaint();
  };
  root.addEventListener(
    'change',
    (e) => {
      const { action, sku } = e.target.dataset;
      if (action === 'select') selectItem(latest(sku), e.target.checked);
      else if (action === 'select-page') visible.forEach((item) => selectItem(item, e.target.checked));
      else return;
      paint();
    },
    { signal },
  );
  root.addEventListener(
    'click',
    (e) => {
      const button = e.target.closest('button[data-action]');
      if (!button) return;
      const { action, sku, id } = button.dataset;
      switch (action) {
        case 'refresh':
          refresh(true);
          break;
        case 'catalogue':
        case 'history':
          view = action;
          search.value = queries[view];
          repaint();
          break;
        case 'clear':
          queries[view] = search.value = '';
          if (view === 'catalogue') filter.value = 'all';
          repaint(true);
          break;
        case 'previous':
          pages[view]--;
          repaint();
          break;
        case 'next':
          pages[view]++;
          repaint();
          break;
        case 'compare':
          expanded = expanded === sku ? null : sku;
          paint();
          break;
        case 'drift-filter':
          filter.value = filter.value === 'drift' ? 'all' : 'drift';
          repaint(true);
          break;
        case 'deselect':
          selected.clear();
          paint();
          break;
        case 'stock':
          changeStock(latest(sku));
          break;
        case 'fix':
          fix([latest(sku)]);
          break;
        case 'fix-all':
          fix(data.items.filter((item) => selected.has(item.expected.sku)));
          break;
        case 'retry':
          retry(Number(id));
          break;
      }
    },
    { signal },
  );
  refresh();
  return () => {
    controller.abort();
    clearTimeout(timer);
    search.oninput = filter.onchange = find('size').onchange = null;
  };
}

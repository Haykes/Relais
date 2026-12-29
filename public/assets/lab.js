import { api, esc, icon, saveBlob, toast } from './ui.js';

const safe = (value) => esc(String(value ?? '—'));
const dateFormat = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'medium', timeStyle: 'medium' });
const seconds = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 });

function measured(value, noun) {
  return Number.isInteger(value) ? `${value} ${noun}${value > 1 ? 's' : ''}` : 'Non mesuré';
}

/** An interrupted measurement is inconclusive, even when the last visible counter looks correct. */
function outcome(item) {
  if (item.status === 'passed') return ['good', 'check', 'Achat unique'];
  if (item.status === 'duplicate') return ['bad', 'warn', 'Doublon détecté'];
  if (item.status === 'failed') return ['bad', 'close', 'Achat incorrect'];
  return ['neutral', 'warn', 'Non concluant'];
}

// Draw one label per observed purchase. The bars are decorative.
function labels(count) {
  if (![1, 2].includes(count)) return '';
  const label = '<span class="ba-ticket"><b>P-42</b><i></i></span>';
  return `<div class="ba-tickets" aria-hidden="true">${label.repeat(count)}</div>`;
}

function comparison(item) {
  const [tone, symbol, verdict] = outcome(item);
  const old = item.id === 'legacy';
  const complete = item.status !== 'inconclusive';
  return `<section class="card ba-case ba-${tone}">
    <div class="ba-line">
      <h2>${safe(item.label)}</h2>
      <span class="ba-pill">${icon(symbol)}${verdict}</span>
    </div>
    <p class="ba-caption">${old ? 'Nouvelle clé à chaque tentative' : 'Même clé pour la même opération'}</p>
    ${
      complete
        ? `<div class="ba-outcome">
        <div>
          <div class="ba-figure">${safe(measured(item.purchases, 'achat'))}</div>
          <div class="ba-meta">${safe(measured(item.calls, 'appel'))} au transporteur pour P-42</div>
        </div>
        ${labels(item.purchases)}
      </div>
      <div class="ba-line ba-control">
        <span>${icon('box')} Colis témoin P-43</span>
        <b>${safe(measured(item.secondPurchases, 'achat'))}</b>
      </div>`
        : `<p class="ba-interrupted">${safe(item.detail)}</p>`
    }
  </section>`;
}

function timeline(item) {
  const steps = {
    publish: ['box', 'Publication'],
    purchase: ['check', 'Premier achat'],
    crash: ['bolt', 'Coupure'],
    replay: ['refresh', 'Relecture'],
    second: ['box', 'Second colis'],
    error: ['warn', 'Interruption du test'],
  };
  return `<ol class="ba-flow">${item.events
    .map((event) => {
      const [symbol, title] = Object.hasOwn(steps, event.step) ? steps[event.step] : ['clock', 'Événement'];
      const state = event.step === 'crash' ? 'ba-cut' : event.step === 'error' ? 'ba-alert' : '';
      return `<li class="${state}">
      <span class="ba-node">${icon(symbol)}</span>
      <div><h3>${title}</h3><p>${safe(event.label)}</p></div>
    </li>`;
    })
    .join('')}</ol>`;
}

/**
 * Show the broker coordinates and process IDs behind the verdict so a replay can be checked
 * independently.
 */
function proof(item, report) {
  const entries = [
    ['Essai', report.runId],
    ['Topic', item.topic],
    ['Groupe de consommateurs', item.group],
    ['Partition', item.partition],
    ['Premier worker · PID', item.firstPid],
    ['Remplaçant · PID', item.restartPid],
    ['Coupure confirmée', item.crashConfirmed ? 'Oui' : 'Non'],
    ['Offset initial', item.offset],
    ['Offset relu', item.replayedOffset],
    ['Prochain offset après P-42', item.committedOffset],
    ['Prochain offset après P-43', item.finalOffset],
    ['Appels HTTP pour P-42', item.calls],
    ['Appels HTTP pour P-43', item.secondCalls],
  ];
  return `<dl class="ba-proof">${entries
    .map(([key, value]) => `<div><dt>${key}</dt><dd>${safe(value)}</dd></div>`)
    .join('')}</dl>`;
}

function emptyState() {
  return `<section class="card ba-empty">
    <div class="ba-splash" aria-hidden="true">${icon('flask')}</div>
    <h2>Un colis, combien d’étiquettes achetées ?</h2>
    <p>Le transporteur accepte un achat. Le worker s’arrête juste avant de confirmer le traitement à Kafka.
      Un autre worker prend le relais et relit le message.</p>
    <div class="ba-experiment">
      <span>${icon('refresh')} Comparer deux stratégies de reprise</span>
      <span>${icon('box')} Vérifier aussi un deuxième colis</span>
    </div>
  </section>`;
}

function reportView(report) {
  const valid = report.ok;
  const unfinished = report.cases.some((item) => item.status === 'inconclusive');
  const summary = valid ? 'Reprise validée' : unfinished ? 'Essai non concluant' : 'Vérification en échec';
  const finished = Date.parse(report.finishedAt);
  return `<section aria-label="Dernier essai terminé">
    <div class="ba-summary">
      <h2 class="${valid ? 'ba-good' : 'ba-bad'}">${icon(valid ? 'check' : 'warn')}${summary}</h2>
      <span class="ba-meta">${Number.isFinite(finished) ? dateFormat.format(finished) : ''}</span>
      <span class="ba-meta">${icon('clock')}${seconds.format(report.durationMs / 1000)} s</span>
    </div>
    ${report.error ? `<p class="ba-note ba-alert">${safe(report.error)}</p>` : ''}
    <div class="ba-pair">${report.cases.map(comparison).join('')}</div>
    <section class="card ba-log">
      <div class="ba-line">
        <h2>Chronologie du test</h2>
        <div class="ba-switch" role="group" aria-label="Version à examiner">
          ${report.cases
            .map(
              (item) => `<button type="button" class="ba-choice" data-ba-case="${safe(item.id)}"
            aria-pressed="false">${safe(item.label)}</button>`,
            )
            .join('')}
        </div>
      </div>
      <div data-ba-flow></div>
      <details class="ba-details">
        <summary>Preuves Kafka et processus <span>${icon('arrow')}</span></summary>
        <div data-ba-proof></div>
      </details>
    </section>
  </section>`;
}

function elapsed(since) {
  const value = Date.parse(since);
  if (!Number.isFinite(value)) return '';
  const time = Math.max(0, Math.floor((Date.now() - value) / 1000));
  return ` · ${time} s`;
}

export function openLab(host) {
  let state = null;
  let previousId;
  let previousNotice = '';
  let selected = 'fixed';
  let disposed = false;
  let sending = false;
  let timer;
  let requestId = 0;

  host.innerHTML = `<div class="ba-lab">
    <div class="page-top ba-top">
      <div>
        <div class="ba-heading"><h1>BeforeAck</h1><span class="ba-live" data-ba-live>Connexion…</span></div>
        <p class="sub">Vérifiez que la reprise après une panne évite les doubles achats.</p>
      </div>
      <div class="ba-actions">
        <button type="button" class="btn" data-ba-download hidden>${icon('download')} Rapport JSON</button>
        <button type="button" class="btn primary" data-ba-run disabled>${icon('play')} Lancer un test</button>
      </div>
    </div>
    <div data-ba-status role="status"></div>
    <div data-ba-view><p class="ba-meta">Lecture du dernier rapport…</p></div>
    <p class="ba-foot">${icon('flask')} Kafka et les workers sont réels. Le transporteur est simulé en local, sans achat ni modification de l’ERP.</p>
  </div>`;

  const lab = host.querySelector('.ba-lab');
  const find = (selector) => lab.querySelector(selector);
  const live = find('[data-ba-live]');
  const run = find('[data-ba-run]');
  const download = find('[data-ba-download]');
  const view = find('[data-ba-view]');
  const status = find('[data-ba-status]');

  function selectCase(id) {
    const cases = state?.report?.cases;
    if (!cases?.length) return;
    const item = cases.find((entry) => entry.id === id) || cases[0];
    selected = item.id;
    lab.querySelectorAll('[data-ba-case]').forEach((button) => {
      button.setAttribute('aria-pressed', String(button.dataset.baCase === selected));
    });
    find('[data-ba-flow]').innerHTML = timeline(item);
    find('[data-ba-proof]').innerHTML = proof(item, state.report);
  }

  function update(error = null) {
    const report = state?.report ?? null;
    const busy = state?.busy || sending;
    const online = state?.online && !error;
    live.dataset.online = String(!!online);
    live.textContent = online ? 'Laboratoire en ligne' : 'Laboratoire indisponible';
    run.disabled = !online || !!busy;
    run.innerHTML = busy
      ? `${icon('clock')} Test en cours`
      : `${icon('play')} ${report ? 'Relancer le test' : 'Lancer un test'}`;
    download.hidden = !report;

    let notice = '';
    if (error || (!busy && state?.error)) {
      notice = `<div class="ba-note ba-alert">${icon('warn')}<span>${safe(error || state.error)}
        ${report ? 'Le dernier rapport disponible reste affiché.' : ''}</span>
        <button type="button" data-ba-retry class="btn">${icon('refresh')} Actualiser</button></div>`;
    } else if (!online) {
      notice = `<div class="ba-note ba-alert">${icon('warn')} Le service BeforeAck ne répond pas.
        ${state?.busy ? 'Le test est en attente.' : 'Vérifiez que le conteneur beforeack est démarré.'}</div>`;
    } else if (busy) {
      notice = `<div class="ba-note ba-busy">${icon('clock')}<span>
        <b>Test de reprise en cours<span data-ba-duration></span></b>
        ${report ? 'Le rapport précédent reste visible pendant la vérification.' : 'Le rapport apparaîtra dès la fin des deux essais.'}
      </span></div>`;
    }
    if (previousNotice !== notice) {
      previousNotice = notice;
      status.innerHTML = notice;
    }
    const duration = find('[data-ba-duration]');
    if (duration) duration.textContent = elapsed(state?.since);

    const key = report?.runId ?? null;
    if (key === previousId) return;
    previousId = key;
    view.innerHTML = report ? reportView(report) : emptyState();
    if (report) selectCase(selected);
  }

  /**
   * Schedule only on an explicit click. Subsequent polls read the status of the experiment
   * already in progress.
   */
  async function load(schedule = false) {
    clearTimeout(timer);
    const current = ++requestId;
    if (schedule) {
      sending = true;
      update();
    }
    try {
      const result = await (schedule ? api('beforeack', {}) : api('beforeack'));
      if (disposed || current !== requestId) return;
      sending = false;
      state = result;
      update();
    } catch (error) {
      if (disposed || current !== requestId) return;
      sending = false;
      update(error.message || 'Impossible de joindre le laboratoire.');
    } finally {
      if (!disposed && current === requestId) {
        timer = setTimeout(load, state?.busy ? 1200 : state?.online ? 10000 : 4000);
      }
    }
  }

  function onClick(event) {
    const button = event.target.closest('button');
    if (!button || button.disabled) return;
    if (button === run && !sending && !state?.busy) load(true);
    if (button.hasAttribute('data-ba-retry')) load();
    if (button.dataset.baCase) selectCase(button.dataset.baCase);
    if (button === download && state?.report) {
      const file = new Blob([JSON.stringify(state.report, null, 2)], { type: 'application/json' });
      saveBlob(file, `beforeack-${state.report.runId}.json`);
      toast('Téléchargement du rapport lancé.');
    }
  }

  lab.addEventListener('click', onClick);
  load();
  return () => {
    disposed = true;
    clearTimeout(timer);
    lab.removeEventListener('click', onClick);
  };
}

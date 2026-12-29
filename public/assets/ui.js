const paths = {
  valid: 'M12 2.5a9.5 9.5 0 1 1 0 19 9.5 9.5 0 1 1 0-19M8 12l2.8 3L16 9',
  sheet: 'M3 4H21V20H3Z M3 9H21 M3 14.5H21 M9 9V20',
  database: 'M4 6a8 3.5 0 1 0 16 0 8 3.5 0 1 0-16 0 M4 6v12a8 3.5 0 0 0 16 0V6M4 12a8 3.5 0 0 0 16 0',
  flask: 'M9 3h6M10 3v7L4 19q-1 2 2 2h12q3 0 2-2l-6-9V3M8 14h8',
  check: 'M5 12l5 5L20 7',
  close: 'M6 6l12 12M6 18 18 6',
  warn: 'M11 4Q12 2 13 4l9 15q1 2-2 2H4q-3 0-2-2ZM12 10v4m0 3v.1',
  clock: 'M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18M12 7v5l3 2',
  help: 'M12 2.5a9.5 9.5 0 1 1 0 19 9.5 9.5 0 1 1 0-19M9.5 9a2.6 2.6 0 1 1 4.1 2.1Q12 12 12 13.6m0 3.1v.2',
  arrow: 'M4 12h16m-6-6 6 6-6 6',
  left: 'M15 6l-6 6 6 6',
  right: 'M9 6l6 6-6 6',
  download: 'M4 15v4q0 1 1 1h14q1 0 1-1v-4M12 3v12m-5-5 5 5 5-5',
  upload: 'M4 15v4q0 1 1 1h14q1 0 1-1v-4M12 15V3m-5 5 5-5 5 5',
  bolt: 'M13 2 4 14h7l-1 8 10-13h-8Z',
  box: 'M3 7l9-5 9 5v10l-9 5-9-5ZM3 7l9 5 9-5m-9 5v10M7.5 4.5l9 5',
  refresh: 'M20 6v6h-6M4 18v-6h6M20 11a8 8 0 0 0-14-4M4 13a8 8 0 0 0 14 4',
  search: 'M10.5 3.5a7 7 0 1 1 0 14 7 7 0 1 1 0-14M16 16l5 5',
  plus: 'M4 12h16M12 4v16',
  edit: 'M16 4l4 4M4 16 17 3q1-1 2 0l2 2q1 1 0 2L8 20l-5 1Z',
  history: 'M3 5v6h6M3 11a9 9 0 1 1 2 7M12 7v5l3 2',
  filter: 'M3 4h18l-7 9v6l-4 2v-8Z',
  file: 'M6 2.5h8l5 5v13q0 1-1 1H6q-1 0-1-1v-17q0-1 1-1ZM14 3v5h5M8 12h8v6H8zM8 15h8M11.5 12v6',
  link: 'M4 3h16q1 0 1 1v16q0 1-1 1H4q-1 0-1-1V4q0-1 1-1ZM9 3v18M15 3v18',
  undo: 'M9 6l-5 5 5 5M4 11h10q6 0 6 7',
  redo: 'M15 6l5 5-5 5M20 11H10q-6 0-6 7',
  more: 'M5 12h.2M12 12h.2M19 12h.2',
  play: 'M6 4v16l13-8Z',
  lock: 'M6 10h12q2 0 2 2v7q0 2-2 2H6q-2 0-2-2v-7q0-2 2-2ZM8 10V7a4 4 0 0 1 8 0v3M12 14v3',
};
export const icon = (name) =>
  '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' +
  (name === 'more' ? 3.5 : 1.75) +
  '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' +
  (paths[name] || '') +
  '"/></svg>';
export const esc = (value) =>
  String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
export const $ = (id) => document.getElementById(id);

/**
 * Use JSON for commands and leave multipart boundaries to the browser on file uploads. Failed
 * downloads still return JSON errors.
 */
export async function api(path, data, download = false) {
  const cfg = data === undefined ? {} : { method: 'POST', headers: { 'X-Relais': '1' }, body: data };
  if (data !== undefined && !(data instanceof FormData)) {
    cfg.headers['Content-Type'] = 'application/json';
    cfg.body = JSON.stringify(data);
  }
  let res;
  try {
    res = await fetch('/api/' + path, cfg);
  } catch {
    throw Error('Serveur inaccessible. Vérifiez que Docker est démarré.');
  }
  if (res.ok && download) return res.blob();
  const body = await res.json().catch(() => null);
  if (!res.ok || !body)
    throw Error(body?.error || 'Le serveur ne peut pas traiter la demande (' + res.status + ').');
  return body;
}
let timer;
export function toast(message, error = false) {
  const t = $('toast');
  t.className = error ? 'error' : '';
  t.textContent = message;
  t.hidden = false;
  clearTimeout(timer);
  timer = setTimeout(
    () => {
      t.hidden = true;
    },
    error ? 6400 : 3800,
  );
}

/**
 * The caller supplies markup for the dialog body. Escape file names and cell values before
 * interpolating them.
 */
export function modal({ title, body, ok = 'Valider', cancel = 'Annuler', onOk }) {
  const d = $('modal');
  if (d.open) d.close();
  d.innerHTML =
    '<form><div class="modal-head"><h2 id="dialogTitle">' +
    esc(title) +
    '</h2><button class="tool" type="button" aria-label="Fermer" data-close>' +
    icon('close') +
    '</button></div><div class="modal-body">' +
    body +
    '<p class="modal-error" role="alert"></p></div><div class="modal-foot">' +
    (cancel ? '<button type="button" class="btn" data-close>' + esc(cancel) + '</button>' : '') +
    (ok ? '<button class="btn primary" type="submit">' + esc(ok) + '</button>' : '') +
    '</div></form>';
  d.setAttribute('aria-labelledby', 'dialogTitle');
  d.querySelectorAll('[data-close]').forEach((b) => (b.onclick = () => d.close()));
  const form = d.querySelector('form');
  let busy = false;
  d.oncancel = (e) => {
    if (busy) e.preventDefault();
  };
  form.onsubmit = async (e) => {
    e.preventDefault();
    if (busy || !ok) return;
    busy = true;
    const controls = form.querySelectorAll('.modal-head button,.modal-foot button');
    controls.forEach((b) => (b.disabled = true));
    try {
      const answer = await onOk?.(d);
      if (answer !== false && form.isConnected) d.close();
    } catch (err) {
      form.querySelector('.modal-error').textContent = err.message;
    } finally {
      busy = false;
      controls.forEach((b) => (b.disabled = false));
    }
  };
  d.showModal();
  return d;
}
export function saveBlob(blob, name) {
  const url = URL.createObjectURL(blob),
    a = document.createElement('a');
  a.href = url;
  a.download = name;
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 20000);
}

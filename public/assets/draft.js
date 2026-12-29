import { checkDraft } from './model.js';

let database;

/**
 * Share the connection across saves. Drop the cached promise after a failure so a later edit
 * can reconnect.
 */
function connect() {
  return (database ??= new Promise((resolve, reject) => {
    const request = indexedDB.open('relais-local', 1);
    request.onupgradeneeded = () => request.result.createObjectStore('drafts');
    request.onerror = () => reject(request.error);
    request.onsuccess = () => {
      const db = request.result;
      db.onversionchange = () => {
        db.close();
        database = null;
      };
      db.onclose = () => {
        database = null;
      };
      resolve(db);
    };
  }).catch((error) => {
    database = null;
    throw error;
  }));
}

export class DraftConflict extends Error {
  constructor() {
    super('Brouillon modifié dans un autre onglet. Exportez votre tableau avant de recharger la page.');
  }
}

export function importedDraft(table, filename) {
  const next = { ...table, filename, demo: false };
  // Numbering blank or duplicate titles can increase the byte count. Check that the sheet can be
  // reopened before replacing the current document and its undo history.
  checkDraft(next);
  return next;
}

// Compare the last revision seen by this tab and write both keys in the same transaction. A second
// tab must never overwrite a newer draft.
export function createDraftStore(open = connect) {
  let revision;
  return async function draft(data) {
    // Snapshot the rows before opening IndexedDB. The user can keep typing while the connection
    // opens, even if a subsequent edit fails validation.
    const snapshot = data == null ? data : structuredClone(data);
    const db = await open();
    const reading = snapshot === undefined;
    return new Promise((resolve, reject) => {
      const tx = db.transaction('drafts', reading ? 'readonly' : 'readwrite');
      const store = tx.objectStore('drafts');
      const version = store.get('revision');
      const current = reading ? store.get('current') : null;
      let next;
      version.onsuccess = () => {
        const found = version.result ?? 0;
        if (reading) {
          next = found;
          return;
        }
        if (revision === undefined || revision !== found) {
          reject(revision === undefined ? Error('Brouillon initial inaccessible.') : new DraftConflict());
          tx.abort();
          return;
        }
        next = found + 1;
        if (snapshot === null) store.delete('current');
        else store.put(snapshot, 'current');
        // Keep the revision after deletion so a stale tab cannot resurrect the draft.
        store.put(next, 'revision');
      };
      tx.oncomplete = () => {
        try {
          if (current?.result !== undefined) checkDraft(current.result);
          revision = next;
          resolve(current?.result);
        } catch (error) {
          reject(error);
        }
      };
      tx.onabort = () => reject(tx.error ?? Error('Enregistrement local interrompu.'));
    });
  };
}

export const draft = createDraftStore();

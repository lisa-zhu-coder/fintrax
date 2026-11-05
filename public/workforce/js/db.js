/**
 * IndexedDB Workforce — cola e identidad de dispositivo.
 * No almacena PIN ni secretos de servidor.
 */
(function (global) {
  const DB_NAME = 'fintrax_workforce_v1';
  const DB_VERSION = 1;
  const STORES = ['meta', 'auth', 'pending_events', 'confirmed_events', 'conflicts', 'workday_state', 'sync_meta'];

  function openDb() {
    return new Promise((resolve, reject) => {
      const req = indexedDB.open(DB_NAME, DB_VERSION);
      req.onupgradeneeded = () => {
        const db = req.result;
        STORES.forEach((name) => {
          if (!db.objectStoreNames.contains(name)) {
            db.createObjectStore(name, { keyPath: 'id' });
          }
        });
      };
      req.onsuccess = () => resolve(req.result);
      req.onerror = () => reject(req.error || new Error('IndexedDB open failed'));
    });
  }

  function txDone(tx) {
    return new Promise((resolve, reject) => {
      tx.oncomplete = () => resolve(true);
      tx.onabort = () => reject(tx.error || new Error('IndexedDB transaction aborted'));
      tx.onerror = () => reject(tx.error || new Error('IndexedDB transaction error'));
    });
  }

  async function put(store, record) {
    const db = await openDb();
    const tx = db.transaction(store, 'readwrite');
    tx.objectStore(store).put(record);
    await txDone(tx);
    db.close();
  }

  async function get(store, id) {
    const db = await openDb();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(store, 'readonly');
      const req = tx.objectStore(store).get(id);
      req.onsuccess = () => {
        db.close();
        resolve(req.result || null);
      };
      req.onerror = () => {
        db.close();
        reject(req.error);
      };
    });
  }

  async function getAll(store) {
    const db = await openDb();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(store, 'readonly');
      const req = tx.objectStore(store).getAll();
      req.onsuccess = () => {
        db.close();
        resolve(req.result || []);
      };
      req.onerror = () => {
        db.close();
        reject(req.error);
      };
    });
  }

  async function del(store, id) {
    const db = await openDb();
    const tx = db.transaction(store, 'readwrite');
    tx.objectStore(store).delete(id);
    await txDone(tx);
    db.close();
  }

  async function requestPersistentStorage() {
    try {
      if (!navigator.storage?.persist) return { supported: false, persisted: false };
      const persisted = await navigator.storage.persist();
      return { supported: true, persisted: !!persisted };
    } catch (e) {
      return { supported: true, persisted: false, error: String(e) };
    }
  }

  async function saveAuth(token, device) {
    await put('auth', { id: 'device', token, device, saved_at: new Date().toISOString() });
  }

  async function loadAuth() {
    return get('auth', 'device');
  }

  async function clearAuth() {
    await del('auth', 'device');
  }

  async function nextSequence() {
    const meta = (await get('meta', 'device_sequence')) || { id: 'device_sequence', value: 0 };
    meta.value = (meta.value || 0) + 1;
    await put('meta', meta);
    return meta.value;
  }

  async function countPending() {
    const all = await getAll('pending_events');
    return all.filter((e) => e.sync_status === 'pending').length;
  }

  /**
   * Guarda un evento pendiente en una sola transacción.
   * @returns {{ ok: true, event } | { ok: false, error }}
   */
  async function enqueuePendingEvent(event) {
    try {
      const db = await openDb();
      const tx = db.transaction(['pending_events', 'meta'], 'readwrite');
      const seqStore = tx.objectStore('meta');
      const seqReq = seqStore.get('device_sequence');
      const sequence = await new Promise((resolve, reject) => {
        seqReq.onsuccess = () => resolve((seqReq.result && seqReq.result.value) || 0);
        seqReq.onerror = () => reject(seqReq.error);
      });
      const next = sequence + 1;
      seqStore.put({ id: 'device_sequence', value: next });
      const record = Object.assign({}, event, {
        id: event.uuid,
        device_sequence: event.device_sequence || next,
        sync_status: 'pending',
        attempts: 0,
        created_at_local: new Date().toISOString(),
      });
      tx.objectStore('pending_events').put(record);
      await txDone(tx);
      db.close();
      return { ok: true, event: record };
    } catch (e) {
      return { ok: false, error: e };
    }
  }

  async function listPendingSorted() {
    const all = await getAll('pending_events');
    return all
      .filter((e) => e.sync_status === 'pending')
      .sort((a, b) => (a.device_sequence || 0) - (b.device_sequence || 0));
  }

  async function markConfirmed(uuid, serverResult) {
    const db = await openDb();
    const tx = db.transaction(['pending_events', 'confirmed_events', 'conflicts'], 'readwrite');
    const pending = tx.objectStore('pending_events');
    const getReq = pending.get(uuid);
    await new Promise((resolve, reject) => {
      getReq.onsuccess = resolve;
      getReq.onerror = () => reject(getReq.error);
    });
    const row = getReq.result;
    if (row) {
      pending.delete(uuid);
      const status = serverResult?.sync_status;
      const target = status === 'rejected' || status === 'pending_review' ? 'conflicts' : 'confirmed_events';
      tx.objectStore(target).put(Object.assign({}, row, { sync_status: status || 'accepted', server: serverResult }));
    }
    await txDone(tx);
    db.close();
  }

  async function setMeta(id, value) {
    await put('meta', Object.assign({ id }, value));
  }

  async function getMeta(id) {
    return get('meta', id);
  }

  global.WorkforceDB = {
    openDb,
    put,
    get,
    getAll,
    del,
    requestPersistentStorage,
    saveAuth,
    loadAuth,
    clearAuth,
    nextSequence,
    countPending,
    enqueuePendingEvent,
    listPendingSorted,
    markConfirmed,
    setMeta,
    getMeta,
  };
})(window);

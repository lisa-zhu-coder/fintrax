/**
 * Sincronización PWA → Laravel. Un lote a la vez; no depende de Background Sync.
 */
(function (global) {
  let syncing = false;
  let timer = null;

  function apiBase() {
    return (global.WORKFORCE_CONFIG && global.WORKFORCE_CONFIG.apiBase) || '/api/workforce';
  }

  /**
   * Sanctum stateful exige CSRF en peticiones same-origin a /api.
   */
  function csrfHeaders(extra) {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    return Object.assign({
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': token,
      'X-Requested-With': 'XMLHttpRequest',
    }, extra || {});
  }

  async function authHeaders() {
    const auth = await WorkforceDB.loadAuth();
    if (!auth?.token) return null;
    return csrfHeaders({ Authorization: 'Bearer ' + auth.token });
  }

  async function probeOnline() {
    try {
      const headers = await authHeaders();
      if (!headers) return false;
      const ctrl = new AbortController();
      const t = setTimeout(() => ctrl.abort(), 8000);
      const res = await fetch(apiBase() + '/terminal/bootstrap', {
        headers,
        signal: ctrl.signal,
        cache: 'no-store',
        credentials: 'same-origin',
      });
      clearTimeout(t);
      if (!res.ok) return false;
      const data = await res.json();
      await WorkforceDB.setMeta('last_server_time', { id: 'last_server_time', value: data.server_time });
      await WorkforceDB.setMeta('bootstrap', { id: 'bootstrap', value: data });
      return data;
    } catch (e) {
      return false;
    }
  }

  async function syncPending(onProgress) {
    if (syncing) return { ok: false, code: 'busy' };
    syncing = true;
    try {
      const headers = await authHeaders();
      if (!headers) return { ok: false, code: 'no_auth' };
      const pending = await WorkforceDB.listPendingSorted();
      if (!pending.length) return { ok: true, synced: 0 };
      const events = pending.map((e) => ({
        uuid: e.uuid,
        idempotency_key: e.idempotency_key,
        employee_id: e.employee_id,
        type: e.type,
        origin_recorded_at: e.origin_recorded_at,
        origin_timezone: e.origin_timezone,
        origin_utc_offset_minutes: e.origin_utc_offset_minutes,
        trusted_server_anchor_at: e.trusted_server_anchor_at,
        device_sequence: e.device_sequence,
        meta: e.meta || {},
      }));
      const res = await fetch(apiBase() + '/sync', {
        method: 'POST',
        headers,
        body: JSON.stringify({ events }),
        cache: 'no-store',
        credentials: 'same-origin',
      });
      const data = await res.json().catch(() => ({}));
      if (res.status === 401) {
        await WorkforceDB.clearAuth();
        return { ok: false, code: 'device_revoked', data };
      }
      if (!res.ok || !data.ok) {
        return { ok: false, code: data.code || 'sync_error', data };
      }
      for (const result of data.results || []) {
        if (result.uuid) await WorkforceDB.markConfirmed(result.uuid, result);
        if (onProgress) onProgress(result);
      }
      return { ok: true, synced: (data.results || []).length, data };
    } catch (e) {
      return { ok: false, code: 'network', error: String(e) };
    } finally {
      syncing = false;
    }
  }

  function startPeriodic(ms, cb) {
    stopPeriodic();
    timer = setInterval(async () => {
      const online = await probeOnline();
      if (online) {
        const r = await syncPending();
        if (cb) cb(r, online);
      } else if (cb) cb(null, false);
    }, ms || 60000);
  }

  function stopPeriodic() {
    if (timer) clearInterval(timer);
    timer = null;
  }

  global.WorkforceSync = { probeOnline, syncPending, startPeriodic, stopPeriodic, authHeaders, csrfHeaders, apiBase };
})(window);

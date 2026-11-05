/**
 * Terminal Workforce — UI Fintrax iPad.
 * PIN solo en memoria durante el flujo; no se persiste.
 */
(function () {
  const state = {
    screen: 'loading', // loading | activate | home | pin | choice | message
    online: false,
    pending: 0,
    bootstrap: null,
    intent: null,
    pin: '',
    choiceToken: null,
    busy: false,
    flash: null,
  };

  const el = (id) => document.getElementById(id);

  function applyTheme(theme) {
    const t = theme || 'system';
    const dark =
      t === 'dark' || (t === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
    localStorage.setItem('workforce_theme', t);
  }

  function uuid() {
    if (crypto.randomUUID) return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
      const r = (Math.random() * 16) | 0;
      const v = c === 'x' ? r : (r & 0x3) | 0x8;
      return v.toString(16);
    });
  }

  function setFlash(type, text) {
    state.flash = { type, text };
    render();
    if (text) setTimeout(() => { state.flash = null; render(); }, 5000);
  }

  function clearPinMemory() {
    state.pin = '';
    state.choiceToken = null;
  }

  async function refreshPending() {
    try {
      state.pending = await WorkforceDB.countPending();
    } catch (e) {
      state.pending = 0;
    }
  }

  async function init() {
    await WorkforceDB.requestPersistentStorage();
    const auth = await WorkforceDB.loadAuth();
    if (!auth?.token) {
      state.screen = 'activate';
      render();
      return;
    }
    applyTheme(auth.device?.theme || 'system');
    const boot = await WorkforceSync.probeOnline();
    state.online = !!boot;
    if (boot) {
      state.bootstrap = boot;
      applyTheme(boot.device?.theme || auth.device?.theme || 'system');
      await WorkforceSync.syncPending();
    } else {
      const cached = await WorkforceDB.getMeta('bootstrap');
      state.bootstrap = cached?.value || null;
    }
    await refreshPending();
    state.screen = 'home';
    render();
    startClock();
    WorkforceSync.startPeriodic(45000, async () => {
      const boot2 = await WorkforceSync.probeOnline();
      state.online = !!boot2;
      if (boot2) {
        state.bootstrap = boot2;
        await WorkforceSync.syncPending();
      }
      await refreshPending();
      if (state.screen === 'home') renderChrome();
    });
    window.addEventListener('online', async () => {
      const boot2 = await WorkforceSync.probeOnline();
      state.online = !!boot2;
      if (boot2) await WorkforceSync.syncPending();
      await refreshPending();
      render();
    });
  }

  function startClock() {
    const tick = () => {
      const clock = el('wf-clock');
      const date = el('wf-date');
      if (!clock) return;
      const now = new Date();
      clock.textContent = now.toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
      if (date) {
        date.textContent = now.toLocaleDateString('es-ES', {
          weekday: 'long', year: 'numeric', month: 'long', day: 'numeric',
        });
      }
    };
    tick();
    setInterval(tick, 1000);
  }

  async function activate() {
    const code = (el('wf-activation-code')?.value || '').trim();
    if (!code) return setFlash('error', 'Introduce el código de activación.');
    state.busy = true;
    render();
    try {
      const res = await fetch(WorkforceSync.apiBase() + '/devices/activate', {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify({ activation_code: code, device_uid: navigator.userAgent.slice(0, 120) }),
      });
      const data = await res.json();
      if (!res.ok || !data.ok) {
        setFlash('error', data.message || data.errors?.activation_code?.[0] || 'Código inválido.');
        state.busy = false;
        render();
        return;
      }
      await WorkforceDB.saveAuth(data.token, data.device);
      applyTheme(data.device?.theme || 'system');
      state.bootstrap = {
        store: data.device?.store,
        device: data.device,
        messages: {},
        offline_pin_enabled: false,
      };
      state.online = true;
      state.screen = 'home';
      clearPinMemory();
      setFlash('ok', 'Terminal activado.');
      const boot = await WorkforceSync.probeOnline();
      if (boot) state.bootstrap = boot;
    } catch (e) {
      setFlash('error', 'No se pudo activar. Comprueba la conexión.');
    }
    state.busy = false;
    render();
    startClock();
  }

  function openPin(intent) {
    if (!state.online) {
      const msg = state.bootstrap?.messages?.offline_unavailable
        || 'Sin conexión: el fichaje automático no está disponible. Anota la hora y regularízala en Fintrax cuando haya red.';
      setFlash('warn', msg);
      return;
    }
    state.intent = intent;
    state.pin = '';
    state.choiceToken = null;
    state.screen = 'pin';
    render();
  }

  function pinDigit(d) {
    if (state.pin.length >= 4 || state.busy) return;
    state.pin += String(d);
    renderPinDots();
    if (state.pin.length === 4) submitPin();
  }

  function pinBackspace() {
    state.pin = state.pin.slice(0, -1);
    renderPinDots();
  }

  function cancelPin() {
    clearPinMemory();
    state.screen = 'home';
    render();
  }

  function renderPinDots() {
    for (let i = 0; i < 4; i++) {
      const dot = el('wf-dot-' + i);
      if (dot) dot.classList.toggle('filled', i < state.pin.length);
    }
  }

  async function submitPin() {
    if (state.busy || state.pin.length !== 4) return;
    state.busy = true;
    render();
    const pinSnapshot = state.pin;
    try {
      const headers = await WorkforceSync.authHeaders();
      const body = {
        intent: state.intent,
        pin: pinSnapshot,
        idempotency_key: uuid(),
        uuid: uuid(),
        client_recorded_at: new Date().toISOString(),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        utc_offset_minutes: -new Date().getTimezoneOffset(),
      };
      // Borrar PIN de memoria en cuanto se envía
      state.pin = '';
      const res = await fetch(WorkforceSync.apiBase() + '/punches', {
        method: 'POST', headers, body: JSON.stringify(body), cache: 'no-store',
      });
      const data = await res.json();
      if (data.requires_choice) {
        state.choiceToken = data.choice_token || null;
        state.screen = 'choice';
        state.busy = false;
        render();
        return;
      }
      handlePunchResult(data, res.status);
    } catch (e) {
      setFlash('error', state.bootstrap?.messages?.sync_error || 'Error de sincronización.');
      state.screen = 'home';
    }
    clearPinMemory();
    state.busy = false;
    if (state.screen === 'pin') state.screen = 'home';
    render();
  }

  async function submitChoice(intent) {
    if (state.busy || !state.choiceToken) return;
    state.busy = true;
    render();
    try {
      const headers = await WorkforceSync.authHeaders();
      const body = {
        intent,
        choice_token: state.choiceToken,
        idempotency_key: uuid(),
        uuid: uuid(),
        client_recorded_at: new Date().toISOString(),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        utc_offset_minutes: -new Date().getTimezoneOffset(),
      };
      const res = await fetch(WorkforceSync.apiBase() + '/punches', {
        method: 'POST', headers, body: JSON.stringify(body), cache: 'no-store',
      });
      const data = await res.json();
      handlePunchResult(data, res.status);
    } catch (e) {
      setFlash('error', 'Error de sincronización.');
    }
    clearPinMemory();
    state.busy = false;
    state.screen = 'home';
    render();
  }

  function handlePunchResult(data) {
    if (data.ok) {
      const msg = data.message || state.bootstrap?.messages?.synced || 'Fichaje registrado y sincronizado.';
      setFlash('ok', msg);
    } else {
      setFlash('error', data.message || data.rejection_message || 'PIN incorrecto.');
    }
    state.screen = 'home';
  }

  async function manualSync() {
    if (state.busy) return;
    state.busy = true;
    renderChrome();
    const boot = await WorkforceSync.probeOnline();
    state.online = !!boot;
    if (boot) {
      state.bootstrap = boot;
      const r = await WorkforceSync.syncPending();
      if (r.ok) setFlash('ok', 'Sincronización completada.');
      else setFlash('warn', r.code === 'device_revoked' ? 'Dispositivo revocado.' : 'Error de sincronización.');
      if (r.code === 'device_revoked') {
        state.screen = 'activate';
      }
    } else {
      setFlash('warn', 'Sin conexión con Fintrax.');
    }
    await refreshPending();
    state.busy = false;
    render();
  }

  function storeName() {
    return state.bootstrap?.store?.name || 'Establecimiento';
  }

  function renderChrome() {
    const status = el('wf-conn');
    const pend = el('wf-pending');
    if (status) {
      status.textContent = state.online ? 'En línea' : 'Sin conexión';
      status.className = 'wf-pill ' + (state.online ? 'wf-pill-ok' : 'wf-pill-off');
    }
    if (pend) {
      if (state.pending > 0) {
        pend.hidden = false;
        pend.textContent = state.pending + ' pendiente' + (state.pending === 1 ? '' : 's');
      } else {
        pend.hidden = true;
      }
    }
  }

  function render() {
    const root = el('wf-root');
    if (!root) return;
    const flash = state.flash
      ? `<div class="wf-flash wf-flash-${state.flash.type}" role="status">${escapeHtml(state.flash.text)}</div>`
      : '';

    if (state.screen === 'activate') {
      root.innerHTML = `
        ${flash}
        <div class="wf-card max-w-lg mx-auto">
          <div class="wf-brand">Fintrax</div>
          <p class="wf-sub">Activación del terminal</p>
          <label class="wf-label">Código de activación</label>
          <input id="wf-activation-code" class="wf-input" autocomplete="off" autocapitalize="characters" placeholder="XXXX-XXXX" ${state.busy ? 'disabled' : ''}/>
          <button type="button" class="wf-btn wf-btn-primary mt-4 w-full" id="wf-btn-activate" ${state.busy ? 'disabled' : ''}>Activar iPad</button>
          <p class="wf-hint mt-4">Solicita el código a un administrador de Fintrax. No uses credenciales personales.</p>
        </div>`;
      el('wf-btn-activate')?.addEventListener('click', activate);
      return;
    }

    if (state.screen === 'pin') {
      const title = state.intent === 'arrival' ? 'Llegada' : 'Salida';
      root.innerHTML = `
        ${flash}
        <div class="wf-card max-w-md mx-auto">
          <div class="wf-brand text-lg">${escapeHtml(title)}</div>
          <p class="wf-sub">${escapeHtml(storeName())}</p>
          <div class="wf-dots" aria-hidden="true">
            <span id="wf-dot-0" class="wf-dot"></span>
            <span id="wf-dot-1" class="wf-dot"></span>
            <span id="wf-dot-2" class="wf-dot"></span>
            <span id="wf-dot-3" class="wf-dot"></span>
          </div>
          <div class="wf-pad" role="group" aria-label="Teclado PIN">
            ${[1,2,3,4,5,6,7,8,9,'',0,'⌫'].map((k) => {
              if (k === '') return '<div></div>';
              if (k === '⌫') return `<button type="button" class="wf-key" data-back="1" ${state.busy?'disabled':''}>⌫</button>`;
              return `<button type="button" class="wf-key" data-digit="${k}" ${state.busy?'disabled':''}>${k}</button>`;
            }).join('')}
          </div>
          <button type="button" class="wf-btn wf-btn-ghost mt-4 w-full" id="wf-pin-cancel" ${state.busy?'disabled':''}>Cancelar</button>
        </div>`;
      root.querySelectorAll('[data-digit]').forEach((b) => b.addEventListener('click', () => pinDigit(b.dataset.digit)));
      root.querySelector('[data-back]')?.addEventListener('click', pinBackspace);
      el('wf-pin-cancel')?.addEventListener('click', cancelPin);
      renderPinDots();
      return;
    }

    if (state.screen === 'choice') {
      const m = state.bootstrap?.messages || {};
      root.innerHTML = `
        ${flash}
        <div class="wf-card max-w-lg mx-auto">
          <div class="wf-brand text-lg">¿Cómo sales?</div>
          <p class="wf-sub">${escapeHtml(storeName())}</p>
          <button type="button" class="wf-btn wf-btn-primary w-full mt-4" id="wf-choice-break" ${state.busy?'disabled':''}>
            ${escapeHtml(m.choice_break || 'Me voy al descanso')}
          </button>
          <button type="button" class="wf-btn wf-btn-secondary w-full mt-3" id="wf-choice-end" ${state.busy?'disabled':''}>
            ${escapeHtml(m.choice_end || 'He acabado mi turno')}
          </button>
          <button type="button" class="wf-btn wf-btn-ghost w-full mt-4" id="wf-choice-cancel" ${state.busy?'disabled':''}>Cancelar</button>
        </div>`;
      el('wf-choice-break')?.addEventListener('click', () => submitChoice('departure_break'));
      el('wf-choice-end')?.addEventListener('click', () => submitChoice('departure_end'));
      el('wf-choice-cancel')?.addEventListener('click', () => { clearPinMemory(); state.screen = 'home'; render(); });
      return;
    }

    // home
    root.innerHTML = `
      ${flash}
      <header class="wf-header">
        <div>
          <div class="wf-brand">Fintrax</div>
          <div class="wf-store">${escapeHtml(storeName())}</div>
        </div>
        <div class="wf-header-right">
          <span id="wf-conn" class="wf-pill"></span>
          <span id="wf-pending" class="wf-pill wf-pill-warn" hidden></span>
          <button type="button" class="wf-btn-icon" id="wf-sync" title="Sincronizar">↻</button>
        </div>
      </header>
      <div class="wf-hero">
        <div id="wf-date" class="wf-date"></div>
        <div id="wf-clock" class="wf-clock">--:--:--</div>
      </div>
      <div class="wf-actions">
        <button type="button" class="wf-action wf-action-in" id="wf-arrival" ${state.busy?'disabled':''}>LLEGADA</button>
        <button type="button" class="wf-action wf-action-out" id="wf-departure" ${state.busy?'disabled':''}>SALIDA</button>
      </div>
      ${!state.online ? `<p class="wf-offline-note">${escapeHtml(state.bootstrap?.messages?.offline_unavailable || 'Sin conexión: el fichaje automático no está disponible.')}</p>` : ''}
    `;
    el('wf-arrival')?.addEventListener('click', () => openPin('arrival'));
    el('wf-departure')?.addEventListener('click', () => openPin('departure'));
    el('wf-sync')?.addEventListener('click', manualSync);
    renderChrome();
    startClock();
  }

  function escapeHtml(s) {
    return String(s || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  document.addEventListener('DOMContentLoaded', init);
})();

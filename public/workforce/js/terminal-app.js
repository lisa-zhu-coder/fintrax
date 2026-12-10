/**
 * Terminal Workforce — UI Fintrax iPad.
 * PIN solo en memoria durante el flujo; no se persiste.
 */
(function () {
  const state = {
    screen: 'loading', // loading | activate | home | pin | choice | confirm | message
    online: false,
    pending: 0,
    bootstrap: null,
    intent: null,
    pin: '',
    choiceToken: null,
    busy: false,
    flash: null,
    confirm: null,
  };

  let clockTimer = null;
  let flashTimer = null;
  let confirmTimer = null;

  const WEEKDAYS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
  const MONTHS = [
    'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
    'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre',
  ];

  const el = (id) => document.getElementById(id);

  const THEME_KEY = 'workforce_theme';

  function logoUrl() {
    return (window.WORKFORCE_CONFIG && window.WORKFORCE_CONFIG.logoUrl)
      || '/workforce/icons/fintrax-logo.svg';
  }

  function terminalIconUrl() {
    return (window.WORKFORCE_CONFIG && window.WORKFORCE_CONFIG.iconUrl)
      || '/workforce/icons/icon-192.svg';
  }

  function brandMarkHtml({ large = false, centered = false } = {}) {
    const sizeClass = large ? ' wf-logo-lg' : '';
    const mark = `
      <div class="wf-identity">
        <img class="wf-logo${sizeClass}" src="${escapeHtml(logoUrl())}" alt="Fintrax" width="48" height="48" decoding="async"/>
        <div class="wf-identity-text">
          <div class="wf-brand">Fintrax</div>
          <div class="wf-tagline">Control horario</div>
        </div>
      </div>`;
    return centered ? `<div class="wf-identity-center">${mark}</div>` : mark;
  }

  function iconCoffee() {
    return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 8h13v7a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4V8z"/><path d="M16 9h2.5a2.5 2.5 0 0 1 0 5H16"/><path d="M7 3v2M11 3v2M15 3v2" stroke-linecap="round"/></svg>`;
  }

  function iconCheckCircle() {
    return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.5 12.5l2.5 2.5 4.5-5" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
  }

  function readStoredTheme() {
    const t = localStorage.getItem(THEME_KEY);
    return t === 'light' || t === 'dark' || t === 'system' ? t : null;
  }

  function resolveTheme(fallback) {
    return readStoredTheme() || fallback || 'system';
  }

  function applyTheme(theme, { persist = true } = {}) {
    const t = theme === 'light' || theme === 'dark' || theme === 'system' ? theme : 'system';
    const dark =
      t === 'dark' || (t === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
    const meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', dark ? '#0f172a' : '#25AD9F');
    if (persist) localStorage.setItem(THEME_KEY, t);
    document.querySelectorAll('.wf-theme-btn').forEach((btn) => {
      btn.classList.toggle('active', btn.dataset.theme === t);
      btn.setAttribute('aria-pressed', btn.dataset.theme === t ? 'true' : 'false');
    });
  }

  function setTheme(theme) {
    applyTheme(theme, { persist: true });
  }

  function themeSwitcherHtml() {
    const current = resolveTheme('system');
    const opts = [
      { id: 'light', title: 'Modo día', path: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" stroke-linecap="round"/>' },
      { id: 'dark', title: 'Modo noche', path: '<path d="M21 14.5A8.5 8.5 0 0 1 9.5 3 7 7 0 1 0 21 14.5z"/>' },
      { id: 'system', title: 'Seguir sistema', path: '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4" stroke-linecap="round"/>' },
    ];
    return `<div class="wf-theme" role="group" aria-label="Tema del terminal">${opts.map((o) => `
      <button type="button" class="wf-theme-btn${current === o.id ? ' active' : ''}" data-theme="${o.id}" title="${o.title}" aria-label="${o.title}" aria-pressed="${current === o.id ? 'true' : 'false'}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">${o.path}</svg>
      </button>`).join('')}</div>`;
  }

  function bindThemeSwitcher(rootEl) {
    (rootEl || document).querySelectorAll('.wf-theme-btn').forEach((btn) => {
      btn.addEventListener('click', () => setTheme(btn.dataset.theme));
    });
  }

  function uuid() {
    if (crypto.randomUUID) return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
      const r = (Math.random() * 16) | 0;
      const v = c === 'x' ? r : (r & 0x3) | 0x8;
      return v.toString(16);
    });
  }

  function formatTimeHm(date) {
    return date.toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit', hour12: false });
  }

  function formatDateEs(date) {
    return `${WEEKDAYS[date.getDay()]}, ${date.getDate()} de ${MONTHS[date.getMonth()]} de ${date.getFullYear()}`;
  }

  function confirmMessage(type) {
    switch (type) {
      case 'clock_in':
        return 'Entrada registrada correctamente';
      case 'break_start':
        return 'Inicio del descanso registrado';
      case 'break_end':
        return 'Regreso del descanso registrado';
      case 'clock_out':
        return 'Salida registrada correctamente';
      default:
        return 'Fichaje registrado correctamente';
    }
  }

  /** Hora confirmada por Laravel (server_received_at); no reloj nuevo del dispositivo. */
  function confirmedPunchTime(data, clientRecordedAt) {
    if (data && data.server_received_at) {
      const parsed = new Date(data.server_received_at);
      if (!Number.isNaN(parsed.getTime())) return parsed;
    }
    if (clientRecordedAt instanceof Date && !Number.isNaN(clientRecordedAt.getTime())) {
      return clientRecordedAt;
    }
    return null;
  }

  function setFlash(type, text) {
    state.flash = { type, text };
    if (flashTimer) clearTimeout(flashTimer);
    render();
    if (text) {
      flashTimer = setTimeout(() => {
        state.flash = null;
        flashTimer = null;
        render();
      }, 5000);
    }
  }

  function showConfirm(type, at) {
    if (confirmTimer) clearTimeout(confirmTimer);
    state.flash = null;
    const when = at instanceof Date && !Number.isNaN(at.getTime()) ? at : null;
    state.confirm = {
      message: confirmMessage(type),
      time: when ? formatTimeHm(when) : '--:--',
    };
    state.busy = true; // bloquear interacción durante la confirmación
    state.screen = 'confirm';
    render();
    confirmTimer = setTimeout(() => {
      state.confirm = null;
      confirmTimer = null;
      state.busy = false;
      state.screen = 'home';
      render();
    }, 3000);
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

  async function forceActivateScreen(message) {
    await WorkforceDB.clearAuth();
    await WorkforceDB.setMeta('bootstrap', { id: 'bootstrap', value: null });
    state.bootstrap = null;
    state.online = false;
    clearPinMemory();
    state.screen = 'activate';
    applyTheme(resolveTheme('system'));
    if (message) setFlash('warn', message);
  }

  async function reactToAuth(result) {
    if (!result || result.ok) return false;
    if (result.code === 'device_revoked') {
      await forceActivateScreen('Este terminal fue revocado. Actívalo de nuevo con un código nuevo.');
      return true;
    }
    if (result.code === 'auth_blocked') {
      setFlash('warn', 'No se pudo conectar con Fintrax. El terminal sigue activado.');
    }
    return false;
  }

  async function init() {
    await WorkforceDB.requestPersistentStorage();
    const auth = await WorkforceDB.loadAuth();
    if (!auth?.token) {
      applyTheme(resolveTheme('system'));
      state.screen = 'activate';
      render();
      return;
    }
    applyTheme(resolveTheme(auth.device?.theme || 'system'));
    const probe = await WorkforceSync.probeOnline();
    if (await reactToAuth(probe)) {
      render();
      return;
    }
    state.online = !!probe.ok;
    if (probe.ok) {
      state.bootstrap = probe.data;
      applyTheme(resolveTheme(probe.data.device?.theme || auth.device?.theme || 'system'));
      await WorkforceSync.syncPending();
    } else {
      // Solo usar caché si el token sigue válido localmente (sin red real).
      const stillAuth = await WorkforceDB.loadAuth();
      if (!stillAuth?.token) {
        await forceActivateScreen('Este terminal ya no está autorizado. Introduce un código de activación.');
        render();
        return;
      }
      const cached = await WorkforceDB.getMeta('bootstrap');
      state.bootstrap = cached?.value || null;
    }
    await refreshPending();
    state.screen = 'home';
    render();
    startClock();
    WorkforceSync.startPeriodic(45000, async (syncResult, bootData, probeResult) => {
      if (await reactToAuth(probeResult)) {
        render();
        return;
      }
      state.online = !!(probeResult && probeResult.ok);
      if (probeResult && probeResult.ok) {
        state.bootstrap = probeResult.data;
        await WorkforceSync.syncPending();
      }
      if (await reactToAuth(syncResult)) {
        render();
        return;
      }
      const prevPending = state.pending;
      await refreshPending();
      if (state.screen === 'home') {
        if (prevPending !== state.pending) render();
        else renderChrome();
      } else if (state.screen === 'activate') {
        render();
      }
    });
    window.addEventListener('online', async () => {
      const probe2 = await WorkforceSync.probeOnline();
      if (await reactToAuth(probe2)) {
        render();
        return;
      }
      state.online = !!probe2.ok;
      if (probe2.ok) {
        state.bootstrap = probe2.data;
        await WorkforceSync.syncPending();
      }
      await refreshPending();
      render();
    });
  }

  function tickClocks() {
    const now = new Date();
    const hm = formatTimeHm(now);
    const dateEs = formatDateEs(now);
    const clock = el('wf-clock');
    const date = el('wf-date');
    const choiceClock = el('wf-choice-clock');
    const choiceDate = el('wf-choice-date');
    if (clock) clock.textContent = hm;
    if (date) date.textContent = dateEs;
    if (choiceClock) choiceClock.textContent = hm;
    if (choiceDate) choiceDate.textContent = dateEs;
  }

  function startClock() {
    if (clockTimer) return;
    tickClocks();
    clockTimer = setInterval(tickClocks, 1000);
  }

  async function activate() {
    const code = (el('wf-activation-code')?.value || '').trim();
    if (!code) return setFlash('error', 'Introduce el código de activación.');
    state.busy = true;
    render();
    try {
      const res = await fetch(WorkforceSync.apiBase() + '/devices/activate', {
        method: 'POST',
        headers: WorkforceSync.csrfHeaders(),
        credentials: 'same-origin',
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
      applyTheme(resolveTheme(data.device?.theme || 'system'));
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
      const probe = await WorkforceSync.probeOnline();
      if (probe.ok) state.bootstrap = probe.data;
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
    const recordedAt = new Date();
    try {
      const headers = await WorkforceSync.authHeaders();
      const body = {
        intent: state.intent,
        pin: pinSnapshot,
        idempotency_key: uuid(),
        uuid: uuid(),
        client_recorded_at: recordedAt.toISOString(),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        utc_offset_minutes: -recordedAt.getTimezoneOffset(),
      };
      // Borrar PIN de memoria en cuanto se envía
      state.pin = '';
      const res = await fetch(WorkforceSync.apiBase() + '/punches', {
        method: 'POST', headers, body: JSON.stringify(body), cache: 'no-store', credentials: 'same-origin',
      });
      const outcome = await WorkforceSync.interpretResponse(res);
      if (await reactToAuth(outcome) || outcome.code === 'auth_blocked') {
        clearPinMemory();
        state.busy = false;
        state.screen = 'home';
        render();
        return;
      }
      const data = outcome.data;
      if (data.requires_choice) {
        state.choiceToken = data.choice_token || null;
        state.screen = 'choice';
        state.busy = false;
        render();
        return;
      }
      handlePunchResult(data, recordedAt);
    } catch (e) {
      setFlash('error', state.bootstrap?.messages?.sync_error || 'Error de sincronización.');
      state.screen = 'home';
    }
    clearPinMemory();
    if (state.screen === 'confirm') return;
    state.busy = false;
    if (state.screen === 'pin') state.screen = 'home';
    render();
  }

  async function submitChoice(intent) {
    if (state.busy || !state.choiceToken) return;
    state.busy = true;
    render();
    const recordedAt = new Date();
    try {
      const headers = await WorkforceSync.authHeaders();
      const body = {
        intent,
        choice_token: state.choiceToken,
        idempotency_key: uuid(),
        uuid: uuid(),
        client_recorded_at: recordedAt.toISOString(),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        utc_offset_minutes: -recordedAt.getTimezoneOffset(),
      };
      const res = await fetch(WorkforceSync.apiBase() + '/punches', {
        method: 'POST', headers, body: JSON.stringify(body), cache: 'no-store', credentials: 'same-origin',
      });
      const outcome = await WorkforceSync.interpretResponse(res);
      if (await reactToAuth(outcome) || outcome.code === 'auth_blocked') {
        clearPinMemory();
        state.busy = false;
        state.screen = 'home';
        render();
        return;
      }
      handlePunchResult(outcome.data, recordedAt);
    } catch (e) {
      setFlash('error', 'Error de sincronización.');
      state.screen = 'home';
    }
    clearPinMemory();
    if (state.screen === 'confirm') return;
    state.busy = false;
    state.screen = 'home';
    render();
  }

  function handlePunchResult(data, recordedAt) {
    if (data.ok) {
      showConfirm(data.type, confirmedPunchTime(data, recordedAt));
      return;
    }
    setFlash('error', data.message || data.rejection_message || 'PIN incorrecto.');
    state.screen = 'home';
  }

  async function manualSync() {
    if (state.busy) return;
    state.busy = true;
    renderChrome();
    const probe = await WorkforceSync.probeOnline();
    if (await reactToAuth(probe)) {
      state.busy = false;
      render();
      return;
    }
    state.online = !!probe.ok;
    if (probe.ok) {
      state.bootstrap = probe.data;
      const r = await WorkforceSync.syncPending();
      if (r.ok) setFlash('ok', 'Sincronización completada.');
      else if (await reactToAuth(r)) {
        state.busy = false;
        render();
        return;
      } else if (r.code !== 'auth_blocked') {
        setFlash('warn', 'Error de sincronización.');
      }
    } else if (probe.code !== 'auth_blocked') {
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
    if (status) {
      status.textContent = state.online ? 'En línea' : 'Sin conexión';
      status.className = 'wf-pill ' + (state.online ? 'wf-pill-ok' : 'wf-pill-off');
    }
  }

  function flashHtml() {
    return state.flash
      ? `<div class="wf-flash wf-flash-${state.flash.type}" role="status">${escapeHtml(state.flash.text)}</div>`
      : '';
  }

  function render() {
    const root = el('wf-root');
    if (!root) return;
    const flash = flashHtml();
    root.classList.toggle('wf-centered', state.screen !== 'home');

    if (state.screen === 'activate') {
      root.innerHTML = `
        <div class="wf-access-theme">${themeSwitcherHtml()}</div>
        <div class="wf-card wf-access-card">
          <div class="wf-access-brand">
            <img class="wf-access-logo" src="${escapeHtml(terminalIconUrl())}" alt="" width="80" height="80">
            <h1>Fintrax</h1>
            <p>Terminal</p>
          </div>
          ${flash}
          <label class="wf-access-label" for="wf-activation-code">Código de activación</label>
          <input id="wf-activation-code" class="wf-input wf-access-input" autocomplete="off" autocapitalize="characters" placeholder="XXXX-XXXX" ${state.busy ? 'disabled' : ''}/>
          <button type="button" class="wf-btn wf-btn-primary wf-access-submit" id="wf-btn-activate" ${state.busy ? 'disabled' : ''}>Activar iPad</button>
          <p class="wf-access-note">Solicita el código a un administrador de Fintrax. No uses credenciales personales.</p>
        </div>`;
      el('wf-btn-activate')?.addEventListener('click', activate);
      bindThemeSwitcher(root);
      return;
    }

    if (state.screen === 'pin') {
      const title = state.intent === 'arrival' ? 'Llegada' : 'Salida';
      root.innerHTML = `
        ${flash}
        <div class="wf-card wf-pin-card">
          ${brandMarkHtml({ centered: true })}
          <h1 class="wf-screen-title">${escapeHtml(title)}</h1>
          <p class="wf-sub text-center">${escapeHtml(storeName())}</p>
          <div class="wf-dots" aria-hidden="true">
            <span id="wf-dot-0" class="wf-dot"></span>
            <span id="wf-dot-1" class="wf-dot"></span>
            <span id="wf-dot-2" class="wf-dot"></span>
            <span id="wf-dot-3" class="wf-dot"></span>
          </div>
          <div class="wf-pad" role="group" aria-label="Teclado PIN">
            ${[1,2,3,4,5,6,7,8,9,'',0,'⌫'].map((k) => {
              if (k === '') return '<div></div>';
              if (k === '⌫') return `<button type="button" class="wf-key" data-back="1" aria-label="Borrar" ${state.busy?'disabled':''}>⌫</button>`;
              return `<button type="button" class="wf-key" data-digit="${k}" ${state.busy?'disabled':''}>${k}</button>`;
            }).join('')}
          </div>
          <button type="button" class="wf-btn wf-btn-ghost w-full" id="wf-pin-cancel" ${state.busy?'disabled':''}>Cancelar</button>
        </div>`;
      root.querySelectorAll('[data-digit]').forEach((b) => b.addEventListener('click', () => pinDigit(b.dataset.digit)));
      root.querySelector('[data-back]')?.addEventListener('click', pinBackspace);
      el('wf-pin-cancel')?.addEventListener('click', cancelPin);
      renderPinDots();
      return;
    }

    if (state.screen === 'choice') {
      const m = state.bootstrap?.messages || {};
      const breakLabel = m.choice_break || 'Me voy al descanso';
      const endLabel = m.choice_end || 'He acabado mi turno';
      root.innerHTML = `
        ${flash}
        <div class="wf-card max-w-2xl mx-auto">
          ${brandMarkHtml({ centered: true })}
          <h1 class="wf-screen-title">¿Cómo sales?</h1>
          <div class="wf-choice-meta">
            <p class="wf-choice-store">${escapeHtml(storeName())}</p>
            <p id="wf-choice-date" class="wf-choice-date">${escapeHtml(formatDateEs(new Date()))}</p>
            <div id="wf-choice-clock" class="wf-choice-clock">${escapeHtml(formatTimeHm(new Date()))}</div>
          </div>
          <div class="wf-choice-actions">
            <button type="button" class="wf-btn wf-btn-primary wf-choice-btn" id="wf-choice-break" ${state.busy?'disabled':''}>
              ${iconCoffee()}
              <span>${escapeHtml(breakLabel)}</span>
            </button>
            <button type="button" class="wf-btn wf-btn-secondary wf-choice-btn" id="wf-choice-end" ${state.busy?'disabled':''}>
              ${iconCheckCircle()}
              <span>${escapeHtml(endLabel)}</span>
            </button>
          </div>
          <button type="button" class="wf-btn wf-btn-ghost w-full mt-4" id="wf-choice-cancel" ${state.busy?'disabled':''}>Cancelar</button>
        </div>`;
      el('wf-choice-break')?.addEventListener('click', () => submitChoice('departure_break'));
      el('wf-choice-end')?.addEventListener('click', () => submitChoice('departure_end'));
      el('wf-choice-cancel')?.addEventListener('click', () => { clearPinMemory(); state.screen = 'home'; render(); });
      startClock();
      return;
    }

    if (state.screen === 'confirm' && state.confirm) {
      root.innerHTML = `
        <div class="wf-card max-w-lg mx-auto wf-confirm" role="status">
          ${brandMarkHtml({ large: true, centered: true })}
          <svg class="wf-confirm-check" viewBox="0 0 24 24" aria-hidden="true">
            <circle cx="12" cy="12" r="9"/>
            <path d="M8.5 12.5l2.5 2.5 4.5-5" stroke-linecap="round" stroke-linejoin="round"/>
          </svg>
          <p class="wf-confirm-message">${escapeHtml(state.confirm.message)}</p>
          <p class="wf-confirm-time">${escapeHtml(state.confirm.time)}</p>
          <p class="wf-confirm-note">Volviendo a la pantalla principal…</p>
        </div>`;
      return;
    }

    // home
    root.innerHTML = `
      <div class="wf-shell">
        ${flash}
        <header class="wf-header">
          ${brandMarkHtml()}
          <div class="wf-header-right">
            <span id="wf-conn" class="wf-pill"></span>
            ${state.pending > 0
              ? `<span id="wf-pending" class="wf-pill wf-pill-warn" title="Eventos locales pendientes de sincronizar">${state.pending} pendiente${state.pending === 1 ? '' : 's'}</span>`
              : ''}
            ${themeSwitcherHtml()}
            <button type="button" class="wf-btn-icon" id="wf-sync" title="Sincronizar" aria-label="Sincronizar">↻</button>
          </div>
        </header>
        <div class="wf-main">
          <div class="wf-hero">
            <div class="wf-hero-store">${escapeHtml(storeName())}</div>
            <div id="wf-date" class="wf-date"></div>
            <div id="wf-clock" class="wf-clock">--:--</div>
          </div>
          <div class="wf-actions">
            <button type="button" class="wf-action wf-action-in" id="wf-arrival" ${state.busy?'disabled':''}>LLEGADA</button>
            <button type="button" class="wf-action wf-action-out" id="wf-departure" ${state.busy?'disabled':''}>SALIDA</button>
          </div>
          ${!state.online ? `<p class="wf-offline-note">${escapeHtml(state.bootstrap?.messages?.offline_unavailable || 'Sin conexión: el fichaje automático no está disponible.')}</p>` : ''}
        </div>
      </div>
    `;
    el('wf-arrival')?.addEventListener('click', () => openPin('arrival'));
    el('wf-departure')?.addEventListener('click', () => openPin('departure'));
    el('wf-sync')?.addEventListener('click', manualSync);
    bindThemeSwitcher(root);
    renderChrome();
    startClock();
    tickClocks();
  }

  window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
    if (resolveTheme('system') === 'system') applyTheme('system');
  });

  function escapeHtml(s) {
    return String(s || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  document.addEventListener('DOMContentLoaded', init);
})();

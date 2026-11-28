/**
 * Fintrax Workforce · Validación de jornadas (4.3.8)
 * Clic en Planificado/Fichado → propone Validado (sin persistir solo).
 * Timestamps: ISO con offset/Z; visualización Europe/Madrid.
 */
(function () {
  const app = document.getElementById('validation-app');
  if (!app) return;

  const csrf = app.dataset.csrf;
  const storeId = Number(app.dataset.storeId);
  const canPropose = app.dataset.canPropose === '1';
  const canReconcile = app.dataset.canReconcile === '1';
  const tz = app.dataset.timezone || 'Europe/Madrid';

  function headers() {
    return {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrf,
      'X-Requested-With': 'XMLHttpRequest',
    };
  }

  function formatHm(iso) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
      // Naive Y-m-d H:i:s → tomar HH:mm
      const m = String(iso).match(/(\d{2}):(\d{2})/);
      return m ? m[1] + ':' + m[2] : '—';
    }
    return new Intl.DateTimeFormat('es-ES', {
      timeZone: tz,
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).format(d);
  }

  function toTimeInputValue(iso) {
    if (!iso) return '';
    const hm = formatHm(iso);
    return hm === '—' ? '' : hm;
  }

  /**
   * Hora civil Madrid sin Z: el servidor la interpreta en Europe/Madrid
   * (evita depender del timezone del navegador).
   */
  function localHmToIso(workDate, hm) {
    if (!workDate || !hm) return null;
    return workDate + 'T' + hm + ':00';
  }

  function rowState(tr) {
    if (!tr._proposal) {
      const data = JSON.parse(tr.dataset.row || '{}');
      tr._proposal = {
        data,
        intervals: Array.isArray(data.proposal?.intervals)
          ? data.proposal.intervals.map((i) => ({
              start: i.start || i.starts_at || null,
              end: i.end || i.ends_at || null,
              source: i.source || 'manual',
            }))
          : [],
        breaks: Array.isArray(data.proposal?.breaks) ? [...data.proposal.breaks] : [],
      };
    }
    return tr._proposal;
  }

  function markDirty(tr) {
    tr.dataset.dirty = '1';
  }

  function syncTimeInputs(tr) {
    const state = rowState(tr);
    const starts = [...tr.querySelectorAll('.proposal-start')];
    const ends = [...tr.querySelectorAll('.proposal-end')];
    const count = Math.max(starts.length, ends.length, 1);
    for (let i = 0; i < count; i++) {
      ensureInterval(state, i);
      const interval = state.intervals[i] || {};
      if (starts[i]) starts[i].value = toTimeInputValue(interval.start);
      if (ends[i]) ends[i].value = toTimeInputValue(interval.end);
    }
  }

  function renderProposal(tr) {
    const state = rowState(tr);
    const label = tr.querySelector('[data-proposal-label]');
    if (label) {
      if (!state.intervals.length || state.intervals.every((i) => !i.start && !i.end)) {
        label.textContent = 'Sin propuesta';
      } else {
        label.innerHTML = state.intervals
          .filter((i) => i.start || i.end)
          .map((i) => {
            const start = formatHm(i.start || i.starts_at);
            const end = formatHm(i.end || i.ends_at);
            const src = i.source || 'manual';
            return `<span class="source-${src}">${start}–${end}</span>`;
          })
          .join(' · ');
      }
    }
    syncTimeInputs(tr);
  }

  function ensureInterval(state, index) {
    const idx = Math.max(0, Number(index) || 0);
    while (state.intervals.length <= idx) {
      state.intervals.push({ start: null, end: null, source: 'manual' });
    }
    return state.intervals[idx];
  }

  function applyChipSelection(tr, btn) {
    if (!canPropose) return;
    const state = rowState(tr);
    const idx = Number(btn.dataset.intervalIndex ?? 0);
    const interval = ensureInterval(state, idx);
    const role = btn.dataset.role;
    const value = btn.dataset.value;
    const source = btn.dataset.source || 'manual';
    if (role === 'start' || role === 'break-start') {
      interval.start = value;
      interval.source_start = source;
    } else if (role === 'end' || role === 'break-end') {
      interval.end = value;
      interval.source_end = source;
    }
    interval.source =
      interval.source_start && interval.source_end && interval.source_start === interval.source_end
        ? interval.source_start
        : interval.source_start && !interval.source_end
          ? interval.source_start
          : interval.source_end && !interval.source_start
            ? interval.source_end
            : 'manual';
    tr.querySelectorAll('.time-chip').forEach((c) => c.classList.remove('is-selected'));
    btn.classList.add('is-selected');
    markDirty(tr);
    renderProposal(tr);
  }

  function currentProposalBreaks(tr) {
    const state = rowState(tr);
    const minsInput = tr.querySelector('.proposal-break-mins');
    const mins = Number(minsInput?.value);
    if (Number.isFinite(mins) && mins > 0) {
      return [{ minutes: mins, source: 'manual' }];
    }
    return state.breaks.length ? state.breaks : state.data.proposal?.breaks || [];
  }

  function fillFromPlanned(tr) {
    if (!canPropose) return;
    const state = rowState(tr);
    const planned = state.data.planned?.intervals || [];
    if (!planned.length) {
      alert('No hay horas planificadas para esta jornada.');
      return;
    }
    state.intervals = planned.map((p) => ({
      start: p.starts_at || p.start || null,
      end: p.ends_at || p.end || null,
      source: 'planned',
      source_start: 'planned',
      source_end: 'planned',
      crosses_midnight: !!p.crosses_midnight,
    }));
    const plannedBreakMins = Number(
      String(state.data.planned?.breaks_label || '').match(/(\d+)\s*min/i)?.[1] || 0
    );
    if (plannedBreakMins > 0) {
      const breakInput = tr.querySelector('.proposal-break-mins');
      if (breakInput) breakInput.value = String(plannedBreakMins);
      state.breaks = [{ minutes: plannedBreakMins, source: 'planned' }];
    }
    markDirty(tr);
    renderProposal(tr);
  }

  /**
   * Sin fichajes: preferir turnos planificados del día (estables) frente a IDs
   * guardados que pueden quedar obsoletos tras republicar el plan.
   */
  function resolveConfirmedShiftIdsForManual(state) {
    const saved = (state.data.confirmed_schedule_shift_ids || [])
      .map(Number)
      .filter((id) => Number.isFinite(id) && id > 0);
    const planned = [
      ...new Set(
        (state.data.planned?.intervals || [])
          .map((i) => Number(i.schedule_shift_id))
          .filter((id) => Number.isFinite(id) && id > 0)
      ),
    ];
    const candidates = [
      ...new Set(
        (state.data.match_candidates || [])
          .map((c) => Number(c.schedule_shift_id))
          .filter((id) => Number.isFinite(id) && id > 0)
      ),
    ];
    if (!state.data.workday_id) {
      const allowed = planned.length ? planned : candidates;
      if (!allowed.length) return [];
      const intersect = saved.filter((id) => allowed.includes(id));
      return intersect.length ? intersect : allowed;
    }
    return saved;
  }

  async function confirmManualWithoutPunches(tr, state) {
    const intervals = state.intervals.filter((i) => i.start && i.end);
    const plannedEmpty = !(state.data.planned?.intervals || []).length;
    const absences = state.data.planned?.absences || [];
    const acknowledgeNonWorking = intervals.length === 0 && plannedEmpty;

    if (intervals.length === 0 && !acknowledgeNonWorking && absences.length === 0) {
      alert('Complete las horas validadas o use «Usar horas planificadas» antes de confirmar.');
      return;
    }
    if (intervals.length === 0 && absences.length > 0) {
      // OK: confirmar día de ausencia/descanso sin inventar horas.
    }

    const reason = prompt(
      acknowledgeNonWorking || (intervals.length === 0 && absences.length > 0)
        ? 'Motivo de confirmación del día no laboral:'
        : 'Motivo obligatorio (p. ej. Olvido de fichaje):'
    );
    if (!reason || reason.trim().length < 5) {
      alert('El motivo es obligatorio (mínimo 5 caracteres).');
      return;
    }

    const body = {
      store_id: storeId,
      employee_id: state.data.employee_id,
      work_date: state.data.work_date,
      workday_id: state.data.workday_id || null,
      proposal_intervals: intervals,
      proposal_breaks: currentProposalBreaks(tr),
      confirmed_schedule_shift_ids: resolveConfirmedShiftIdsForManual(state),
      reason: reason.trim(),
      notes: tr.querySelector('.row-notes')?.value || null,
      lock_version: state.data.lock_version,
      acknowledge_non_working: acknowledgeNonWorking || (intervals.length === 0 && absences.length > 0),
    };

    const url = app.dataset.confirmManualUrl;
    if (!url) {
      alert('Ruta de confirmación manual no disponible.');
      return;
    }

    const res = await fetch(url, {
      method: 'POST',
      headers: headers(),
      body: JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      alert(Object.values(data.errors || { error: [data.message || 'No se pudo confirmar'] }).flat().join('\n'));
      return;
    }
    if (state.data.work_date) {
      app.dataset.activeDay = state.data.work_date;
    }
    reloadKeepingDay();
  }

  // Day navigation — persistir ?day= en la URL para sobrevivir a reload tras Guardar.
  const dayNav = document.getElementById('day-nav');
  const filterDay = document.getElementById('filter-day');

  function currentDay() {
    return app.dataset.activeDay || filterDay?.value || '';
  }

  function urlWithDay(date) {
    const url = new URL(window.location.href);
    if (date) {
      url.searchParams.set('day', date);
    } else {
      url.searchParams.delete('day');
    }
    return url;
  }

  // Tras guardar/confirmar la navegación es intencional: no mostrar el aviso del navegador.
  let allowUnloadAfterSave = false;

  function clearDirtyRows() {
    document.querySelectorAll('.validation-row[data-dirty="1"]').forEach((row) => {
      row.dataset.dirty = '0';
    });
  }

  function reloadKeepingDay() {
    clearDirtyRows();
    allowUnloadAfterSave = true;
    const day = currentDay();
    window.location.assign(urlWithDay(day).toString());
  }

  function showDay(date, { skipDirtyCheck = false } = {}) {
    if (!date) return;
    if (!skipDirtyCheck) {
      const dirty = [...document.querySelectorAll('.validation-row[data-dirty="1"]')];
      if (dirty.length) {
        if (!confirm('Hay propuestas no guardadas. ¿Cambiar de día de todos modos?')) {
          return;
        }
      }
    }
    document.querySelectorAll('.day-panel').forEach((p) => {
      p.classList.toggle('hidden', p.dataset.dayPanel !== date);
    });
    document.querySelectorAll('.day-chip').forEach((c) => {
      const active = c.dataset.day === date;
      c.classList.toggle('bg-[#25AD9F]/15', active);
      c.classList.toggle('ring-[#25AD9F]', active);
      c.classList.toggle('bg-white', !active);
      c.classList.toggle('dark:bg-slate-800', !active);
    });
    if (filterDay) filterDay.value = date;
    app.dataset.activeDay = date;
    const next = urlWithDay(date);
    if (next.toString() !== window.location.href) {
      history.replaceState({}, '', next.toString());
    }
  }
  dayNav?.querySelectorAll('.day-chip').forEach((btn) => {
    btn.addEventListener('click', () => showDay(btn.dataset.day));
  });

  document.querySelectorAll('.validation-row').forEach((tr) => {
    renderProposal(tr);

    tr.querySelectorAll('.time-chip[data-role]').forEach((btn) => {
      btn.addEventListener('click', () => applyChipSelection(tr, btn));
    });

    const onManualTime = (ev) => {
      if (!canPropose) return;
      const input = ev.target;
      const state = rowState(tr);
      const idx = Number(input.dataset.index ?? 0);
      const interval = ensureInterval(state, idx);
      const workDate = state.data.work_date;
      const startInput = tr.querySelector(`.proposal-start[data-index="${idx}"]`) || tr.querySelectorAll('.proposal-start')[idx];
      const endInput = tr.querySelector(`.proposal-end[data-index="${idx}"]`) || tr.querySelectorAll('.proposal-end')[idx];
      if (startInput?.value) {
        interval.start = localHmToIso(workDate, startInput.value);
        interval.source_start = 'manual';
      }
      if (endInput?.value) {
        let endIso = localHmToIso(workDate, endInput.value);
        // Si fin <= inicio en misma fecha civil, asumir cruce de medianoche (+1d).
        if (interval.start && endIso && new Date(endIso) <= new Date(interval.start)) {
          const d = new Date(workDate + 'T12:00:00Z');
          d.setUTCDate(d.getUTCDate() + 1);
          const next = d.toISOString().slice(0, 10);
          endIso = localHmToIso(next, endInput.value);
        }
        interval.end = endIso;
        interval.source_end = 'manual';
      }
      interval.source = 'manual';
      markDirty(tr);
      renderProposal(tr);
    };
    tr.querySelectorAll('.proposal-start, .proposal-end').forEach((input) => {
      input.addEventListener('change', onManualTime);
    });

    const breakMinsInput = tr.querySelector('.proposal-break-mins');
    breakMinsInput?.addEventListener('change', () => {
      const state = rowState(tr);
      const mins = Number(breakMinsInput.value);
      if (Number.isFinite(mins) && mins > 0) {
        state.breaks = [{ minutes: mins, source: 'manual' }];
      } else {
        state.breaks = [];
        breakMinsInput.value = '';
      }
      markDirty(tr);
    });

    tr.querySelectorAll('.btn-save-proposal').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const state = rowState(tr);
        const body = {
          store_id: storeId,
          employee_id: state.data.employee_id,
          work_date: state.data.work_date,
          workday_id: state.data.workday_id,
          proposal_intervals: state.intervals.filter((i) => i.start && i.end),
          proposal_breaks: currentProposalBreaks(tr),
          confirmed_schedule_shift_ids: (state.data.confirmed_schedule_shift_ids || []).filter(Boolean),
          notes: tr.querySelector('.row-notes')?.value || null,
          lock_version: state.data.lock_version,
        };
        if (state.data.match_status === 'ambiguous') {
          const pick = prompt(
            'Asociación ambigua. Indica el/los schedule_shift_id a confirmar (separados por coma):\n' +
              JSON.stringify(state.data.match_candidates || [], null, 2)
          );
          if (!pick) return;
          body.confirmed_schedule_shift_ids = pick
            .split(',')
            .map((x) => Number(x.trim()))
            .filter(Boolean);
        }
        const res = await fetch(app.dataset.proposeUrl, {
          method: 'POST',
          headers: headers(),
          body: JSON.stringify(body),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          alert(Object.values(data.errors || { error: [data.message || 'Error al guardar'] }).flat().join('\n'));
          return;
        }
        tr.dataset.dirty = '0';
        // Preferir el día de la fila guardada para no saltar al lunes.
        if (state.data.work_date) {
          app.dataset.activeDay = state.data.work_date;
        }
        reloadKeepingDay();
      });
    });

    tr.querySelectorAll('.btn-confirm-correction').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const state = rowState(tr);
        if (!state.data.workday_id) {
          alert('No hay jornada fichada para corregir.');
          return;
        }
        const reason = prompt('Motivo obligatorio de la corrección:');
        if (!reason || reason.trim().length < 5) {
          alert('Motivo demasiado corto.');
          return;
        }
        const body = {
          store_id: storeId,
          employee_id: state.data.employee_id,
          work_date: state.data.work_date,
          workday_id: state.data.workday_id,
          proposal_intervals: state.intervals.filter((i) => i.start && i.end),
          proposal_breaks: currentProposalBreaks(tr),
          confirmed_schedule_shift_ids: (state.data.confirmed_schedule_shift_ids || []).filter(Boolean),
          reason: reason.trim(),
          notes: tr.querySelector('.row-notes')?.value || null,
          lock_version: state.data.lock_version,
        };
        const res = await fetch(app.dataset.confirmUrl, {
          method: 'POST',
          headers: headers(),
          body: JSON.stringify(body),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          alert(Object.values(data.errors || { error: [data.message || 'Error'] }).flat().join('\n'));
          return;
        }
        if (state.data.work_date) {
          app.dataset.activeDay = state.data.work_date;
        }
        reloadKeepingDay();
      });
    });

    tr.querySelectorAll('.btn-fill-planned').forEach((btn) => {
      btn.addEventListener('click', () => {
        fillFromPlanned(tr);
      });
    });

    tr.querySelectorAll('.btn-reconcile').forEach((btn) => {
      btn.addEventListener('click', async () => {
        if (btn.disabled || tr.dataset.blocksConfirm === '1') {
          alert('Hay incidencias que bloquean la confirmación. Revísalas en Detalles.');
          return;
        }
        const state = rowState(tr);
        const needsManual =
          btn.dataset.manual === '1' ||
          !state.data.workday_id ||
          !!state.data.can_manual_confirm;

        if (needsManual) {
          await confirmManualWithoutPunches(tr, state);
          return;
        }

        const id = btn.dataset.id;
        if (!id) {
          alert('Guarda la propuesta antes de confirmar.');
          return;
        }
        const lock = btn.dataset.lock;
        const res = await fetch('/workforce/validations/' + id + '/reconcile', {
          method: 'POST',
          headers: headers(),
          body: JSON.stringify({ lock_version: Number(lock) }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          alert(Object.values(data.errors || { error: [data.message || 'No se pudo conciliar'] }).flat().join('\n'));
          return;
        }
        if (state.data.work_date) {
          app.dataset.activeDay = state.data.work_date;
        }
        reloadKeepingDay();
      });
    });

    tr.querySelectorAll('.btn-reopen').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const state = rowState(tr);
        const id = btn.dataset.id;
        const reason = prompt('Motivo de reapertura:');
        if (!reason || reason.trim().length < 5) return;
        const res = await fetch('/workforce/validations/' + id + '/reopen', {
          method: 'POST',
          headers: headers(),
          body: JSON.stringify({ reason: reason.trim() }),
        });
        if (!res.ok) {
          const data = await res.json().catch(() => ({}));
          alert(Object.values(data.errors || { error: ['Error'] }).flat().join('\n'));
          return;
        }
        if (state.data.work_date) {
          app.dataset.activeDay = state.data.work_date;
        }
        reloadKeepingDay();
      });
    });
  });

  function selectedBulkChecks() {
    return [...document.querySelectorAll('.row-check:checked:not(:disabled)')];
  }

  function updateBulkSelectionUi() {
    const n = selectedBulkChecks().length;
    const btn = document.getElementById('btn-bulk-reconcile');
    const counter = document.querySelector('[data-bulk-selected-count]');
    if (btn) {
      btn.disabled = n === 0 || !canReconcile;
      btn.textContent = n > 0 ? 'Confirmar seleccionadas (' + n + ')' : 'Confirmar seleccionadas';
    }
    if (counter) {
      counter.classList.toggle('hidden', n === 0);
      counter.textContent = n + (n === 1 ? ' seleccionada' : ' seleccionadas');
    }
  }

  document.querySelectorAll('.day-select-all').forEach((box) => {
    box.addEventListener('change', () => {
      const section = box.closest('section') || box.closest('table') || document;
      section.querySelectorAll('.row-check:not(:disabled)').forEach((c) => {
        c.checked = box.checked;
      });
      updateBulkSelectionUi();
    });
  });

  document.querySelectorAll('.row-check').forEach((c) => {
    c.addEventListener('change', updateBulkSelectionUi);
  });
  updateBulkSelectionUi();

  const bulkModal = document.getElementById('wv-bulk-modal');
  const bulkForm = document.getElementById('wv-bulk-form');
  let bulkReviewState = null;

  function bulkEscape(text) {
    return String(text || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function renderBulkRow(item, opts) {
    const badge = opts.badge
      ? '<span class="wv-bulk-badge">' + bulkEscape(opts.badge) + '</span>'
      : '';
    const check = opts.checkbox
      ? '<input type="checkbox" class="mt-0.5" data-bulk-include value="' +
        bulkEscape(item.key || item.employee_id + '|' + item.work_date) +
        '" ' +
        (item.include !== false ? 'checked' : '') +
        '>'
      : '';
    const reason = opts.showReason && item.reason
      ? '<div class="text-[11px] text-slate-500 mt-0.5">' + bulkEscape(item.reason) + '</div>'
      : '';
    const hours = item.label || item.planned_label || '—';
    return (
      '<li class="wv-bulk-row" data-bulk-item-key="' +
      bulkEscape(item.key || '') +
      '">' +
      check +
      '<div class="wv-bulk-meta">' +
      '<div class="wv-bulk-name">' +
      bulkEscape(item.employee_name) +
      ' · ' +
      bulkEscape(item.work_date_label || item.work_date) +
      ' ' +
      badge +
      '</div>' +
      '<div class="text-[11px] text-slate-600 dark:text-slate-300 tabular-nums">' +
      bulkEscape(hours) +
      '</div>' +
      reason +
      '</div></li>'
    );
  }

  function fillBulkModal(review) {
    bulkReviewState = review;
    const counts = review.counts || {};
    const ready = review.ready || [];
    const manual = review.needs_manual || [];
    const blocked = review.blocked || [];
    const other = [...(review.done || []), ...(review.closed || []), ...(review.skip || [])];

    bulkModal.querySelector('[data-count-ready]').textContent = String(ready.length);
    bulkModal.querySelector('[data-count-manual]').textContent = String(manual.length);
    bulkModal.querySelector('[data-count-blocked]').textContent = String(blocked.length);
    bulkModal.querySelector('[data-count-other]').textContent = String(other.length);
    bulkModal.querySelector('[data-bulk-summary]').textContent =
      (counts.total || ready.length + manual.length + blocked.length + other.length) +
      ' jornadas en la selección';

    const readySec = bulkModal.querySelector('[data-bulk-section="ready"]');
    const manSec = bulkModal.querySelector('[data-bulk-section="needs_manual"]');
    const blockSec = bulkModal.querySelector('[data-bulk-section="blocked"]');
    const otherSec = bulkModal.querySelector('[data-bulk-section="other"]');

    readySec.classList.toggle('hidden', ready.length === 0);
    manSec.classList.toggle('hidden', manual.length === 0);
    blockSec.classList.toggle('hidden', blocked.length === 0);
    otherSec.classList.toggle('hidden', other.length === 0);

    bulkModal.querySelector('[data-bulk-list-ready]').innerHTML = ready
      .map((i) => renderBulkRow(i, {}))
      .join('');
    bulkModal.querySelector('[data-bulk-list-manual]').innerHTML = manual
      .map((i) => renderBulkRow({ ...i, include: true }, { checkbox: true, badge: 'Sin fichajes' }))
      .join('');
    bulkModal.querySelector('[data-bulk-list-blocked]').innerHTML = blocked
      .map((i) => renderBulkRow(i, { showReason: true }))
      .join('');
    bulkModal.querySelector('[data-bulk-list-other]').innerHTML = other
      .map((i) => renderBulkRow(i, { showReason: true }))
      .join('');

    const err = bulkModal.querySelector('[data-bulk-error]');
    err.classList.add('hidden');
    err.textContent = '';
    const reason = bulkModal.querySelector('[data-bulk-reason]');
    if (reason) reason.value = '';
    const onlyValid = bulkModal.querySelector('[data-bulk-only-valid]');
    if (onlyValid) onlyValid.checked = false;

    const submit = bulkModal.querySelector('[data-bulk-submit]');
    const canSubmit = ready.length > 0 || manual.length > 0;
    if (submit) {
      submit.disabled = !canSubmit;
      submit.textContent =
        'Confirmar' +
        (ready.length + manual.length > 0 ? ' (' + (ready.length + manual.length) + ')' : '');
    }
  }

  document.getElementById('btn-bulk-reconcile')?.addEventListener('click', async () => {
    if (!canReconcile) return;
    const checks = selectedBulkChecks();
    if (!checks.length) {
      alert('Selecciona jornadas elegibles (checkbox activo).');
      return;
    }
    if (!app.dataset.bulkReviewUrl || !bulkModal) {
      alert('Modal de confirmación no disponible.');
      return;
    }

    const items = checks.map((c) => ({
      employee_id: Number(c.dataset.employeeId),
      work_date: c.dataset.workDate,
    }));

    const previewRes = await fetch(app.dataset.bulkReviewUrl, {
      method: 'POST',
      headers: headers(),
      body: JSON.stringify({ store_id: storeId, items }),
    });
    const preview = await previewRes.json().catch(() => ({}));
    if (!previewRes.ok) {
      alert(preview.message || 'No se pudo revisar la selección.');
      return;
    }
    fillBulkModal(preview);
    if (typeof bulkModal.showModal === 'function') {
      bulkModal.showModal();
    }
  });

  bulkModal?.querySelectorAll('[data-bulk-cancel]').forEach((btn) => {
    btn.addEventListener('click', () => bulkModal.close());
  });

  bulkForm?.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!bulkReviewState || !canReconcile) return;
    const submitBtn = bulkForm.querySelector('[data-bulk-submit]');
    if (submitBtn?.disabled) return;

    const onlyValid = !!bulkForm.querySelector('[data-bulk-only-valid]')?.checked;
    const reason = String(bulkForm.querySelector('[data-bulk-reason]')?.value || '').trim();
    const includedKeys = new Set(
      [...bulkForm.querySelectorAll('[data-bulk-include]:checked')].map((c) => c.value)
    );

    const itemsReady = (bulkReviewState.ready || []).map((i) => ({
      employee_id: i.employee_id,
      work_date: i.work_date,
      lock_version: i.lock_version,
      validation_id: i.validation_id,
    }));

    const itemsManual = (bulkReviewState.needs_manual || []).map((i) => {
      const key = i.key || i.employee_id + '|' + i.work_date;
      return {
        employee_id: i.employee_id,
        work_date: i.work_date,
        include: includedKeys.has(key),
        proposal_intervals: i.suggested_intervals || [],
        confirmed_schedule_shift_ids: i.confirmed_schedule_shift_ids || [],
        lock_version: i.lock_version,
      };
    });

    const includedManual = itemsManual.filter((i) => i.include);
    const errEl = bulkForm.querySelector('[data-bulk-error]');
    if (includedManual.length && reason.length < 5) {
      errEl.textContent = 'Indique un motivo (mín. 5 caracteres) para las jornadas sin fichajes incluidas.';
      errEl.classList.remove('hidden');
      return;
    }

    if (!onlyValid && (bulkReviewState.blocked || []).length > 0 && itemsReady.length + includedManual.length === 0) {
      errEl.textContent = 'No hay jornadas válidas. Active «Confirmar solo las válidas» o desmarque las bloqueadas.';
      errEl.classList.remove('hidden');
      return;
    }

    if (itemsReady.length + includedManual.length === 0) {
      errEl.textContent = 'No hay jornadas para confirmar.';
      errEl.classList.remove('hidden');
      return;
    }

    submitBtn.disabled = true;
    const res = await fetch(app.dataset.bulkConfirmUrl, {
      method: 'POST',
      headers: headers(),
      body: JSON.stringify({
        store_id: storeId,
        items_ready: itemsReady,
        items_manual: itemsManual,
        manual_reason: reason || null,
        confirm_only_valid: onlyValid,
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      errEl.textContent =
        data.message ||
        Object.values(data.errors || {})
          .flat()
          .join(' ') ||
        'Error al confirmar.';
      errEl.classList.remove('hidden');
      submitBtn.disabled = false;
      return;
    }

    bulkModal.close();
    const confirmed = (data.confirmed || []).length;
    const excluded = (data.excluded || []).length;
    if (excluded > 0) {
      alert(
        'Confirmadas: ' +
          confirmed +
          '\nExcluidas:\n' +
          (data.excluded || [])
            .map((e) => e.employee_name + ' · ' + e.work_date + ' — ' + e.reason)
            .join('\n')
      );
    }
    reloadKeepingDay();
  });

  window.addEventListener('beforeunload', (e) => {
    if (allowUnloadAfterSave) {
      return;
    }
    if (document.querySelector('.validation-row[data-dirty="1"]')) {
      e.preventDefault();
      e.returnValue = '';
    }
  });

  /* —— Detalles: incidencias + notas compactas —— */
  const popover = document.getElementById('wv-popover');
  const popTitle = popover?.querySelector('[data-pop-title]');
  const popBody = popover?.querySelector('[data-pop-body]');
  const popMore = popover?.querySelector('[data-pop-more]');
  const incidentsModal = document.getElementById('wv-incidents-modal');
  const notesModal = document.getElementById('wv-notes-modal');
  const notesForm = document.getElementById('wv-notes-form');
  const notesTextarea = document.getElementById('wv-notes-textarea');
  const notesMeta = notesModal?.querySelector('[data-notes-meta]');
  const notesSaveBtn = notesModal?.querySelector('[data-notes-save]');
  const notesHint = notesModal?.querySelector('[data-notes-hint]');
  let popAnchor = null;
  let popHideTimer = null;
  let notesRow = null;
  let coarsePointer = window.matchMedia('(hover: none), (pointer: coarse)').matches;

  function incidentIsDanger(text) {
    const l = String(text || '').toLowerCase();
    return (
      l.includes('solap') ||
      l.includes('ambigua') ||
      l.includes('corrección pendiente') ||
      l.includes('incompleto')
    );
  }

  function truncateNote(text, max) {
    const t = String(text || '');
    if (t.length <= max) return { text: t, truncated: false };
    return { text: t.slice(0, max).trimEnd() + '…', truncated: true };
  }

  function readIncidents(tr) {
    const btn = tr.querySelector('[data-open-incidents]');
    if (!btn) return [];
    const raw = btn.getAttribute('data-incidents') || '[]';
    try {
      const parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? parsed : [];
    } catch (_) {
      return [];
    }
  }

  function notesValue(tr) {
    return tr.querySelector('.row-notes')?.value || '';
  }

  function formatWorkDate(isoDate) {
    if (!isoDate) return '';
    const m = String(isoDate).match(/^(\d{4})-(\d{2})-(\d{2})/);
    return m ? m[3] + '/' + m[2] + '/' + m[1] : isoDate;
  }

  function hidePopover() {
    if (!popover) return;
    popover.classList.add('hidden');
    popover.hidden = true;
    popAnchor = null;
    if (popMore) {
      popMore.classList.add('hidden');
      popMore.onclick = null;
    }
  }

  function placePopover(anchor) {
    if (!popover || !anchor) return;
    const rect = anchor.getBoundingClientRect();
    const pad = 8;
    popover.classList.remove('hidden');
    popover.hidden = false;
    // Medir tras mostrar
    const pw = popover.offsetWidth || 220;
    const ph = popover.offsetHeight || 80;
    let left = rect.left + rect.width / 2 - pw / 2;
    let top = rect.bottom + pad;
    if (left < pad) left = pad;
    if (left + pw > window.innerWidth - pad) left = window.innerWidth - pw - pad;
    if (top + ph > window.innerHeight - pad) top = rect.top - ph - pad;
    popover.style.left = Math.max(pad, left) + 'px';
    popover.style.top = Math.max(pad, top) + 'px';
  }

  function showIncidentsPopover(tr, anchor) {
    const list = readIncidents(tr);
    if (!list.length || !popover) return;
    const blocks = tr.dataset.blocksConfirm === '1';
    popTitle.textContent = list.length === 1 ? 'Incidencia' : list.length + ' incidencias';
    popBody.innerHTML = list
      .map((inc) => {
        const danger = incidentIsDanger(inc) || blocks;
        const klass = danger ? 'wv-popover-danger' : 'wv-popover-warn';
        const tag = danger
          ? '<span class="wv-popover-block">Bloquea</span>'
          : '';
        return `<div class="wv-popover-item ${klass}">${escapeHtml(inc)}${tag}</div>`;
      })
      .join('');
    if (popMore) {
      popMore.classList.remove('hidden');
      popMore.textContent = 'Abrir detalle';
      popMore.onclick = (e) => {
        e.preventDefault();
        hidePopover();
        openIncidentsModal(tr);
      };
    }
    popAnchor = anchor;
    placePopover(anchor);
  }

  function showNotesPopover(tr, anchor) {
    const note = notesValue(tr);
    if (!note || !popover) return;
    const cut = truncateNote(note, 140);
    popTitle.textContent = 'Nota';
    popBody.textContent = cut.text;
    if (popMore) {
      if (cut.truncated || canPropose) {
        popMore.classList.remove('hidden');
        popMore.textContent = canPropose ? 'Editar' : 'Ver completo';
        popMore.onclick = (e) => {
          e.preventDefault();
          hidePopover();
          openNotesModal(tr);
        };
      } else {
        popMore.classList.add('hidden');
      }
    }
    popAnchor = anchor;
    placePopover(anchor);
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function openIncidentsModal(tr) {
    if (!incidentsModal) return;
    const state = rowState(tr);
    const list = readIncidents(tr);
    const blocks = tr.dataset.blocksConfirm === '1';
    const meta = incidentsModal.querySelector('[data-inc-meta]');
    const listEl = incidentsModal.querySelector('[data-inc-list]');
    const correct = incidentsModal.querySelector('[data-inc-correct]');
    if (meta) {
      meta.textContent =
        (state.data.employee_name || 'Empleado') +
        ' · ' +
        formatWorkDate(state.data.work_date);
    }
    if (listEl) {
      listEl.innerHTML = list
        .map((inc) => {
          const danger = incidentIsDanger(inc) || blocks;
          return (
            '<div class="wv-inc-row">' +
            `<span class="wv-inc-dot${danger ? ' is-danger' : ''}" aria-hidden="true"></span>` +
            '<div>' +
            `<div>${escapeHtml(inc)}</div>` +
            (danger ? '<span class="wv-inc-block-tag">Bloquea confirmación</span>' : '') +
            '</div></div>'
          );
        })
        .join('');
    }
    if (correct) {
      const url = tr.querySelector('[data-correction-url]')?.textContent?.trim();
      if (url && app.dataset.canCorrect === '1') {
        correct.href = url;
        correct.classList.remove('hidden');
      } else {
        correct.classList.add('hidden');
        correct.removeAttribute('href');
      }
    }
    hidePopover();
    if (typeof incidentsModal.showModal === 'function') incidentsModal.showModal();
  }

  function openNotesModal(tr) {
    if (!notesModal || !notesTextarea) return;
    const state = rowState(tr);
    notesRow = tr;
    const note = notesValue(tr);
    notesTextarea.value = note;
    notesTextarea.readOnly = !canPropose;
    notesTextarea.disabled = !canPropose;
    if (notesMeta) {
      notesMeta.textContent =
        (state.data.employee_name || 'Empleado') +
        ' · ' +
        formatWorkDate(state.data.work_date);
    }
    if (notesSaveBtn) notesSaveBtn.classList.toggle('hidden', !canPropose);
    if (notesHint) {
      notesHint.textContent = canPropose
        ? 'Se guarda con la jornada. Las modificaciones quedan auditadas.'
        : 'Solo lectura: no tienes permiso para editar notas.';
    }
    document.getElementById('wv-notes-title').textContent = note ? (canPropose ? 'Editar nota' : 'Nota') : 'Añadir nota';
    hidePopover();
    if (typeof notesModal.showModal === 'function') notesModal.showModal();
    if (canPropose) {
      setTimeout(() => notesTextarea.focus(), 30);
    }
  }

  function syncNotesIcon(tr, note) {
    const wrap = tr.querySelector('[data-details]');
    if (!wrap) return;
    const hidden = wrap.querySelector('.row-notes');
    if (hidden) hidden.value = note || '';
    const state = rowState(tr);
    if (state.data) state.data.notes = note || null;

    wrap.querySelectorAll('[data-open-notes]').forEach((el) => el.remove());
    if (note) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'wv-icon-btn wv-note-btn';
      btn.setAttribute('data-open-notes', '');
      btn.setAttribute('aria-label', 'Ver nota');
      btn.title = 'Ver nota';
      btn.innerHTML =
        '<svg class="wv-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M4 3a2 2 0 00-2 2v10a2 2 0 002 2h8.586a2 2 0 001.414-.586l2.414-2.414A2 2 0 0017 12.586V5a2 2 0 00-2-2H4zm8 12.586V13a1 1 0 011-1h2.586L12 15.586z"/></svg>';
      wrap.appendChild(btn);
      wireDetailsButton(tr, btn);
    } else if (canPropose) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'wv-icon-btn wv-note-add';
      btn.setAttribute('data-open-notes', '');
      btn.setAttribute('data-notes-empty', '1');
      btn.setAttribute('aria-label', 'Añadir nota');
      btn.title = 'Añadir nota';
      btn.innerHTML =
        '<svg class="wv-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>';
      wrap.appendChild(btn);
      wireDetailsButton(tr, btn);
    }
  }

  async function saveNotesFromModal() {
    if (!canPropose || !notesRow) return;
    const tr = notesRow;
    const state = rowState(tr);
    const note = (notesTextarea?.value || '').trim();
    const existing =
      Array.isArray(state.data.proposal?.intervals) && state.data.proposal.intervals.length
        ? state.data.proposal.intervals
        : [];
    const live = state.intervals.filter((i) => i.start && i.end);
    const body = {
      store_id: storeId,
      employee_id: state.data.employee_id,
      work_date: state.data.work_date,
      workday_id: state.data.workday_id,
      proposal_intervals: live.length ? live : existing.length ? existing : null,
      proposal_breaks: currentProposalBreaks(tr),
      confirmed_schedule_shift_ids: (state.data.confirmed_schedule_shift_ids || []).filter(Boolean),
      notes: note || null,
      lock_version: state.data.lock_version,
    };
    if (notesSaveBtn) notesSaveBtn.disabled = true;
    try {
      const res = await fetch(app.dataset.proposeUrl, {
        method: 'POST',
        headers: headers(),
        body: JSON.stringify(body),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        alert(Object.values(data.errors || { error: [data.message || 'Error al guardar la nota'] }).flat().join('\n'));
        return;
      }
      const validation = data.validation || {};
      if (validation.lock_version != null) {
        state.data.lock_version = validation.lock_version;
        const reconcileBtn = tr.querySelector('.btn-reconcile');
        if (reconcileBtn) reconcileBtn.dataset.lock = String(validation.lock_version);
      }
      state.data.notes = validation.notes != null ? validation.notes : note || null;
      syncNotesIcon(tr, state.data.notes || '');
      tr.dataset.dirty = '0';
      if (typeof notesModal.close === 'function') notesModal.close();
    } finally {
      if (notesSaveBtn) notesSaveBtn.disabled = false;
    }
  }

  function wireDetailsButton(tr, btn) {
    const isInc = btn.hasAttribute('data-open-incidents');
    const isNote = btn.hasAttribute('data-open-notes');

    btn.addEventListener('mouseenter', () => {
      if (coarsePointer) return;
      clearTimeout(popHideTimer);
      if (isInc) showIncidentsPopover(tr, btn);
      else if (isNote && notesValue(tr)) showNotesPopover(tr, btn);
    });
    btn.addEventListener('mouseleave', () => {
      if (coarsePointer) return;
      popHideTimer = setTimeout(() => {
        if (!popover?.matches(':hover') && popAnchor === btn) hidePopover();
      }, 160);
    });
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      if (isInc) {
        if (coarsePointer && popover && !popover.hidden && popAnchor === btn) {
          hidePopover();
          openIncidentsModal(tr);
          return;
        }
        if (coarsePointer) {
          showIncidentsPopover(tr, btn);
          return;
        }
        openIncidentsModal(tr);
        return;
      }
      if (isNote) {
        if (coarsePointer && !notesValue(tr)) {
          openNotesModal(tr);
          return;
        }
        if (coarsePointer && notesValue(tr) && popover && !popover.hidden && popAnchor === btn) {
          hidePopover();
          openNotesModal(tr);
          return;
        }
        if (coarsePointer && notesValue(tr)) {
          showNotesPopover(tr, btn);
          return;
        }
        openNotesModal(tr);
      }
    });
  }

  document.querySelectorAll('.validation-row').forEach((tr) => {
    tr.querySelectorAll('[data-open-incidents], [data-open-notes]').forEach((btn) => {
      wireDetailsButton(tr, btn);
    });
  });

  popover?.addEventListener('mouseenter', () => clearTimeout(popHideTimer));
  popover?.addEventListener('mouseleave', () => {
    popHideTimer = setTimeout(hidePopover, 120);
  });

  document.addEventListener('click', (e) => {
    if (!popover || popover.hidden) return;
    if (popover.contains(e.target) || (popAnchor && popAnchor.contains(e.target))) return;
    hidePopover();
  });

  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    hidePopover();
    if (incidentsModal?.open) incidentsModal.close();
    if (notesModal?.open) notesModal.close();
  });

  notesForm?.addEventListener('submit', (e) => {
    e.preventDefault();
    saveNotesFromModal();
  });
  notesModal?.querySelectorAll('[data-notes-cancel]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (typeof notesModal.close === 'function') notesModal.close();
    });
  });

  // Clic en backdrop de dialog nativo ya cierra; asegurar Escape cubierto arriba.
})();

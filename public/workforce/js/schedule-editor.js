/**
 * Fintrax Workforce · editor de planificación (borrador).
 * Primer clic en celda la selecciona. Segundo clic abre el drawer.
 * Arrastrar, Mayús o Ctrl/Cmd+clic seleccionan varias para copiar y pegar.
 */
(function () {
  const app = document.getElementById('schedule-app');
  if (!app || app.dataset.canEdit !== '1') return;

  let csrf = app.dataset.csrf;
  const planVersionId = app.dataset.planVersionId;
  const pasteUrl = app.dataset.pasteUrl;
  const transferWeekUrl = app.dataset.transferWeekUrl;
  const undoTransferWeekUrl = app.dataset.undoTransferWeekUrl;
  const bulkRoleUrl = app.dataset.bulkRoleUrl;
  const shiftStoreUrl = app.dataset.shiftStoreUrl;
  const absenceStoreUrl = app.dataset.absenceStoreUrl;
  const viewMode = app.dataset.viewMode || 'week';
  const storeName = app.dataset.storeName || '';

  const drawer = document.getElementById('schedule-drawer');
  const backdrop = document.getElementById('schedule-drawer-backdrop');
  const formShift = document.getElementById('form-shift');
  const formAbsence = document.getElementById('form-absence');
  const errBox = document.getElementById('drawer-errors');

  const UNDO_KEY = 'wf_schedule_undo_' + planVersionId;
  const REDO_KEY = 'wf_schedule_redo_' + planVersionId;
  const TOAST_KEY = 'wf_schedule_toast_' + planVersionId;

  function readStack(key) {
    try {
      const raw = sessionStorage.getItem(key);
      const parsed = raw ? JSON.parse(raw) : [];
      return Array.isArray(parsed) ? parsed : [];
    } catch (_) {
      return [];
    }
  }

  function writeStack(key, value) {
    try {
      sessionStorage.setItem(key, JSON.stringify(value || []));
    } catch (_) {}
  }

  const state = {
    selected: new Set(),
    clipboard: null,
    undoStack: readStack(UNDO_KEY),
    redoStack: readStack(REDO_KEY),
    selecting: false,
    didDragSelect: false,
    anchorCell: null,
    tab: 'shift',
    mode: 'create',
  };

  function persistHistory() {
    writeStack(UNDO_KEY, state.undoStack);
    writeStack(REDO_KEY, state.redoStack);
  }

  function isTypingTarget(el) {
    if (!el) return false;
    const tag = (el.tagName || '').toLowerCase();
    return tag === 'input' || tag === 'textarea' || tag === 'select' || el.isContentEditable;
  }

  function cellKey(cell) {
    return (cell.dataset.employeeId || 'u') + '|' + cell.dataset.date;
  }

  function clearSelection() {
    document.querySelectorAll('.schedule-cell.selected').forEach((c) => {
      c.classList.remove('selected', 'ring-2', 'ring-brand-500', 'bg-brand-50', 'dark:bg-brand-900/20');
    });
    state.selected.clear();
  }

  function selectCell(cell, additive) {
    if (!additive) clearSelection();
    cell.classList.add('selected', 'ring-2', 'ring-brand-500');
    state.selected.add(cellKey(cell));
    state.anchorCell = cell;
  }

  function selectRange(from, to) {
    clearSelection();
    const cells = Array.from(document.querySelectorAll('.schedule-cell'));
    const a = cells.indexOf(from);
    const b = cells.indexOf(to);
    if (a < 0 || b < 0) return;
    const [lo, hi] = a < b ? [a, b] : [b, a];
    for (let i = lo; i <= hi; i++) {
      cells[i].classList.add('selected', 'ring-2', 'ring-brand-500');
      state.selected.add(cellKey(cells[i]));
    }
  }

  function setTab(tab) {
    state.tab = tab;
    document.querySelectorAll('.drawer-tab').forEach((btn) => {
      const active = btn.dataset.tab === tab;
      btn.classList.toggle('bg-brand-50', active);
      btn.classList.toggle('dark:bg-brand-900/30', active);
      btn.classList.toggle('text-brand-700', active);
      btn.classList.toggle('dark:text-brand-300', active);
      btn.classList.toggle('text-slate-500', !active);
    });
    const showShift = tab === 'shift';
    const showAbsence = tab === 'absence';
    formShift.classList.toggle('hidden', !showShift);
    formShift.classList.toggle('flex', showShift);
    formAbsence.classList.toggle('hidden', !showAbsence);
    formAbsence.classList.toggle('flex', showAbsence);
  }

  function openDrawer() {
    drawer.classList.remove('translate-x-full');
    drawer.setAttribute('aria-hidden', 'false');
    backdrop.classList.remove('hidden');
  }

  function closeDrawer() {
    drawer.classList.add('translate-x-full');
    drawer.setAttribute('aria-hidden', 'true');
    backdrop.classList.add('hidden');
    errBox.classList.add('hidden');
    errBox.textContent = '';
  }

  function formatDateLabel(iso) {
    if (!iso) return '—';
    const [y, m, d] = iso.split('-');
    return d + '/' + m + '/' + y;
  }

  function minutesBetween(start, end) {
    if (!start || !end) return 0;
    const [sh, sm] = start.split(':').map(Number);
    const [eh, em] = end.split(':').map(Number);
    let mins = eh * 60 + em - (sh * 60 + sm);
    if (mins <= 0) mins += 24 * 60;
    return mins;
  }

  function updateDuration() {
    const s1 = document.getElementById('shift_start').value;
    const e1 = document.getElementById('shift_end').value;
    const s2 = document.getElementById('shift_start_2').value;
    const e2 = document.getElementById('shift_end_2').value;
    const br = Number(document.getElementById('shift_break').value || 0);
    let total = minutesBetween(s1, e1);
    if (s2 && e2) total += minutesBetween(s2, e2);
    total = Math.max(0, total - br);
    const el = document.getElementById('shift-duration');
    if (el) el.textContent = Math.floor(total / 60) + ':' + String(total % 60).padStart(2, '0');
  }

  function contrastOnHex(hex) {
    const raw = String(hex || '').replace('#', '');
    if (raw.length !== 6) return '#ffffff';
    const r = parseInt(raw.slice(0, 2), 16);
    const g = parseInt(raw.slice(2, 4), 16);
    const b = parseInt(raw.slice(4, 6), 16);
    const luma = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
    return luma > 0.62 ? '#0f172a' : '#ffffff';
  }

  function updateRolePreview() {
    const sel = document.getElementById('shift_role_id');
    const opt = sel?.options?.[sel.selectedIndex];
    const color = opt?.dataset?.color || '#94a3b8';
    const preview = document.getElementById('role-color-preview');
    if (!preview) return;
    const hasRole = Boolean(opt?.value);
    preview.style.backgroundColor = color;
    preview.style.color = contrastOnHex(color);
    preview.textContent = hasRole ? (opt.textContent || '·').trim().charAt(0).toUpperCase() : 'N';
    preview.title = hasRole
      ? ('Color de «' + (opt.textContent || '').trim() + '» en el calendario')
      : 'Sin puesto: color neutro en el calendario';
    preview.setAttribute('aria-label', preview.title);

    // Sugerir descanso del puesto solo al crear un turno nuevo (no al editar publicados/borradores existentes).
    const shiftId = document.getElementById('shift_id')?.value;
    const breakInput = document.getElementById('shift_break');
    if (!shiftId && breakInput && opt) {
      const suggested = Number(opt.dataset?.defaultBreak || 0);
      if (!Number.isNaN(suggested)) {
        breakInput.value = String(Math.max(0, suggested));
        updateDuration();
      }
    }
  }

  function syncRepeatSelectAll(selector, buttonId) {
    const boxes = [...document.querySelectorAll(selector)];
    const btn = document.getElementById(buttonId);
    if (!btn || !boxes.length) return;
    const enabled = boxes.filter((b) => !b.disabled);
    const allOn = enabled.length > 0 && enabled.every((b) => b.checked);
    btn.textContent = allOn ? 'Quitar todos' : 'Seleccionar todos';
    btn.disabled = enabled.length === 0;
    btn.classList.toggle('opacity-40', btn.disabled);
    btn.classList.toggle('pointer-events-none', btn.disabled);
  }

  function bindRepeatSelectAll(selector, buttonId) {
    const btn = document.getElementById(buttonId);
    if (!btn) return;
    btn.addEventListener('click', () => {
      const boxes = [...document.querySelectorAll(selector)].filter((b) => !b.disabled);
      if (!boxes.length) return;
      const allOn = boxes.every((b) => b.checked);
      boxes.forEach((b) => {
        b.checked = !allOn;
      });
      syncRepeatSelectAll(selector, buttonId);
    });
    document.querySelectorAll(selector).forEach((box) => {
      box.addEventListener('change', () => syncRepeatSelectAll(selector, buttonId));
    });
  }

  function resetShiftForm(ctx) {
    document.getElementById('shift_id').value = '';
    document.getElementById('shift_date').value = ctx.date || '';
    document.getElementById('shift_date_display').value = ctx.date || '';
    document.getElementById('shift_employee_id').value = ctx.employeeId || '';
    document.getElementById('shift_role_id').value = '';
    document.getElementById('shift_start').value = '09:00';
    document.getElementById('shift_end').value = '17:00';
    document.getElementById('shift_start_2').value = '';
    document.getElementById('shift_end_2').value = '';
    document.getElementById('shift_break').value = '0';
    document.getElementById('shift_notes').value = '';
    formShift.querySelectorAll('.shift-repeat-day').forEach((checkbox) => {
      checkbox.checked = false;
      checkbox.disabled = state.mode !== 'create';
    });
    syncRepeatSelectAll('.shift-repeat-day', 'shift-repeat-select-all');
    updateDuration();
    updateRolePreview();
  }

  function resetAbsenceForm(ctx) {
    document.getElementById('absence_id').value = '';
    document.getElementById('absence_date').value = ctx.date || '';
    document.getElementById('absence_date_display').value = ctx.date || '';
    document.getElementById('absence_employee_id').value = ctx.employeeId || '';
    document.getElementById('absence_mode').value = 'day';
    document.getElementById('absence_hours').value = '8';
    document.getElementById('absence_notes').value = '';
    document.getElementById('absence-hours-wrap').classList.add('hidden');
    formAbsence.querySelectorAll('.absence-repeat-day').forEach((checkbox) => {
      checkbox.checked = false;
      checkbox.disabled = state.mode !== 'create';
    });
    syncRepeatSelectAll('.absence-repeat-day', 'absence-repeat-select-all');
  }

  function openCreate(ctx, tab) {
    state.mode = 'create';
    document.getElementById('drawer-title').textContent = 'Crear planificación';
    document.getElementById('drawer-context').textContent =
      (ctx.employeeName || 'Sin asignar') + ' · ' + formatDateLabel(ctx.date);
    document.getElementById('drawer-store').textContent = storeName;
    resetShiftForm(ctx);
    resetAbsenceForm(ctx);
    setTab(tab || 'shift');
    // Ausencia requiere empleado
    if (!ctx.employeeId && tab === 'absence') {
      setTab('shift');
    }
    openDrawer();
  }

  function openEditShift(block) {
    state.mode = 'edit-shift';
    const slots = (() => {
      try { return JSON.parse(block.dataset.slots || '[]'); } catch (_) { return []; }
    })();
    const date = (slots[0]?.starts_at || block.dataset.startsAt || '').slice(0, 10);
    const employeeId = block.dataset.employeeId || '';
    const name = employeeId
      ? (document.querySelector('tr[data-employee-id="' + employeeId + '"]')?.dataset.employeeName || 'Empleado')
      : 'Sin asignar';

    document.getElementById('drawer-title').textContent = 'Editar turno';
    document.getElementById('drawer-context').textContent = name + ' · ' + formatDateLabel(date);
    document.getElementById('drawer-store').textContent = storeName;

    resetShiftForm({ date, employeeId });
    document.getElementById('shift_id').value = block.dataset.shiftId || '';
    document.getElementById('shift_role_id').value = block.dataset.roleId || '';
    document.getElementById('shift_break').value = block.dataset.break || '0';
    document.getElementById('shift_notes').value = block.dataset.notes || '';
    if (slots[0]) {
      document.getElementById('shift_start').value = slots[0].start_time || '09:00';
      document.getElementById('shift_end').value = slots[0].end_time || '17:00';
    }
    if (slots[1]) {
      document.getElementById('shift_start_2').value = slots[1].start_time || '';
      document.getElementById('shift_end_2').value = slots[1].end_time || '';
    }
    updateDuration();
    updateRolePreview();
    setTab('shift');
    openDrawer();
  }

  function openEditAbsence(block) {
    state.mode = 'edit-absence';
    const date = block.dataset.startsOn;
    const employeeId = block.dataset.employeeId || '';
    const name = document.querySelector('tr[data-employee-id="' + employeeId + '"]')?.dataset.employeeName || 'Empleado';

    document.getElementById('drawer-title').textContent = 'Editar ausencia';
    document.getElementById('drawer-context').textContent = name + ' · ' + formatDateLabel(date);
    document.getElementById('drawer-store').textContent = storeName;

    resetAbsenceForm({ date, employeeId });
    document.getElementById('absence_id').value = block.dataset.absenceId || '';
    document.getElementById('absence_type_id').value = block.dataset.absenceTypeId || '';
    document.getElementById('absence_mode').value = block.dataset.coverageMode || 'day';
    document.getElementById('absence_notes').value = block.dataset.notes || '';
    if (block.dataset.coveredMinutes) {
      document.getElementById('absence_hours').value = String(Number(block.dataset.coveredMinutes) / 60);
    }
    document.getElementById('absence-hours-wrap').classList.toggle('hidden', document.getElementById('absence_mode').value !== 'custom');
    setTab('absence');
    openDrawer();
  }

  function jsonHeaders() {
    return {
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': csrf,
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
    };
  }

  async function refreshDrawerToken() {
    const response = await fetch(window.location.href, {
      cache: 'no-store',
      credentials: 'same-origin',
      redirect: 'manual',
    });
    if (!response.ok) return false;

    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    const current = page.getElementById('schedule-app')?.dataset;
    // Reintentar solo si la sesión actual puede editar el mismo borrador con la misma cuenta.
    if (!current?.csrf || current.canEdit !== '1' || current.userId !== app.dataset.userId ||
        current.planVersionId !== planVersionId) return false;

    csrf = current.csrf;
    return true;
  }

  async function saveScheduleItem(url, body) {
    const post = () => fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      redirect: 'manual',
      headers: jsonHeaders(),
      body: JSON.stringify(body),
    });
    const response = await post();
    if (response.status === 419 && await refreshDrawerToken().catch(() => false)) {
      return post();
    }
    return response;
  }

  function refreshCalendarPage() {
    const url = new URL(window.location.href);
    url.searchParams.set('_', String(Date.now()));
    window.location.replace(url.toString());
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function findCell(date, employeeId) {
    const emp = employeeId == null || employeeId === '' ? '' : String(employeeId);
    return document.querySelector('.schedule-cell[data-date="' + date + '"][data-employee-id="' + emp + '"]');
  }

  function shiftBlockHtml(shift, slot) {
    const slotsJson = JSON.stringify(shift.slots || []).replace(/'/g, '&#39;');
    return (
      '<div class="schedule-shift mb-1.5 rounded-lg px-2 py-1.5 text-[11px] font-semibold shadow-sm cursor-pointer select-none ring-1 ring-black/5"' +
      ' style="background-color:' + escapeHtml(shift.role_color) + ';color:' + escapeHtml(shift.text_color) + ';"' +
      ' draggable="true"' +
      ' data-kind="shift"' +
      ' data-shift-id="' + shift.id + '"' +
      ' data-employee-id="' + (shift.employee_id ?? '') + '"' +
      ' data-role-id="' + (shift.schedule_role_id ?? '') + '"' +
      ' data-break="' + (shift.planned_break_minutes || 0) + '"' +
      ' data-notes="' + escapeHtml(shift.notes || '') + '"' +
      ' data-starts-at="' + escapeHtml(slot.starts_at) + '"' +
      ' data-ends-at="' + escapeHtml(slot.ends_at) + '"' +
      " data-slots='" + slotsJson + "'" +
      ' title="' + escapeHtml(shift.role_name) + ' ' + slot.start_time + '–' + slot.end_time + '">' +
      '<div class="flex items-center justify-between gap-1">' +
      '<span class="tabular-nums">' + slot.start_time + '–' + slot.end_time + '</span>' +
      '<button type="button" class="schedule-shift-delete opacity-70 hover:opacity-100" data-shift-id="' + shift.id + '" title="Eliminar">×</button>' +
      '</div>' +
      '<div class="truncate opacity-95">' + escapeHtml(shift.role_name) + '</div>' +
      '</div>'
    );
  }

  function absenceBlockHtml(absence) {
    return (
      '<div class="schedule-absence mb-1.5 rounded-lg bg-slate-300 dark:bg-slate-600 px-2 py-1.5 text-[11px] font-semibold text-slate-800 dark:text-slate-100 cursor-pointer select-none ring-1 ring-slate-400/40"' +
      ' data-kind="absence"' +
      ' data-absence-id="' + absence.id + '"' +
      ' data-employee-id="' + absence.employee_id + '"' +
      ' data-absence-type-id="' + absence.absence_type_id + '"' +
      ' data-starts-on="' + absence.starts_on + '"' +
      ' data-ends-on="' + absence.ends_on + '"' +
      ' data-coverage-mode="' + escapeHtml(absence.coverage_mode) + '"' +
      ' data-covered-minutes="' + (absence.covered_minutes ?? '') + '"' +
      ' data-notes="' + escapeHtml(absence.notes || '') + '"' +
      ' title="Ausencia (siempre en gris)">' +
      '<div class="flex items-center justify-between gap-1">' +
      '<span class="truncate">' + escapeHtml(absence.type_name) + '</span>' +
      '<button type="button" class="schedule-absence-delete opacity-70 hover:opacity-100 text-rose-700 dark:text-rose-300" data-absence-id="' + absence.id + '" title="Eliminar">×</button>' +
      '</div>' +
      '<div class="text-[10px] font-medium opacity-80">' + escapeHtml(absence.coverage_label || 'Todo el día') + '</div>' +
      '</div>'
    );
  }

  function paintShifts(shifts) {
    (shifts || []).forEach((shift) => {
      document.querySelectorAll('.schedule-shift[data-shift-id="' + shift.id + '"]').forEach((el) => el.remove());
      (shift.slots || []).forEach((slot) => {
        const cell = findCell(slot.date, shift.employee_id);
        if (!cell) return;
        cell.insertAdjacentHTML('beforeend', shiftBlockHtml(shift, slot));
      });
    });
  }

  function paintAbsences(absences) {
    (absences || []).forEach((absence) => {
      document.querySelectorAll('.schedule-absence[data-absence-id="' + absence.id + '"]').forEach((el) => el.remove());
      const start = new Date(absence.starts_on + 'T12:00:00');
      const end = new Date(absence.ends_on + 'T12:00:00');
      for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
        const date = d.toISOString().slice(0, 10);
        const cell = findCell(date, absence.employee_id);
        if (!cell) continue;
        cell.insertAdjacentHTML('beforeend', absenceBlockHtml(absence));
      }
    });
  }

  async function saveDrawer() {
    errBox.classList.add('hidden');
    errBox.textContent = '';
    const saveBtn = document.getElementById('drawer-save');
    if (saveBtn) {
      saveBtn.disabled = true;
      saveBtn.textContent = 'Guardando…';
    }

    try {
      if (state.tab === 'shift') {
        const date = document.getElementById('shift_date_display').value;
        document.getElementById('shift_date').value = date;
        const shiftId = document.getElementById('shift_id').value;
        const body = {
          plan_version_id: Number(planVersionId),
          employee_id: document.getElementById('shift_employee_id').value || null,
          schedule_role_id: document.getElementById('shift_role_id').value || null,
          planned_break_minutes: Number(document.getElementById('shift_break').value || 0),
          notes: document.getElementById('shift_notes').value || null,
          date,
          start_time: document.getElementById('shift_start').value,
          end_time: document.getElementById('shift_end').value,
          start_time_2: document.getElementById('shift_start_2').value || null,
          end_time_2: document.getElementById('shift_end_2').value || null,
        };
        if (!shiftId) {
          body.repeat_weekdays = [...formShift.querySelectorAll('.shift-repeat-day:checked')].map((c) => Number(c.value));
        }
        const url = shiftId
          ? '/workforce/schedules/shifts/' + shiftId + '/update'
          : shiftStoreUrl;
        const res = await saveScheduleItem(url, body);
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          showSaveError(res, data);
          return;
        }
        // Siempre recargar para sincronizar con el borrador del servidor
        // (evita turnos “fantasma” en BD que no se ven y luego dan solape).
        if (Array.isArray(data.shifts) && data.shifts.length) {
          paintShifts(data.shifts);
        }
        closeDrawer();
        refreshCalendarPage();
        return;
      }

      const employeeId = document.getElementById('absence_employee_id').value;
      if (!employeeId) {
        errBox.textContent = 'Selecciona un empleado para la ausencia.';
        errBox.classList.remove('hidden');
        return;
      }
      const date = document.getElementById('absence_date_display').value;
      document.getElementById('absence_date').value = date;
      const absenceId = document.getElementById('absence_id').value;
      const body = {
        plan_version_id: Number(planVersionId),
        employee_id: Number(employeeId),
        absence_type_id: Number(document.getElementById('absence_type_id').value),
        date,
        starts_on: date,
        ends_on: date,
        coverage_mode: document.getElementById('absence_mode').value,
        custom_hours: document.getElementById('absence_hours').value,
        notes: document.getElementById('absence_notes').value || null,
      };
      if (!absenceId) {
        body.repeat_weekdays = [...formAbsence.querySelectorAll('.absence-repeat-day:checked')].map((c) => Number(c.value));
      }
      const url = absenceId
        ? '/workforce/schedules/absences/' + absenceId + '/update'
        : absenceStoreUrl;
      const res = await saveScheduleItem(url, body);
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        showSaveError(res, data);
        return;
      }
      if (Array.isArray(data.absences) && data.absences.length) {
        paintAbsences(data.absences);
      }
      closeDrawer();
      refreshCalendarPage();
    } catch (err) {
      errBox.textContent = 'Error de red al guardar. Reintenta.';
      errBox.classList.remove('hidden');
    } finally {
      if (saveBtn) {
        saveBtn.disabled = false;
        saveBtn.textContent = 'Guardar';
      }
    }
  }

  function showSaveError(response, data) {
    let msg = data.message || 'No se pudo guardar.';
    if (response.status === 419 || response.status === 401 || response.type === 'opaqueredirect') {
      msg = 'No se pudo confirmar la sesión o el borrador. Los datos siguen en el formulario. Revisa tu sesión antes de volver a guardar.';
    } else if (data.errors) {
      msg = Object.values(data.errors).flat().join(' ');
    }
    errBox.textContent = msg;
    errBox.classList.remove('hidden');
  }

  // Cell / block interactions
  document.querySelectorAll('.schedule-cell').forEach((cell) => {
    cell.addEventListener('click', (e) => {
      const delShift = e.target.closest('.schedule-shift-delete');
      if (delShift) {
        e.preventDefault();
        e.stopPropagation();
        deleteShift(delShift.dataset.shiftId);
        return;
      }
      const delAbs = e.target.closest('.schedule-absence-delete');
      if (delAbs) {
        e.preventDefault();
        e.stopPropagation();
        deleteAbsence(delAbs.dataset.absenceId);
        return;
      }
      if (state.didDragSelect) {
        state.didDragSelect = false;
        return;
      }

      const shiftBlock = e.target.closest('.schedule-shift');
      const absBlock = e.target.closest('.schedule-absence');

      if (e.shiftKey && state.anchorCell) {
        selectRange(state.anchorCell, cell);
        return;
      }
      if (e.metaKey || e.ctrlKey) {
        selectCell(cell, true);
        return;
      }

      const alreadyFocused = state.anchorCell === cell
        && cell.classList.contains('selected')
        && state.selected.size === 1;

      if (!alreadyFocused) {
        selectCell(cell, false);
        closeDrawer();
        return;
      }

      if (shiftBlock) {
        openEditShift(shiftBlock);
        return;
      }
      if (absBlock) {
        openEditAbsence(absBlock);
        return;
      }

      openCreate({
        date: cell.dataset.date,
        employeeId: cell.dataset.employeeId || '',
        employeeName: cell.dataset.employeeName || 'Sin asignar',
      }, 'shift');
    });

    cell.addEventListener('mousedown', (e) => {
      if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey) return;
      if (e.target.closest('.schedule-shift, .schedule-absence, button')) return;
      state.selecting = true;
      state.didDragSelect = false;
      state.anchorCell = cell;
    });
    cell.addEventListener('mouseenter', () => {
      if (!state.selecting || !state.anchorCell || state.anchorCell === cell) return;
      state.didDragSelect = true;
      selectRange(state.anchorCell, cell);
    });
  });
  document.addEventListener('mouseup', (e) => {
    state.selecting = false;
    if (!state.didDragSelect) return;
    const cell = e.target.closest?.('.schedule-cell');
    if (cell !== state.anchorCell) state.didDragSelect = false;
  });

  async function deleteShift(id) {
    if (!id || !confirm('¿Eliminar turno del borrador?')) return;
    const res = await fetch('/workforce/schedules/shifts/' + id + '/delete', {
      method: 'POST',
      headers: jsonHeaders(),
      body: '{}',
    });
    if (res.ok) {
      document.querySelectorAll('.schedule-shift[data-shift-id="' + id + '"]').forEach((el) => el.remove());
      return;
    }
    refreshCalendarPage();
  }

  async function deleteAbsence(id) {
    if (!id || !confirm('¿Eliminar ausencia del borrador?')) return;
    const res = await fetch('/workforce/schedules/absences/' + id + '/delete', {
      method: 'POST',
      headers: jsonHeaders(),
      body: '{}',
    });
    if (res.ok) {
      document.querySelectorAll('.schedule-absence[data-absence-id="' + id + '"]').forEach((el) => el.remove());
      return;
    }
    refreshCalendarPage();
  }

  document.querySelectorAll('.drawer-tab').forEach((btn) => {
    btn.addEventListener('click', () => setTab(btn.dataset.tab));
  });
  document.getElementById('drawer-close')?.addEventListener('click', closeDrawer);
  document.getElementById('drawer-cancel')?.addEventListener('click', closeDrawer);
  backdrop?.addEventListener('click', closeDrawer);
  document.getElementById('drawer-save')?.addEventListener('click', saveDrawer);
  document.getElementById('btn-open-editor')?.addEventListener('click', () => {
    openCreate({ date: new Date().toISOString().slice(0, 10), employeeId: '', employeeName: 'Sin asignar' }, 'shift');
  });
  document.getElementById('btn-copy-week')?.addEventListener('click', () => {
    document.getElementById('modal-copy-week')?.showModal();
  });

  ['shift_start', 'shift_end', 'shift_start_2', 'shift_end_2', 'shift_break'].forEach((id) => {
    document.getElementById(id)?.addEventListener('input', updateDuration);
  });
  document.getElementById('shift_role_id')?.addEventListener('change', updateRolePreview);
  bindRepeatSelectAll('.shift-repeat-day', 'shift-repeat-select-all');
  bindRepeatSelectAll('.absence-repeat-day', 'absence-repeat-select-all');
  document.getElementById('shift_date_display')?.addEventListener('change', (e) => {
    document.getElementById('shift_date').value = e.target.value;
  });
  document.getElementById('absence_date_display')?.addEventListener('change', (e) => {
    document.getElementById('absence_date').value = e.target.value;
  });
  document.getElementById('absence_mode')?.addEventListener('change', (e) => {
    document.getElementById('absence-hours-wrap').classList.toggle('hidden', e.target.value !== 'custom');
  });
  document.getElementById('absence_type_id')?.addEventListener('change', (e) => {
    const mode = e.target.options[e.target.selectedIndex]?.dataset?.mode || 'day';
    document.getElementById('absence_mode').value = mode;
    document.getElementById('absence-hours-wrap').classList.toggle('hidden', mode !== 'custom');
  });

  // Clipboard / shortcuts
  function wallClockParts(value) {
    const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?/);
    if (!match) return null;
    return {
      y: Number(match[1]),
      m: Number(match[2]),
      d: Number(match[3]),
      time: match[4] + ':' + match[5] + ':' + (match[6] || '00'),
    };
  }

  function formatUtcDate(utcMs) {
    const d = new Date(utcMs);
    return d.getUTCFullYear() + '-'
      + String(d.getUTCMonth() + 1).padStart(2, '0') + '-'
      + String(d.getUTCDate()).padStart(2, '0');
  }

  function daysBetweenDates(fromDate, toDate) {
    const from = wallClockParts(fromDate + 'T00:00:00');
    const to = wallClockParts(toDate + 'T00:00:00');
    if (!from || !to) return 0;
    const ms = Date.UTC(to.y, to.m - 1, to.d) - Date.UTC(from.y, from.m - 1, from.d);
    return Math.round(ms / 86400000);
  }

  function addDaysToWallClock(value, offsetDays) {
    const parts = wallClockParts(value);
    if (!parts) return value;
    const utc = Date.UTC(parts.y, parts.m - 1, parts.d + (offsetDays || 0));
    return formatUtcDate(utc) + ' ' + parts.time;
  }

  function addDaysToDate(value, offsetDays) {
    const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!match) return value;
    const utc = Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]) + (offsetDays || 0));
    return formatUtcDate(utc);
  }

  function collectShiftsFromSelection() {
    const items = [];
    document.querySelectorAll('.schedule-cell.selected .schedule-shift').forEach((block) => {
      const cell = block.closest('.schedule-cell');
      items.push({
        kind: 'shift',
        employee_id: block.dataset.employeeId ? Number(block.dataset.employeeId) : null,
        schedule_role_id: block.dataset.roleId ? Number(block.dataset.roleId) : null,
        planned_break_minutes: Number(block.dataset.break || 0),
        source_date: cell?.dataset.date || String(block.dataset.startsAt || '').slice(0, 10),
        slots: [{ starts_at: block.dataset.startsAt, ends_at: block.dataset.endsAt }],
        _shiftId: Number(block.dataset.shiftId),
      });
    });
    const seenAbsences = new Set();
    document.querySelectorAll('.schedule-cell.selected .schedule-absence').forEach((block) => {
      const cell = block.closest('.schedule-cell');
      const day = cell?.dataset.date;
      if (!day) return;
      const key = (block.dataset.absenceId || '') + '|' + day;
      if (seenAbsences.has(key)) return;
      seenAbsences.add(key);
      const minutes = block.dataset.coveredMinutes;
      items.push({
        kind: 'absence',
        employee_id: block.dataset.employeeId ? Number(block.dataset.employeeId) : null,
        absence_type_id: Number(block.dataset.absenceTypeId),
        starts_on: day,
        ends_on: day,
        source_date: day,
        coverage_mode: block.dataset.coverageMode || 'day',
        covered_minutes: minutes === undefined || minutes === '' ? null : Number(minutes),
        notes: block.dataset.notes || null,
      });
    });
    return items;
  }

  function showToast(message, isError) {
    let el = document.getElementById('schedule-toast');
    if (!el) {
      el = document.createElement('div');
      el.id = 'schedule-toast';
      el.className = 'fixed bottom-4 right-4 z-[80] max-w-sm rounded-xl px-4 py-3 text-sm shadow-lg';
      document.body.appendChild(el);
    }
    el.textContent = message;
    el.className = 'fixed bottom-4 right-4 z-[80] max-w-sm rounded-xl px-4 py-3 text-sm shadow-lg '
      + (isError
        ? 'bg-rose-600 text-white'
        : 'bg-slate-900 text-white dark:bg-slate-100 dark:text-slate-900');
    el.style.display = 'block';
    clearTimeout(el._hideTimer);
    el._hideTimer = setTimeout(() => { el.style.display = 'none'; }, isError ? 6000 : 3200);
  }

  try {
    const pendingToast = sessionStorage.getItem(TOAST_KEY);
    if (pendingToast) {
      sessionStorage.removeItem(TOAST_KEY);
      const parsed = JSON.parse(pendingToast);
      if (parsed?.message) showToast(parsed.message, !!parsed.isError);
    }
  } catch (_) {}

  function queueToast(message, isError) {
    try {
      sessionStorage.setItem(TOAST_KEY, JSON.stringify({ message, isError: !!isError }));
    } catch (_) {}
    showToast(message, isError);
  }

  function itemSourceDate(item) {
    return item.source_date
      || String(item.slots?.[0]?.starts_at || item.starts_on || '').slice(0, 10)
      || '';
  }

  function buildPastePayloadItem(item, offsetDays, employeeId) {
    if (item.kind === 'absence') {
      return {
        employee_id: employeeId,
        absence_type_id: item.absence_type_id,
        starts_on: addDaysToDate(item.starts_on, offsetDays),
        ends_on: addDaysToDate(item.ends_on || item.starts_on, offsetDays),
        coverage_mode: item.coverage_mode || 'day',
        covered_minutes: item.covered_minutes,
        notes: item.notes || null,
      };
    }
    return {
      employee_id: employeeId,
      schedule_role_id: item.schedule_role_id,
      planned_break_minutes: item.planned_break_minutes || 0,
      notes: item.notes || null,
      slots: (item.slots || []).map((s) => ({
        starts_at: addDaysToWallClock(s.starts_at, offsetDays),
        ends_at: addDaysToWallClock(s.ends_at, offsetDays),
      })),
    };
  }

  function pastePayloadKey(built) {
    if (built.absence_type_id) {
      return ['a', built.employee_id, built.absence_type_id, built.starts_on, built.ends_on, built.coverage_mode, built.covered_minutes].join('|');
    }
    const slots = (built.slots || []).map((s) => s.starts_at + '>' + s.ends_at).join(',');
    return ['s', built.employee_id, built.schedule_role_id, built.planned_break_minutes, slots].join('|');
  }

  function selectedTargetCells() {
    const targets = [];
    const seen = new Set();
    document.querySelectorAll('.schedule-cell.selected').forEach((cell) => {
      const key = cellKey(cell);
      if (seen.has(key)) return;
      seen.add(key);
      targets.push(cell);
    });
    return targets;
  }

  async function deleteCreatedQuietly(shiftIds, absenceIds) {
    for (const id of shiftIds || []) {
      await fetch('/workforce/schedules/shifts/' + id + '/delete', {
        method: 'POST',
        headers: jsonHeaders(),
        body: '{}',
      });
    }
    for (const id of absenceIds || []) {
      await fetch('/workforce/schedules/absences/' + id + '/delete', {
        method: 'POST',
        headers: jsonHeaders(),
        body: '{}',
      });
    }
  }

  async function sendPastePayload(payload, options = {}) {
    if (!payload.length) return null;
    const res = await fetch(pasteUrl, {
      method: 'POST',
      headers: jsonHeaders(),
      body: JSON.stringify({ plan_version_id: Number(planVersionId), items: payload }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      alert(data.message || 'No se pudo pegar el bloque.');
      return null;
    }

    const createdCount = Number(data.created || 0);
    const errors = Array.isArray(data.errors) ? data.errors : [];
    if (createdCount === 0 && errors.length) {
      alert(errors.join('\n'));
      return data;
    }

    const createdRows = Array.isArray(data.shifts) ? data.shifts : [];
    const shiftIds = createdRows
      .filter((row) => row && row.id && !row.absence_type_id)
      .map((row) => Number(row.id));
    const absenceIds = createdRows
      .filter((row) => row && row.id && row.absence_type_id)
      .map((row) => Number(row.id));

    if (!options.skipUndo) {
      state.undoStack.push({
        type: 'paste',
        payload,
        shiftIds,
        absenceIds,
      });
      state.redoStack = [];
      persistHistory();
    }

    if (options.cutShiftIds?.length) {
      await deleteCreatedQuietly(options.cutShiftIds, []);
    }

    if (!options.silentToast) {
      if (createdCount > 0) {
        const perTarget = Math.max(1, Number(options.itemsPerTarget || 1));
        const cellsOk = options.targetCount
          ? Math.min(Number(options.targetCount), Math.floor(createdCount / perTarget) || createdCount)
          : createdCount;
        const noun = cellsOk === 1 ? 'celda' : 'celdas';
        let msg = 'Turno pegado en ' + cellsOk + ' ' + noun;
        if (errors.length) {
          msg += ' · ' + errors.length + ' omitida' + (errors.length === 1 ? '' : 's');
        }
        queueToast(msg, false);
      } else if (errors.length) {
        queueToast(errors.slice(0, 4).join(' · ') + (errors.length > 4 ? '…' : ''), true);
      }
    }

    refreshCalendarPage();
    return data;
  }

  async function pasteClipboard() {
    const clip = state.clipboard;
    if (!clip?.items?.length) return;

    const targets = selectedTargetCells();
    if (!targets.length) {
      showToast('Selecciona al menos una celda de destino.', true);
      return;
    }

    const originDates = clip.items.map(itemSourceDate).filter(Boolean).sort();
    if (!originDates.length) return;
    const earliest = originDates[0];

    const hasAbsence = clip.items.some((item) => item.kind === 'absence');
    if (hasAbsence && targets.some((cell) => !cell.dataset.employeeId)) {
      alert('Las ausencias solo se pegan en la fila de una empleada.');
      return;
    }

    const payload = [];
    const seenPayload = new Set();

    if (targets.length === 1) {
      const target = targets[0];
      const offset = daysBetweenDates(earliest, target.dataset.date);
      const sameEmployee = new Set(clip.items.map((item) => String(item.employee_id ?? ''))).size === 1;
      const remapEmployee = sameEmployee
        ? (target.dataset.employeeId ? Number(target.dataset.employeeId) : null)
        : undefined;

      if (hasAbsence && remapEmployee === null) {
        alert('Las ausencias solo se pegan en la fila de una empleada.');
        return;
      }

      clip.items.forEach((item) => {
        const employeeId = remapEmployee === undefined ? item.employee_id : remapEmployee;
        const built = buildPastePayloadItem(item, offset, employeeId);
        const key = pastePayloadKey(built);
        if (seenPayload.has(key)) return;
        seenPayload.add(key);
        payload.push(built);
      });
    } else {
      // Pegado múltiple: estampar el contenido del portapapeles en cada celda seleccionada.
      targets.forEach((cell) => {
        const offset = daysBetweenDates(earliest, cell.dataset.date);
        const employeeId = cell.dataset.employeeId ? Number(cell.dataset.employeeId) : null;
        clip.items.forEach((item) => {
          const built = buildPastePayloadItem(item, offset, employeeId);
          const key = pastePayloadKey(built);
          if (seenPayload.has(key)) return;
          seenPayload.add(key);
          payload.push(built);
        });
      });
    }

    const cutShiftIds = clip.mode === 'cut'
      ? clip.items.map((item) => item._shiftId).filter((id) => Number.isFinite(id) && id > 0)
      : [];

    const data = await sendPastePayload(payload, {
      cutShiftIds,
      targetCount: targets.length,
      itemsPerTarget: clip.items.length,
    });
    if (data && clip.mode === 'cut' && Number(data.created || 0) > 0) {
      state.clipboard = { mode: 'copy', items: clip.items };
    }
  }

  async function undoLastAction() {
    const entry = state.undoStack.pop();
    if (!entry) return;
    persistHistory();
    if (entry.type === 'paste') {
      await deleteCreatedQuietly(entry.shiftIds || [], entry.absenceIds || []);
      state.redoStack.push(entry);
      persistHistory();
      queueToast('Pegado deshecho');
      refreshCalendarPage();
      return;
    }
    if (entry.type === 'row_transfer' && entry.undo) {
      const res = await fetch(undoTransferWeekUrl, {
        method: 'POST',
        headers: jsonHeaders(),
        body: JSON.stringify({ plan_version_id: Number(planVersionId), undo: entry.undo }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || data.ok === false) {
        state.undoStack.push(entry);
        persistHistory();
        alert(data.message || 'No se puede deshacer de forma segura: la planificación cambió después de la transferencia.');
        return;
      }
      state.redoStack.push(entry);
      persistHistory();
      queueToast('Transferencia deshecha');
      refreshCalendarPage();
    }
  }

  async function redoLastAction() {
    const entry = state.redoStack.pop();
    if (!entry) return;
    persistHistory();
    if (entry.type === 'paste' && entry.payload?.length) {
      const data = await sendPastePayload(entry.payload, { skipUndo: true, silentToast: true });
      if (data && Number(data.created || 0) > 0) {
        const createdRows = Array.isArray(data.shifts) ? data.shifts : [];
        entry.shiftIds = createdRows
          .filter((row) => row && row.id && !row.absence_type_id)
          .map((row) => Number(row.id));
        entry.absenceIds = createdRows
          .filter((row) => row && row.id && row.absence_type_id)
          .map((row) => Number(row.id));
        state.undoStack.push(entry);
        persistHistory();
        queueToast('Pegado rehecho');
      }
      return;
    }
    if (entry.type === 'row_transfer' && entry.fromId && entry.toId && entry.mode) {
      const res = await fetch(transferWeekUrl, {
        method: 'POST',
        headers: jsonHeaders(),
        body: JSON.stringify({
          plan_version_id: Number(planVersionId),
          from_employee_id: entry.fromId,
          to_employee_id: entry.toId,
          mode: entry.mode,
          dry_run: false,
        }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || !data.ok) {
        alert((data.conflicts || []).join('\n') || 'No se pudo rehacer la transferencia.');
        return;
      }
      entry.undo = data.undo || null;
      state.undoStack.push(entry);
      persistHistory();
      queueToast('Transferencia rehecha');
      refreshCalendarPage();
    }
  }

  async function deleteSelectedShifts() {
    const ids = new Set();
    document.querySelectorAll('.schedule-cell.selected .schedule-shift').forEach((b) => ids.add(b.dataset.shiftId));
    document.querySelectorAll('.schedule-cell.selected .schedule-absence').forEach((b) => ids.add('a:' + b.dataset.absenceId));
    if (!ids.size) return;
    if (!confirm('¿Eliminar elementos seleccionados del borrador?')) return;
    for (const id of ids) {
      if (String(id).startsWith('a:')) {
        const absId = String(id).slice(2);
        await fetch('/workforce/schedules/absences/' + absId + '/delete', {
          method: 'POST',
          headers: jsonHeaders(),
          body: '{}',
        });
        document.querySelectorAll('.schedule-absence[data-absence-id="' + absId + '"]').forEach((el) => el.remove());
      } else {
        await fetch('/workforce/schedules/shifts/' + id + '/delete', {
          method: 'POST',
          headers: jsonHeaders(),
          body: '{}',
        });
        document.querySelectorAll('.schedule-shift[data-shift-id="' + id + '"]').forEach((el) => el.remove());
      }
    }
  }

  document.addEventListener('keydown', (e) => {
    if (isTypingTarget(e.target)) return;
    if (e.key === 'Escape') closeDrawer();
    const meta = e.metaKey || e.ctrlKey;
    const key = e.key.toLowerCase();
    if (meta && key === 'c') {
      e.preventDefault();
      state.clipboard = { mode: 'copy', items: collectShiftsFromSelection() };
      try { navigator.clipboard.writeText(JSON.stringify(state.clipboard)); } catch (_) {}
    }
    if (meta && key === 'x') {
      e.preventDefault();
      state.clipboard = { mode: 'cut', items: collectShiftsFromSelection() };
    }
    if (meta && key === 'v') {
      e.preventDefault();
      pasteClipboard();
    }
    if (key === 'delete' || key === 'backspace') {
      e.preventDefault();
      deleteSelectedShifts();
    }
    if (meta && key === 'z' && !e.shiftKey) {
      e.preventDefault();
      undoLastAction();
    }
    if (meta && (key === 'y' || (key === 'z' && e.shiftKey))) {
      e.preventDefault();
      redoLastAction();
    }
  });

  // DnD turnos individuales
  let dragShiftId = null;
  let rowDrag = null;
  document.querySelectorAll('.schedule-shift[draggable="true"]').forEach((el) => {
    el.addEventListener('dragstart', (e) => {
      if (rowDrag) return;
      dragShiftId = el.dataset.shiftId;
      e.dataTransfer.setData('text/plain', dragShiftId);
      e.dataTransfer.setData('application/x-fintrax-shift', dragShiftId);
    });
  });
  document.querySelectorAll('.schedule-cell').forEach((cell) => {
    cell.addEventListener('dragover', (e) => {
      if (rowDrag) return;
      e.preventDefault();
    });
    cell.addEventListener('drop', async (e) => {
      if (e.dataTransfer.getData('application/x-fintrax-employee-week') || rowDrag) return;
      e.preventDefault();
      const id = e.dataTransfer.getData('application/x-fintrax-shift')
        || e.dataTransfer.getData('text/plain')
        || dragShiftId;
      if (!id || String(id).startsWith('emp:')) return;
      const block = document.querySelector('.schedule-shift[data-shift-id="' + id + '"]');
      if (!block) return;
      const start = new Date(block.dataset.startsAt);
      const end = new Date(block.dataset.endsAt);
      const duration = end - start;
      const newStart = new Date(cell.dataset.date + 'T' + String(start.getHours()).padStart(2, '0') + ':' + String(start.getMinutes()).padStart(2, '0') + ':00');
      const newEnd = new Date(newStart.getTime() + duration);
      const body = {
        employee_id: cell.dataset.employeeId || null,
        date: cell.dataset.date,
        start_time: String(start.getHours()).padStart(2, '0') + ':' + String(start.getMinutes()).padStart(2, '0'),
        end_time: String(newEnd.getHours()).padStart(2, '0') + ':' + String(newEnd.getMinutes()).padStart(2, '0'),
      };
      const res = await fetch('/workforce/schedules/shifts/' + id + '/update', {
        method: 'POST',
        headers: jsonHeaders(),
        body: JSON.stringify(body),
      });
      const data = await res.json().catch(() => ({}));
      if (res.ok && Array.isArray(data.shifts)) {
        paintShifts(data.shifts);
        return;
      }
      if (res.ok) refreshCalendarPage();
      else alert('No se pudo mover el turno.');
    });
  });

  document.getElementById('btn-bulk-role')?.addEventListener('click', async () => {
    const ids = [...document.querySelectorAll('.schedule-cell.selected .schedule-shift')].map((b) => Number(b.dataset.shiftId));
    if (!ids.length) {
      alert('Selecciona celdas con turnos (Ctrl/Cmd+clic).');
      return;
    }
    const roleId = prompt('ID del puesto de planificación (vacío = neutro):');
    if (roleId === null) return;
    const res = await fetch(bulkRoleUrl, {
      method: 'POST',
      headers: jsonHeaders(),
      body: JSON.stringify({
        shift_ids: ids,
        schedule_role_id: roleId === '' ? null : Number(roleId),
      }),
    });
    if (res.ok) refreshCalendarPage();
  });

  // —— Arrastre de planificación semanal entre empleados ——
  const transferModal = document.getElementById('modal-row-transfer');
  const transferSummary = document.getElementById('row-transfer-summary');
  const transferReplace = document.getElementById('row-transfer-replace');
  const transferWarnings = document.getElementById('row-transfer-warnings');
  const transferConflicts = document.getElementById('row-transfer-conflicts');
  const pickModal = document.getElementById('modal-row-pick-employee');
  const pickSearch = document.getElementById('row-pick-search');
  const pickList = document.getElementById('row-pick-list');
  const pickFromLabel = document.getElementById('row-pick-from-label');
  const contextMenu = document.getElementById('row-transfer-context');
  let pendingTransfer = null;
  let pickFromId = null;
  let ghostEl = null;

  function clearRowDragHighlights() {
    document.querySelectorAll('.schedule-employee-row.row-drag-source, .schedule-employee-row.row-drag-target')
      .forEach((row) => row.classList.remove('row-drag-source', 'row-drag-target'));
  }

  function removeGhost() {
    if (ghostEl) {
      ghostEl.remove();
      ghostEl = null;
    }
  }

  function employeeOptions(excludeId) {
    return [...document.querySelectorAll('.schedule-employee-row[data-employee-id]')]
      .map((row) => ({
        id: String(row.dataset.employeeId || ''),
        name: String(row.dataset.employeeName || ''),
      }))
      .filter((e) => e.id && e.id !== String(excludeId || ''));
  }

  function rowStats(employeeId) {
    const row = document.querySelector('.schedule-employee-row[data-employee-id="' + employeeId + '"]');
    if (!row) return { shifts: 0, absences: 0, name: '' };
    return {
      name: row.dataset.employeeName || '',
      shifts: row.querySelectorAll('.schedule-shift').length,
      absences: row.querySelectorAll('.schedule-absence').length,
    };
  }

  function fillTransferModal(fromId, toId, preview) {
    const from = rowStats(fromId);
    const to = rowStats(toId);
    pendingTransfer = { fromId: Number(fromId), toId: Number(toId) };
    if (transferSummary) {
      transferSummary.textContent = 'De «' + from.name + '» (' + from.shifts + ' turnos) a «' + to.name + '» (' + to.shifts + ' turnos).';
    }

    const replaceCount = Number(preview?.replace_target_shifts ?? to.shifts ?? 0);
    if (transferReplace) {
      if (replaceCount > 0) {
        transferReplace.textContent = 'Copiar horarios sustituirá '
          + replaceCount + ' turno' + (replaceCount === 1 ? '' : 's')
          + ' existente' + (replaceCount === 1 ? '' : 's')
          + ' de «' + to.name + '». Las ausencias no se modifican.';
        transferReplace.classList.remove('hidden');
      } else {
        transferReplace.textContent = '';
        transferReplace.classList.add('hidden');
      }
    }

    const warnings = Array.isArray(preview?.warnings) ? preview.warnings.slice() : [];
    if (from.absences > 0) {
      warnings.unshift('Ausencias de origen excluidas: ' + from.absences + '.');
    }
    if (to.absences > 0) {
      warnings.push('Ausencias de destino se conservan: ' + to.absences + '.');
    }
    // Evitar duplicar el aviso de sustitución (ya está en el banner dedicado).
    const filteredWarnings = warnings.filter((w) => !String(w).includes('sustituirán'));
    if (transferWarnings) {
      transferWarnings.innerHTML = '';
      if (filteredWarnings.length) {
        filteredWarnings.forEach((w) => {
          const p = document.createElement('div');
          p.textContent = w;
          transferWarnings.appendChild(p);
        });
        transferWarnings.classList.remove('hidden');
      } else {
        transferWarnings.classList.add('hidden');
      }
    }
    const conflictsCopy = Array.isArray(preview?.conflicts_copy) ? preview.conflicts_copy : (preview?.conflicts || []);
    const conflictsSwap = Array.isArray(preview?.conflicts_swap) ? preview.conflicts_swap : (preview?.conflicts || []);
    const allConflicts = [...new Set([].concat(conflictsCopy, conflictsSwap))];
    if (transferConflicts) {
      transferConflicts.innerHTML = '';
      if (allConflicts.length) {
        allConflicts.forEach((c) => {
          const p = document.createElement('div');
          p.textContent = c;
          transferConflicts.appendChild(p);
        });
        transferConflicts.classList.remove('hidden');
      } else {
        transferConflicts.classList.add('hidden');
      }
    }
    const swapBtn = document.getElementById('row-transfer-swap');
    const copyBtn = document.getElementById('row-transfer-copy');
    if (swapBtn) swapBtn.disabled = conflictsSwap.length > 0;
    if (copyBtn) {
      copyBtn.disabled = conflictsCopy.length > 0;
      copyBtn.textContent = replaceCount > 0
        ? 'Copiar y sustituir (' + replaceCount + ')'
        : 'Copiar horarios';
    }
  }

  async function openTransferModal(fromId, toId) {
    if (!transferWeekUrl || !transferModal) return;
    if (String(fromId) === String(toId)) return;
    const res = await fetch(transferWeekUrl, {
      method: 'POST',
      headers: jsonHeaders(),
      body: JSON.stringify({
        plan_version_id: Number(planVersionId),
        from_employee_id: Number(fromId),
        to_employee_id: Number(toId),
        mode: 'copy',
        dry_run: true,
      }),
    });
    const preview = await res.json().catch(() => ({}));
    fillTransferModal(fromId, toId, preview);
    if (typeof transferModal.showModal === 'function') transferModal.showModal();
  }

  function renderPickList(filterText) {
    if (!pickList) return;
    const q = String(filterText || '').trim().toLowerCase();
    const options = employeeOptions(pickFromId)
      .filter((e) => !q || e.name.toLowerCase().includes(q) || e.id.includes(q));
    pickList.innerHTML = '';
    if (!options.length) {
      const empty = document.createElement('div');
      empty.className = 'px-3 py-3 text-sm text-slate-500';
      empty.textContent = 'Sin coincidencias.';
      pickList.appendChild(empty);
      return;
    }
    options.forEach((emp) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'block w-full px-3 py-2.5 text-left text-sm hover:bg-brand-50 dark:hover:bg-brand-900/30';
      btn.innerHTML = '<div class="font-medium text-slate-900 dark:text-slate-100"></div>'
        + '<div class="text-[11px] text-slate-500"></div>';
      btn.querySelector('div').textContent = emp.name;
      btn.querySelectorAll('div')[1].textContent = rowStats(emp.id).shifts + ' turnos en la semana';
      btn.addEventListener('click', () => {
        pickModal?.close();
        openTransferModal(pickFromId, emp.id);
      });
      pickList.appendChild(btn);
    });
  }

  function openEmployeePicker(fromId) {
    pickFromId = fromId;
    const from = rowStats(fromId);
    if (pickFromLabel) {
      pickFromLabel.textContent = 'Origen: ' + (from.name || ('#' + fromId));
    }
    if (pickSearch) pickSearch.value = '';
    renderPickList('');
    if (typeof pickModal?.showModal === 'function') pickModal.showModal();
    setTimeout(() => pickSearch?.focus(), 30);
  }

  async function confirmTransfer(mode) {
    if (!pendingTransfer || !transferWeekUrl) return;
    if (mode === 'copy') {
      const replaceCount = Number(transferReplace && !transferReplace.classList.contains('hidden')
        ? (transferReplace.textContent.match(/(\d+)/) || [])[1]
        : 0);
      // Confirmación extra solo si hay sustitución (el banner ya avisa).
      if (replaceCount > 0 && !confirm(
        'Vas a sustituir ' + replaceCount + ' turno(s) del empleado destino. ¿Continuar con la copia?'
      )) {
        return;
      }
    }
    const res = await fetch(transferWeekUrl, {
      method: 'POST',
      headers: jsonHeaders(),
      body: JSON.stringify({
        plan_version_id: Number(planVersionId),
        from_employee_id: pendingTransfer.fromId,
        to_employee_id: pendingTransfer.toId,
        mode,
        dry_run: false,
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) {
      fillTransferModal(pendingTransfer.fromId, pendingTransfer.toId, data);
      alert((data.conflicts || []).join('\n') || data.message || 'No se pudo aplicar la transferencia.');
      return;
    }
    state.undoStack.push({
      type: 'row_transfer',
      mode,
      fromId: pendingTransfer.fromId,
      toId: pendingTransfer.toId,
      undo: data.undo || null,
    });
    state.redoStack = [];
    persistHistory();
    transferModal?.close();
    queueToast(mode === 'swap' ? 'Horarios intercambiados' : 'Horarios copiados');
    refreshCalendarPage();
  }

  document.getElementById('row-transfer-cancel')?.addEventListener('click', () => transferModal?.close());
  document.getElementById('row-transfer-swap')?.addEventListener('click', () => confirmTransfer('swap'));
  document.getElementById('row-transfer-copy')?.addEventListener('click', () => confirmTransfer('copy'));
  document.getElementById('row-pick-cancel')?.addEventListener('click', () => pickModal?.close());
  pickSearch?.addEventListener('input', () => renderPickList(pickSearch.value));

  if (viewMode === 'week' && transferWeekUrl) {
    document.querySelectorAll('.schedule-row-handle').forEach((handle) => {
      handle.addEventListener('dragstart', (e) => {
        const fromId = handle.dataset.employeeId;
        const fromName = handle.dataset.employeeName || '';
        rowDrag = { fromId, fromName };
        dragShiftId = null;
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('application/x-fintrax-employee-week', String(fromId));
        e.dataTransfer.setData('text/plain', 'emp:' + fromId);
        const row = handle.closest('.schedule-employee-row');
        row?.classList.add('row-drag-source');
        ghostEl = document.createElement('div');
        ghostEl.className = 'schedule-row-ghost';
        ghostEl.textContent = 'Semana de ' + fromName;
        document.body.appendChild(ghostEl);
        try {
          e.dataTransfer.setDragImage(ghostEl, 20, 12);
        } catch (_) {}
      });
      handle.addEventListener('dragend', () => {
        rowDrag = null;
        clearRowDragHighlights();
        removeGhost();
      });

      // Pulsación larga / tap en el asa: selector visual (alternativa táctil).
      let pressTimer = null;
      const clearPress = () => {
        if (pressTimer) {
          clearTimeout(pressTimer);
          pressTimer = null;
        }
      };
      handle.addEventListener('pointerdown', (e) => {
        if (e.pointerType === 'mouse' && e.button !== 0) return;
        clearPress();
        pressTimer = setTimeout(() => {
          pressTimer = null;
          openEmployeePicker(handle.dataset.employeeId);
        }, 450);
      });
      handle.addEventListener('pointerup', clearPress);
      handle.addEventListener('pointerleave', clearPress);
      handle.addEventListener('pointercancel', clearPress);
      handle.addEventListener('click', (e) => {
        // En táctil, un tap corto también abre el selector.
        if (e.detail === 0 || (window.matchMedia && window.matchMedia('(pointer: coarse)').matches)) {
          e.preventDefault();
          openEmployeePicker(handle.dataset.employeeId);
        }
      });
    });

    document.querySelectorAll('.schedule-employee-row').forEach((row) => {
      row.addEventListener('dragover', (e) => {
        if (!rowDrag) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        document.querySelectorAll('.schedule-employee-row.row-drag-target')
          .forEach((r) => r.classList.remove('row-drag-target'));
        if (String(row.dataset.employeeId) !== String(rowDrag.fromId)) {
          row.classList.add('row-drag-target');
        }
      });
      row.addEventListener('dragleave', (e) => {
        if (!row.contains(e.relatedTarget)) {
          row.classList.remove('row-drag-target');
        }
      });
      row.addEventListener('drop', (e) => {
        if (!rowDrag) return;
        e.preventDefault();
        e.stopPropagation();
        const toId = row.dataset.employeeId;
        const fromId = rowDrag.fromId;
        clearRowDragHighlights();
        removeGhost();
        rowDrag = null;
        if (!toId || String(toId) === String(fromId)) return;
        openTransferModal(fromId, toId);
      });

      row.querySelector('td')?.addEventListener('contextmenu', (e) => {
        if (!contextMenu) return;
        e.preventDefault();
        const fromId = row.dataset.employeeId;
        if (!fromId) return;
        contextMenu.dataset.fromId = fromId;
        contextMenu.style.left = e.clientX + 'px';
        contextMenu.style.top = e.clientY + 'px';
        contextMenu.classList.remove('hidden');
      });
    });

    contextMenu?.querySelector('[data-action="transfer-to"]')?.addEventListener('click', () => {
      const fromId = contextMenu.dataset.fromId;
      contextMenu.classList.add('hidden');
      if (!fromId) return;
      openEmployeePicker(fromId);
    });

    document.addEventListener('click', () => contextMenu?.classList.add('hidden'));
  }

  setTab('shift');
})();

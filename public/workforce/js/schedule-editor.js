/**
 * Fintrax Workforce · editor de planificación (borrador).
 * Primer clic en celda la selecciona. Segundo clic abre el drawer.
 * Arrastrar, Mayús o Ctrl/Cmd+clic seleccionan varias para copiar y pegar.
 */
(function () {
  const app = document.getElementById('schedule-app');
  if (!app) return;
  const canEdit = app.dataset.canEdit === '1';
  const canDelete = app.dataset.canDelete === '1';
  const canPublish = app.dataset.canPublish === '1';
  if (!canEdit && !canPublish) return;

  let csrf = app.dataset.csrf;
  const planVersionId = app.dataset.planVersionId;
  const pasteUrl = app.dataset.pasteUrl;
  const transferWeekUrl = app.dataset.transferWeekUrl;
  const undoTransferWeekUrl = app.dataset.undoTransferWeekUrl;
  const bulkRoleUrl = app.dataset.bulkRoleUrl;
  const shiftStoreUrl = app.dataset.shiftStoreUrl;
  const slotPreviewUrl = app.dataset.slotPreviewUrl || '/workforce/schedules/slot-preview';
  const scheduleStoreId = app.dataset.storeId || '';
  const absenceStoreUrl = app.dataset.absenceStoreUrl;
  const deleteBatchUrl = app.dataset.deleteBatchUrl;
  const restoreDeletedBatchUrl = app.dataset.restoreDeletedBatchUrl;
  const redeleteRestoredBatchUrl = app.dataset.redeleteRestoredBatchUrl;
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
  const FOCUS_KEY = 'wf_schedule_focus_' + planVersionId;
  const Kbd = window.FintraxScheduleKeyboard || null;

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
    suppressNextClick: false,
    anchorCell: null,
    activeCell: null,
    tab: 'shift',
    mode: 'create',
    multiCreateTargets: null,
    dstBlocksSave: false,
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

  function getScheduleGrid() {
    if (Kbd?.buildGridFromTable) {
      return Kbd.buildGridFromTable(document.getElementById('schedule-grid'));
    }
    const rows = [];
    document.querySelectorAll('#schedule-grid tbody tr').forEach((tr) => {
      const cells = Array.from(tr.querySelectorAll('td.schedule-cell'));
      if (cells.length) rows.push(cells);
    });
    return rows;
  }

  function updateSelectionCount() {
    const el = document.getElementById('schedule-selection-count');
    if (!el) return;
    const n = state.selected.size;
    if (n <= 1) {
      el.classList.add('hidden');
      el.textContent = '';
      return;
    }
    el.classList.remove('hidden');
    el.textContent = n + ' celdas seleccionadas';
  }

  function persistActiveCell(cell) {
    try {
      if (!cell) {
        sessionStorage.removeItem(FOCUS_KEY);
        return;
      }
      sessionStorage.setItem(FOCUS_KEY, JSON.stringify({
        employeeId: cell.dataset.employeeId || '',
        date: cell.dataset.date || '',
      }));
    } catch (_) {}
  }

  function markActiveCell(cell, { focus = true, scroll = true } = {}) {
    document.querySelectorAll('.schedule-cell.schedule-cell-active').forEach((c) => {
      c.classList.remove('schedule-cell-active');
    });
    state.activeCell = cell || null;
    if (!cell) {
      persistActiveCell(null);
      updateSelectionCount();
      return;
    }
    cell.classList.add('schedule-cell-active');
    persistActiveCell(cell);
    if (focus) {
      try { cell.focus({ preventScroll: true }); } catch (_) { try { cell.focus(); } catch (__) {} }
    }
    if (scroll) {
      try {
        cell.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
      } catch (_) {
        cell.scrollIntoView(false);
      }
    }
    updateSelectionCount();
  }

  function clearSelection() {
    document.querySelectorAll('.schedule-cell.selected').forEach((c) => {
      c.classList.remove('selected', 'ring-2', 'ring-brand-500', 'bg-brand-50', 'dark:bg-brand-900/20');
    });
    state.selected.clear();
    updateSelectionCount();
  }

  function selectCell(cell, additive) {
    if (!cell) return;
    if (!additive) clearSelection();
    cell.classList.add('selected', 'ring-2', 'ring-brand-500');
    state.selected.add(cellKey(cell));
    state.anchorCell = cell;
    markActiveCell(cell);
  }

  function selectRange(from, to) {
    if (!from || !to) return;
    clearSelection();
    const grid = getScheduleGrid();
    const cells = Kbd?.cellsInRect
      ? Kbd.cellsInRect(grid, from, to)
      : [from, to];
    cells.forEach((cell) => {
      cell.classList.add('selected', 'ring-2', 'ring-brand-500');
      state.selected.add(cellKey(cell));
    });
    state.anchorCell = from;
    markActiveCell(to);
  }

  function collapseSelectionToActive() {
    const cell = state.activeCell || state.anchorCell;
    if (!cell) return;
    selectCell(cell, false);
  }

  function restorePersistedFocus() {
    try {
      const raw = sessionStorage.getItem(FOCUS_KEY);
      if (!raw) return;
      const parsed = JSON.parse(raw);
      const cell = findCell(parsed.date, parsed.employeeId);
      if (cell) selectCell(cell, false);
    } catch (_) {}
  }

  function setTab(tab) {
    if (tab === 'absence' && Array.isArray(state.multiCreateTargets) && state.multiCreateTargets.length > 1) {
      const withEmployee = state.multiCreateTargets.filter((t) => t.employeeId);
      if (!withEmployee.length) {
        errBox.textContent = 'Las ausencias requieren empleado asignado. No hay celdas válidas en la selección.';
        errBox.classList.remove('hidden');
        tab = 'shift';
      }
    }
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
    syncMultiCreateUi();
  }

  function openDrawer() {
    drawer.classList.remove('translate-x-full');
    drawer.setAttribute('aria-hidden', 'false');
    backdrop.classList.remove('hidden');
  }

  function closeDrawer() {
    clearTimeout(drawerAutosaveTimer);
    drawerDirty = false;
    state.multiCreateTargets = null;
    syncMultiCreateUi();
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

  function selectedCells() {
    return selectedTargetCells();
  }

  function cellHasShift(cell) {
    return !!cell?.querySelector('.schedule-shift');
  }

  function cellHasAbsence(cell) {
    return !!cell?.querySelector('.schedule-absence');
  }

  function cellIsEmptyForShift(cell) {
    return cell && !cellHasShift(cell) && !cellHasAbsence(cell);
  }

  function uniqueShiftBlocksInSelection() {
    const seen = new Set();
    const blocks = [];
    document.querySelectorAll('.schedule-cell.selected .schedule-shift').forEach((block) => {
      const id = String(block.dataset.shiftId || '');
      if (!id || seen.has(id)) return;
      seen.add(id);
      blocks.push(block);
    });
    return blocks;
  }

  function uniqueAbsenceBlocksInSelection() {
    const seen = new Set();
    const blocks = [];
    document.querySelectorAll('.schedule-cell.selected .schedule-absence').forEach((block) => {
      const id = String(block.dataset.absenceId || '');
      if (!id || seen.has(id)) return;
      seen.add(id);
      blocks.push(block);
    });
    return blocks;
  }

  function syncMultiCreateUi() {
    const multi = Array.isArray(state.multiCreateTargets) && state.multiCreateTargets.length > 1;
    const n = multi ? state.multiCreateTargets.length : 0;
    const names = multi
      ? [...new Set(state.multiCreateTargets.map((t) => t.employeeName || 'Sin asignar'))]
      : [];
    const namesSuffix = names.length && names.length <= 3 ? ' (' + names.join(', ') + ')' : '';

    const shiftHint = document.getElementById('shift-multi-hint');
    if (shiftHint) {
      if (multi) {
        shiftHint.textContent = 'Se creará el mismo horario en ' + n + ' celdas'
          + namesSuffix
          + '. No se sobrescribirán turnos ni ausencias existentes.';
        shiftHint.classList.remove('hidden');
      } else {
        shiftHint.classList.add('hidden');
        shiftHint.textContent = '';
      }
    }
    document.getElementById('shift-employee-wrap')?.classList.toggle('hidden', multi);
    document.getElementById('shift-date-wrap')?.classList.toggle('hidden', multi);
    document.getElementById('shift-repeat-wrap')?.classList.toggle('hidden', multi);
    if (multi) {
      formShift.querySelectorAll('.shift-repeat-day').forEach((checkbox) => {
        checkbox.checked = false;
        checkbox.disabled = true;
      });
    }

    const absenceHint = document.getElementById('absence-multi-hint');
    const absenceEligible = multi
      ? state.multiCreateTargets.filter((t) => t.employeeId).length
      : 0;
    if (absenceHint) {
      if (multi) {
        absenceHint.textContent = 'Se creará la misma ausencia en '
          + absenceEligible + ' celda' + (absenceEligible === 1 ? '' : 's')
          + namesSuffix
          + '. Requiere empleado; no se sobrescriben turnos ni ausencias existentes.';
        absenceHint.classList.remove('hidden');
      } else {
        absenceHint.classList.add('hidden');
        absenceHint.textContent = '';
      }
    }
    document.getElementById('absence-employee-wrap')?.classList.toggle('hidden', multi);
    document.getElementById('absence-date-wrap')?.classList.toggle('hidden', multi);
    document.getElementById('absence-repeat-wrap')?.classList.toggle('hidden', multi);
    if (multi) {
      formAbsence.querySelectorAll('.absence-repeat-day').forEach((checkbox) => {
        checkbox.checked = false;
        checkbox.disabled = true;
      });
    } else {
      formAbsence.querySelectorAll('.absence-repeat-day').forEach((checkbox) => {
        checkbox.disabled = state.mode !== 'create';
      });
    }

    if (state.mode === 'create' && multi) {
      const title = document.getElementById('drawer-title');
      const context = document.getElementById('drawer-context');
      if (title) {
        title.textContent = state.tab === 'absence'
          ? ('Crear ausencias (' + absenceEligible + ' celdas)')
          : ('Crear turnos (' + n + ' celdas)');
      }
      if (context) {
        context.textContent = n + ' celdas seleccionadas';
      }
    }
  }

  function minutesBetween(start, end) {
    if (!start || !end) return 0;
    const [sh, sm] = start.split(':').map(Number);
    const [eh, em] = end.split(':').map(Number);
    let mins = eh * 60 + em - (sh * 60 + sm);
    if (mins <= 0) mins += 24 * 60;
    return mins;
  }

  function crossesMidnight(start, end) {
    if (!start || !end) return false;
    const [sh, sm] = start.split(':').map(Number);
    const [eh, em] = end.split(':').map(Number);
    return (eh * 60 + em) <= (sh * 60 + sm);
  }

  function formatDurationLabel(mins) {
    const n = Math.max(0, Number(mins) || 0);
    return Math.floor(n / 60) + ':' + String(n % 60).padStart(2, '0');
  }

  function minutesToOffset(mins) {
    if (mins === null || mins === undefined || mins === '') return '';
    const n = Number(mins);
    if (!Number.isFinite(n)) return '';
    const sign = n < 0 ? '-' : '+';
    const abs = Math.abs(n);
    return sign + String(Math.floor(abs / 60)).padStart(2, '0') + ':' + String(abs % 60).padStart(2, '0');
  }

  let dstPreviewTimer = null;
  let dstPreviewSeq = 0;

  const DST_OFFSET_INPUTS = {
    start: 'shift_start_offset',
    end: 'shift_end_offset',
    start_2: 'shift_start_offset_2',
    end_2: 'shift_end_offset_2',
  };

  function clearDstUi() {
    const box = document.getElementById('shift-dst-box');
    const invalid = document.getElementById('shift-dst-invalid-box');
    const intro = document.getElementById('shift-dst-intro');
    const dur = document.getElementById('shift-dst-duration');
    const fringe2 = document.getElementById('shift-dst-fringe-2');
    ['shift-dst-start-choices', 'shift-dst-end-choices', 'shift-dst-start-choices-2', 'shift-dst-end-choices-2']
      .forEach((id) => {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('hidden');
        el.innerHTML = '';
      });
    if (box) box.classList.add('hidden');
    if (fringe2) fringe2.classList.add('hidden');
    if (invalid) {
      invalid.classList.add('hidden');
      invalid.textContent = '';
    }
    if (intro) intro.textContent = '';
    if (dur) {
      dur.classList.add('hidden');
      dur.textContent = '';
    }
    state.dstBlocksSave = false;
  }

  function setDstOffset(which, value, refresh) {
    const el = document.getElementById(DST_OFFSET_INPUTS[which] || '');
    if (el) el.value = value || '';
    if (refresh !== false) updateDuration();
  }

  function renderDstChoiceGroup(container, field, dst, selectedOffset, titlePrefix) {
    if (!container || !dst || !dst.ambiguous || !Array.isArray(dst.choices) || !dst.choices.length) {
      if (container) {
        container.classList.add('hidden');
        container.innerHTML = '';
      }
      return false;
    }
    const kind = field.indexOf('start') === 0 ? 'entrada' : 'salida';
    const title = document.createElement('p');
    title.className = 'text-[11px] font-semibold text-sky-950 dark:text-sky-100';
    title.textContent = (titlePrefix ? titlePrefix + ' · ' : '') + 'Hora de ' + kind + ' ' + dst.time;
    container.innerHTML = '';
    container.appendChild(title);
    dst.choices.forEach((choice) => {
      const id = 'dst_' + field + '_' + String(choice.offset).replace(/[^0-9+-]/g, '');
      const label = document.createElement('label');
      label.className = 'flex items-center gap-2 text-[11px] font-medium text-sky-950 dark:text-sky-100';
      const input = document.createElement('input');
      input.type = 'radio';
      input.name = 'dst_' + field + '_choice';
      input.value = choice.offset;
      input.id = id;
      input.className = 'rounded border-slate-300';
      if (selectedOffset && selectedOffset === choice.offset) input.checked = true;
      input.addEventListener('change', () => {
        if (input.checked) setDstOffset(field, choice.offset, true);
      });
      label.appendChild(input);
      label.appendChild(document.createTextNode(choice.label));
      container.appendChild(label);
    });
    container.classList.remove('hidden');
    return true;
  }

  async function fetchSlotPreview(payload) {
    const res = await fetch(slotPreviewUrl, {
      method: 'POST',
      headers: jsonHeaders(),
      body: JSON.stringify(payload),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return null;
    return data;
  }

  function applyLocalDurationFallback() {
    const s1 = document.getElementById('shift_start').value;
    const e1 = document.getElementById('shift_end').value;
    const s2 = document.getElementById('shift_start_2').value;
    const e2 = document.getElementById('shift_end_2').value;
    const br = Number(document.getElementById('shift_break').value || 0);
    let total = minutesBetween(s1, e1);
    if (s2 && e2) total += minutesBetween(s2, e2);
    total = Math.max(0, total - br);
    const el = document.getElementById('shift-duration');
    if (el) el.textContent = formatDurationLabel(total);

    const crosses = crossesMidnight(s1, e1);
    const mins = minutesBetween(s1, e1);
    const nightHint = document.getElementById('shift-night-hint');
    const warnBox = document.getElementById('shift-duration-warnings');
    const confirmWrap = document.getElementById('shift-end-next-wrap');
    const confirmCb = document.getElementById('shift_end_next_day');
    if (nightHint) {
      if (crosses) {
        nightHint.textContent = 'Salida ' + e1 + ' (+1 día) · duración ' + formatDurationLabel(mins);
        nightHint.classList.remove('hidden');
      } else {
        nightHint.textContent = '';
        nightHint.classList.add('hidden');
      }
    }
    const needsConfirm = crosses && mins >= (14 * 60);
    const exceptional = crosses && mins >= (12 * 60);
    if (warnBox) {
      if (exceptional) {
        warnBox.textContent = needsConfirm
          ? 'Duración excepcional (' + formatDurationLabel(mins) + '). Confirma que la salida es al día siguiente.'
          : 'Duración excepcional: ' + formatDurationLabel(mins) + ' (+1 día).';
        warnBox.classList.remove('hidden');
      } else {
        warnBox.textContent = '';
        warnBox.classList.add('hidden');
      }
    }
    if (confirmWrap) {
      if (needsConfirm) {
        confirmWrap.classList.remove('hidden');
        confirmWrap.classList.add('flex');
      } else {
        confirmWrap.classList.add('hidden');
        confirmWrap.classList.remove('flex');
        if (confirmCb) confirmCb.checked = false;
      }
    }
  }

  function fringeNeedsChoice(preview, selectedStart, selectedEnd) {
    const ambiguousStart = !!(preview?.start_dst && preview.start_dst.ambiguous && !preview.start_dst.resolved);
    const ambiguousEnd = !!(preview?.end_dst && preview.end_dst.ambiguous && !preview.end_dst.resolved);
    return {
      ambiguousStart,
      ambiguousEnd,
      waiting: (ambiguousStart && !selectedStart) || (ambiguousEnd && !selectedEnd),
      nonexistent: !!preview?.requires_valid_local_time,
      blocked: !!preview?.blocked,
    };
  }

  function applyPreviewsToUi(preview1, preview2) {
    const s1 = document.getElementById('shift_start').value;
    const e1 = document.getElementById('shift_end').value;
    const s2 = document.getElementById('shift_start_2').value;
    const e2 = document.getElementById('shift_end_2').value;
    const br = Number(document.getElementById('shift_break').value || 0);
    const selected = {
      start: document.getElementById('shift_start_offset')?.value || '',
      end: document.getElementById('shift_end_offset')?.value || '',
      start_2: document.getElementById('shift_start_offset_2')?.value || '',
      end_2: document.getElementById('shift_end_offset_2')?.value || '',
    };

    const invalidBox = document.getElementById('shift-dst-invalid-box');
    const dstBox = document.getElementById('shift-dst-box');
    const intro = document.getElementById('shift-dst-intro');
    const durHint = document.getElementById('shift-dst-duration');
    const fringe2Box = document.getElementById('shift-dst-fringe-2');
    const nightHint = document.getElementById('shift-night-hint');
    const warnBox = document.getElementById('shift-duration-warnings');
    const confirmWrap = document.getElementById('shift-end-next-wrap');
    const confirmCb = document.getElementById('shift_end_next_day');
    const durationEl = document.getElementById('shift-duration');

    const f1 = fringeNeedsChoice(preview1, selected.start, selected.end);
    const f2 = preview2
      ? fringeNeedsChoice(preview2, selected.start_2, selected.end_2)
      : { ambiguousStart: false, ambiguousEnd: false, waiting: false, nonexistent: false, blocked: false };

    if (f1.nonexistent || f2.nonexistent) {
      clearDstUi();
      const msg = (f1.nonexistent ? preview1?.block_message : null)
        || (f2.nonexistent ? preview2?.block_message : null)
        || 'Esa hora no existe ese día por el cambio al horario de verano. Elige una hora válida.';
      if (invalidBox) {
        invalidBox.textContent = msg;
        invalidBox.classList.remove('hidden');
      }
      state.dstBlocksSave = true;
      if (durationEl) durationEl.textContent = '—';
      return;
    }

    if (invalidBox) {
      invalidBox.classList.add('hidden');
      invalidBox.textContent = '';
    }

    const showedStart = renderDstChoiceGroup(
      document.getElementById('shift-dst-start-choices'),
      'start',
      preview1?.start_dst,
      selected.start,
      'Franja 1'
    );
    const showedEnd = renderDstChoiceGroup(
      document.getElementById('shift-dst-end-choices'),
      'end',
      preview1?.end_dst,
      selected.end,
      'Franja 1'
    );
    const showedStart2 = preview2
      ? renderDstChoiceGroup(
        document.getElementById('shift-dst-start-choices-2'),
        'start_2',
        preview2.start_dst,
        selected.start_2,
        'Franja 2'
      )
      : false;
    const showedEnd2 = preview2
      ? renderDstChoiceGroup(
        document.getElementById('shift-dst-end-choices-2'),
        'end_2',
        preview2.end_dst,
        selected.end_2,
        'Franja 2'
      )
      : false;

    const needsDstChoice = f1.ambiguousStart || f1.ambiguousEnd || f2.ambiguousStart || f2.ambiguousEnd;
    const anyShown = showedStart || showedEnd || showedStart2 || showedEnd2;

    if (needsDstChoice || anyShown) {
      if (dstBox) dstBox.classList.remove('hidden');
      if (intro) {
        intro.textContent = 'Esa noche el reloj se atrasa y la misma hora se repite. Elige la ocurrencia de cada franja afectada.';
      }
      if (fringe2Box) fringe2Box.classList.toggle('hidden', !(showedStart2 || showedEnd2 || f2.ambiguousStart || f2.ambiguousEnd));
      const waiting = f1.waiting || f2.waiting;
      state.dstBlocksSave = waiting || f1.blocked || f2.blocked;
      if (durHint) {
        if (!waiting && (preview1?.duration_minutes || 0) + (preview2?.duration_minutes || 0) > 0) {
          const parts = [];
          if (preview1?.duration_minutes) {
            parts.push('Franja 1: ' + (preview1.duration_label || formatDurationLabel(preview1.duration_minutes)));
          }
          if (preview2?.duration_minutes) {
            parts.push('Franja 2: ' + (preview2.duration_label || formatDurationLabel(preview2.duration_minutes)));
          }
          durHint.textContent = 'Duración real · ' + parts.join(' · ');
          durHint.classList.remove('hidden');
        } else {
          durHint.textContent = 'Selecciona la hora repetida en cada franja afectada para calcular la duración real.';
          durHint.classList.remove('hidden');
        }
      }
    } else {
      if (dstBox) dstBox.classList.add('hidden');
      if (fringe2Box) fringe2Box.classList.add('hidden');
      state.dstBlocksSave = false;
      if (durHint) {
        durHint.classList.add('hidden');
        durHint.textContent = '';
      }
    }

    let total = Number(preview1?.duration_minutes || 0);
    if (preview2) total += Number(preview2.duration_minutes || 0);
    else if (s2 && e2) total += minutesBetween(s2, e2);
    total = Math.max(0, total - br);
    const unresolved = (f1.waiting || f2.waiting) && !(preview1?.duration_minutes) && !(preview2?.duration_minutes);
    if (durationEl) {
      durationEl.textContent = unresolved ? '—' : formatDurationLabel(total || minutesBetween(s1, e1));
    }

    if (nightHint) {
      if (preview1?.crosses_midnight) {
        nightHint.textContent = 'Salida ' + (preview1.end_label || (e1 + ' (+1 día)'))
          + (preview1.duration_minutes
            ? (' · duración ' + (preview1.duration_label || formatDurationLabel(preview1.duration_minutes)))
            : '');
        nightHint.classList.remove('hidden');
      } else {
        nightHint.textContent = '';
        nightHint.classList.add('hidden');
      }
    }

    const mins = Number(preview1?.duration_minutes || minutesBetween(s1, e1));
    const needsConfirm = !!preview1?.requires_end_day_confirmation
      || (preview1?.crosses_midnight && mins >= (14 * 60));
    const exceptional = (preview1?.warnings || []).some((w) => w.code === 'exceptional_duration')
      || (preview1?.crosses_midnight && mins >= (12 * 60));
    if (warnBox) {
      if (exceptional && !needsDstChoice) {
        warnBox.textContent = needsConfirm
          ? 'Duración excepcional (' + formatDurationLabel(mins) + '). Confirma que la salida es al día siguiente.'
          : 'Duración excepcional: ' + formatDurationLabel(mins) + ' (+1 día).';
        warnBox.classList.remove('hidden');
      } else if (!needsDstChoice) {
        warnBox.textContent = '';
        warnBox.classList.add('hidden');
      }
    }
    if (confirmWrap) {
      if (needsConfirm && !needsDstChoice) {
        confirmWrap.classList.remove('hidden');
        confirmWrap.classList.add('flex');
      } else if (!needsConfirm) {
        confirmWrap.classList.add('hidden');
        confirmWrap.classList.remove('flex');
        if (confirmCb) confirmCb.checked = false;
      }
    }
  }

  function updateDuration() {
    applyLocalDurationFallback();
    const date = document.getElementById('shift_date_display')?.value
      || document.getElementById('shift_date')?.value
      || '';
    const s1 = document.getElementById('shift_start')?.value;
    const e1 = document.getElementById('shift_end')?.value;
    const s2 = document.getElementById('shift_start_2')?.value;
    const e2 = document.getElementById('shift_end_2')?.value;
    if (!slotPreviewUrl || !scheduleStoreId || !date || !s1 || !e1) {
      clearDstUi();
      return;
    }

    clearTimeout(dstPreviewTimer);
    const seq = ++dstPreviewSeq;
    dstPreviewTimer = setTimeout(async () => {
      try {
        const body1 = {
          store_id: Number(scheduleStoreId),
          date,
          start_time: s1,
          end_time: e1,
          end_next_day: !!document.getElementById('shift_end_next_day')?.checked,
          end_day_offset: document.getElementById('shift_end_next_day')?.checked ? 1 : null,
          start_offset: document.getElementById('shift_start_offset')?.value || null,
          end_offset: document.getElementById('shift_end_offset')?.value || null,
        };
        const preview1 = await fetchSlotPreview(body1);
        if (seq !== dstPreviewSeq) return;
        if (!preview1) {
          clearDstUi();
          return;
        }
        let preview2 = null;
        if (s2 && e2) {
          preview2 = await fetchSlotPreview({
            store_id: Number(scheduleStoreId),
            date,
            start_time: s2,
            end_time: e2,
            start_offset: document.getElementById('shift_start_offset_2')?.value || null,
            end_offset: document.getElementById('shift_end_offset_2')?.value || null,
          });
          if (seq !== dstPreviewSeq) return;
        }
        applyPreviewsToUi(preview1, preview2);
      } catch (_) {
        if (seq === dstPreviewSeq) clearDstUi();
      }
    }, 220);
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
    ['shift_start_offset', 'shift_end_offset', 'shift_start_offset_2', 'shift_end_offset_2'].forEach((id) => {
      const el = document.getElementById(id);
      if (el) el.value = '';
    });
    document.getElementById('shift_break').value = '0';
    document.getElementById('shift_notes').value = '';
    formShift.querySelectorAll('.shift-repeat-day').forEach((checkbox) => {
      checkbox.checked = false;
      checkbox.disabled = state.mode !== 'create';
    });
    syncRepeatSelectAll('.shift-repeat-day', 'shift-repeat-select-all');
    clearDstUi();
    updateDuration();
    updateRolePreview();
  }

  function defaultAbsenceTypeId() {
    const select = document.getElementById('absence_type_id');
    if (!select) return '';
    const byCode = [...select.options].find((opt) => (opt.dataset.code || '') === 'weekly_rest');
    if (byCode) return byCode.value;
    const byName = [...select.options].find((opt) => /descanso\s*semanal/i.test(opt.textContent || ''));
    return byName ? byName.value : (select.options[0]?.value || '');
  }

  function applyAbsenceTypeDefaults(typeId) {
    const select = document.getElementById('absence_type_id');
    if (!select) return;
    const value = typeId || defaultAbsenceTypeId();
    if (value) select.value = value;
    const mode = select.options[select.selectedIndex]?.dataset?.mode || 'day';
    document.getElementById('absence_mode').value = mode;
    document.getElementById('absence-hours-wrap')?.classList.toggle('hidden', mode !== 'custom');
  }

  function resetAbsenceForm(ctx) {
    document.getElementById('absence_id').value = '';
    document.getElementById('absence_date').value = ctx.date || '';
    document.getElementById('absence_date_display').value = ctx.date || '';
    document.getElementById('absence_employee_id').value = ctx.employeeId || '';
    document.getElementById('absence_hours').value = '8';
    document.getElementById('absence_notes').value = '';
    applyAbsenceTypeDefaults();
    formAbsence.querySelectorAll('.absence-repeat-day').forEach((checkbox) => {
      checkbox.checked = false;
      checkbox.disabled = state.mode !== 'create';
    });
    syncRepeatSelectAll('.absence-repeat-day', 'absence-repeat-select-all');
  }

  function openCreate(ctx, tab, options = {}) {
    state.mode = 'create';
    const targets = Array.isArray(options.targets) ? options.targets : null;
    state.multiCreateTargets = targets && targets.length ? targets : null;
    const multi = state.multiCreateTargets && state.multiCreateTargets.length > 1;
    document.getElementById('drawer-title').textContent = multi
      ? ('Crear en ' + state.multiCreateTargets.length + ' celdas')
      : 'Crear planificación';
    document.getElementById('drawer-context').textContent = multi
      ? (state.multiCreateTargets.length + ' celdas seleccionadas')
      : ((ctx.employeeName || 'Sin asignar') + ' · ' + formatDateLabel(ctx.date));
    document.getElementById('drawer-store').textContent = storeName;
    resetShiftForm(ctx);
    resetAbsenceForm(ctx);
    let initialTab = tab || 'shift';
    // Ausencia requiere empleado
    if (initialTab === 'absence' && !ctx.employeeId && !multi) {
      initialTab = 'shift';
    }
    if (multi && initialTab === 'absence') {
      const eligible = state.multiCreateTargets.filter((t) => t.employeeId);
      if (!eligible.length) initialTab = 'shift';
    }
    setTab(initialTab);
    openDrawer();
  }

  function openCreateForCells(cells) {
    const list = (cells || []).filter(Boolean);
    if (!list.length) return;
    const empty = list.filter(cellIsEmptyForShift);
    const blocked = list.length - empty.length;
    if (!empty.length) {
      alert('No hay celdas vacías en la selección. No se sobrescriben turnos ni ausencias.');
      return;
    }
    if (blocked > 0) {
      const ok = confirm(
        'Se omitirán ' + blocked + ' celda' + (blocked === 1 ? '' : 's')
        + ' con turno o ausencia. ¿Crear el horario en las ' + empty.length
        + ' celda' + (empty.length === 1 ? '' : 's') + ' vacía' + (empty.length === 1 ? '' : 's') + '?'
      );
      if (!ok) return;
    }
    const targets = empty.map((cell) => ({
      date: cell.dataset.date,
      employeeId: cell.dataset.employeeId || '',
      employeeName: cell.dataset.employeeName || 'Sin asignar',
    }));
    openCreate(targets[0], 'shift', { targets });
  }

  function openEditShift(block) {
    state.mode = 'edit-shift';
    state.multiCreateTargets = null;
    syncMultiCreateUi();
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
      const startOff = document.getElementById('shift_start_offset');
      const endOff = document.getElementById('shift_end_offset');
      if (startOff) {
        startOff.value = slots[0].start_offset
          || minutesToOffset(slots[0].starts_utc_offset_minutes)
          || '';
      }
      if (endOff) {
        endOff.value = slots[0].end_offset
          || minutesToOffset(slots[0].ends_utc_offset_minutes)
          || '';
      }
    }
    if (slots[1]) {
      document.getElementById('shift_start_2').value = slots[1].start_time || '';
      document.getElementById('shift_end_2').value = slots[1].end_time || '';
      const startOff2 = document.getElementById('shift_start_offset_2');
      const endOff2 = document.getElementById('shift_end_offset_2');
      if (startOff2) {
        startOff2.value = slots[1].start_offset
          || minutesToOffset(slots[1].starts_utc_offset_minutes)
          || '';
      }
      if (endOff2) {
        endOff2.value = slots[1].end_offset
          || minutesToOffset(slots[1].ends_utc_offset_minutes)
          || '';
      }
    }
    updateDuration();
    updateRolePreview();
    setTab('shift');
    openDrawer();
  }

  function openEditAbsence(block) {
    state.mode = 'edit-absence';
    state.multiCreateTargets = null;
    syncMultiCreateUi();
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

  let saveInFlight = 0;
  let drawerDirty = false;
  let drawerAutosaveTimer = null;
  let skipNavGuard = false;
  const saveStatusEl = document.getElementById('schedule-save-status');

  function setSaveStatus(kind, message) {
    if (!saveStatusEl) return;
    saveStatusEl.textContent = message || '';
    saveStatusEl.classList.remove('text-slate-500', 'text-emerald-600', 'text-rose-600', 'dark:text-slate-400', 'dark:text-emerald-300', 'dark:text-rose-300');
    if (kind === 'saving') {
      saveStatusEl.classList.add('text-slate-500', 'dark:text-slate-400');
    } else if (kind === 'saved') {
      saveStatusEl.classList.add('text-emerald-600', 'dark:text-emerald-300');
    } else if (kind === 'error') {
      saveStatusEl.classList.add('text-rose-600', 'dark:text-rose-300');
    } else {
      saveStatusEl.classList.add('text-slate-500', 'dark:text-slate-400');
    }
  }

  async function trackedFetch(url, options) {
    saveInFlight += 1;
    setSaveStatus('saving', 'Guardando…');
    try {
      const response = await fetch(url, options);
      if (response.status === 419 && await refreshDrawerToken().catch(() => false)) {
        const retry = await fetch(url, {
          ...options,
          headers: {
            ...(options.headers || {}),
            'X-CSRF-TOKEN': csrf,
          },
        });
        if (!retry.ok) {
          setSaveStatus('error', 'Error al guardar');
          return retry;
        }
        setSaveStatus('saved', 'Guardado');
        return retry;
      }
      if (!response.ok) {
        setSaveStatus('error', 'Error al guardar');
        return response;
      }
      setSaveStatus('saved', 'Guardado');
      return response;
    } catch (err) {
      setSaveStatus('error', 'Error al guardar');
      throw err;
    } finally {
      saveInFlight = Math.max(0, saveInFlight - 1);
    }
  }

  async function saveScheduleItem(url, body) {
    const post = () => trackedFetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      redirect: 'manual',
      headers: jsonHeaders(),
      body: JSON.stringify(body),
    });
    return post();
  }

  function refreshCalendarPage() {
    skipNavGuard = true;
    const url = new URL(window.location.href);
    url.searchParams.set('_', String(Date.now()));
    window.location.replace(url.toString());
  }

  function navigationBlocked() {
    return saveInFlight > 0 || drawerDirty;
  }

  window.addEventListener('beforeunload', (e) => {
    if (skipNavGuard || !navigationBlocked()) return;
    e.preventDefault();
    e.returnValue = '';
  });

  document.addEventListener('click', (e) => {
    const a = e.target.closest('a[href]');
    if (!a || skipNavGuard || !navigationBlocked()) return;
    if (a.target === '_blank' || a.hasAttribute('download')) return;
    const href = a.getAttribute('href');
    if (!href || href.startsWith('#') || href.startsWith('javascript:')) return;
    e.preventDefault();
    const msg = saveInFlight > 0
      ? 'Hay un guardado en curso. Espera un momento e inténtalo de nuevo.'
      : 'Hay cambios en el editor sin guardar. ¿Salir sin guardar?';
    if (saveInFlight > 0) {
      alert(msg);
      return;
    }
    if (confirm(msg)) {
      drawerDirty = false;
      skipNavGuard = true;
      window.location.href = a.href;
    }
  }, true);

  document.querySelector('select[name="store_id"]')?.addEventListener('change', (e) => {
    if (!navigationBlocked()) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    if (saveInFlight > 0) {
      alert('Hay un guardado en curso. Espera un momento e inténtalo de nuevo.');
      e.target.form?.reset?.();
      return;
    }
    if (confirm('Hay cambios en el editor sin guardar. ¿Cambiar de establecimiento?')) {
      drawerDirty = false;
      skipNavGuard = true;
      e.target.form?.submit();
    }
  }, true);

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
      '<span class="tabular-nums">' + slot.start_time + '–' + slot.end_time
        + (slot.crosses_midnight ? ' <span class="opacity-90">+1d</span>' : '') + '</span>' +
      (canDelete ? '<button type="button" class="schedule-shift-delete opacity-70 hover:opacity-100" data-shift-id="' + shift.id + '" title="Eliminar">×</button>' : '') +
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
      (canDelete ? '<button type="button" class="schedule-absence-delete opacity-70 hover:opacity-100 text-rose-700 dark:text-rose-300" data-absence-id="' + absence.id + '" title="Eliminar">×</button>' : '') +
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

  function currentDstPayload() {
    return {
      start_offset: document.getElementById('shift_start_offset')?.value || null,
      end_offset: document.getElementById('shift_end_offset')?.value || null,
      start_offset_2: document.getElementById('shift_start_offset_2')?.value || null,
      end_offset_2: document.getElementById('shift_end_offset_2')?.value || null,
    };
  }

  async function saveDrawer() {
    errBox.classList.add('hidden');
    errBox.textContent = '';
    if (state.tab === 'shift' && state.dstBlocksSave) {
      errBox.textContent = 'Resuelve el cambio de horario (hora repetida o inexistente) antes de guardar.';
      errBox.classList.remove('hidden');
      return;
    }
    const saveBtn = document.getElementById('drawer-save');
    if (saveBtn) {
      saveBtn.disabled = true;
      saveBtn.textContent = 'Guardando…';
    }

    try {
      if (state.tab === 'shift') {
        const multiTargets = Array.isArray(state.multiCreateTargets) ? state.multiCreateTargets : null;
        const isMultiCreate = !document.getElementById('shift_id').value
          && multiTargets
          && multiTargets.length > 0;

        if (isMultiCreate) {
          const base = {
            plan_version_id: Number(planVersionId),
            schedule_role_id: document.getElementById('shift_role_id').value || null,
            planned_break_minutes: Number(document.getElementById('shift_break').value || 0),
            notes: document.getElementById('shift_notes').value || null,
            start_time: document.getElementById('shift_start').value,
            end_time: document.getElementById('shift_end').value,
            start_time_2: document.getElementById('shift_start_2').value || null,
            end_time_2: document.getElementById('shift_end_2').value || null,
            end_next_day: !!document.getElementById('shift_end_next_day')?.checked,
            end_day_offset: document.getElementById('shift_end_next_day')?.checked ? 1 : null,
            ...currentDstPayload(),
          };
          let created = 0;
          const skipped = [];
          for (const target of multiTargets) {
            const body = {
              ...base,
              employee_id: target.employeeId || null,
              date: target.date,
            };
            const res = await saveScheduleItem(shiftStoreUrl, body);
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
              const msg = data.message
                || (data.errors ? Object.values(data.errors).flat().join(' ') : null)
                || 'Conflicto o error al guardar';
              skipped.push(formatDateLabel(target.date) + ' · ' + (target.employeeName || 'Sin asignar') + ': ' + msg);
              continue;
            }
            created += Number(data.created || (Array.isArray(data.shifts) ? data.shifts.length : 1) || 1);
            if (Array.isArray(data.skipped) && data.skipped.length) {
              skipped.push(...data.skipped);
            }
          }
          drawerDirty = false;
          if (created === 0) {
            errBox.textContent = skipped[0] || 'No se pudo crear ningún turno.';
            errBox.classList.remove('hidden');
            setSaveStatus('error', 'Error al guardar');
            return;
          }
          if (skipped.length) {
            queueToast(
              'Creados ' + created + ' · omitidos ' + skipped.length + ': ' + skipped.slice(0, 2).join(' · '),
              true
            );
          } else {
            queueToast(created === 1 ? 'Turno creado' : (created + ' turnos creados'));
          }
          closeDrawer();
          refreshCalendarPage();
          return;
        }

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
          end_next_day: !!document.getElementById('shift_end_next_day')?.checked,
          end_day_offset: document.getElementById('shift_end_next_day')?.checked ? 1 : null,
          ...currentDstPayload(),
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
        drawerDirty = false;
        // Siempre recargar para sincronizar con el borrador del servidor
        // (evita turnos “fantasma” en BD que no se ven y luego dan solape).
        if (Array.isArray(data.shifts) && data.shifts.length) {
          paintShifts(data.shifts);
        }
        if (Array.isArray(data.skipped) && data.skipped.length) {
          queueToast(data.message || data.skipped.join(' · '), true);
        }
        closeDrawer();
        refreshCalendarPage();
        return;
      }

      const multiTargets = Array.isArray(state.multiCreateTargets) ? state.multiCreateTargets : null;
      const isMultiCreate = !document.getElementById('absence_id').value
        && multiTargets
        && multiTargets.length > 0;

      if (isMultiCreate) {
        const eligible = multiTargets.filter((t) => t.employeeId);
        if (!eligible.length) {
          errBox.textContent = 'Las ausencias requieren empleado asignado.';
          errBox.classList.remove('hidden');
          setSaveStatus('error', 'Error al guardar');
          return;
        }
        const base = {
          plan_version_id: Number(planVersionId),
          absence_type_id: Number(document.getElementById('absence_type_id').value),
          coverage_mode: document.getElementById('absence_mode').value,
          custom_hours: document.getElementById('absence_hours').value,
          notes: document.getElementById('absence_notes').value || null,
        };
        let created = 0;
        const skipped = [];
        for (const target of multiTargets) {
          if (!target.employeeId) {
            skipped.push(formatDateLabel(target.date) + ' · ' + (target.employeeName || 'Sin asignar') + ': sin empleado');
            continue;
          }
          const body = {
            ...base,
            employee_id: Number(target.employeeId),
            date: target.date,
            starts_on: target.date,
            ends_on: target.date,
          };
          const res = await saveScheduleItem(absenceStoreUrl, body);
          const data = await res.json().catch(() => ({}));
          if (!res.ok) {
            const msg = data.message
              || (data.errors ? Object.values(data.errors).flat().join(' ') : null)
              || 'Conflicto o error al guardar';
            skipped.push(formatDateLabel(target.date) + ' · ' + (target.employeeName || 'Sin asignar') + ': ' + msg);
            continue;
          }
          created += Number(data.created || (Array.isArray(data.absences) ? data.absences.length : 1) || 1);
        }
        drawerDirty = false;
        if (created === 0) {
          errBox.textContent = skipped[0] || 'No se pudo crear ninguna ausencia.';
          errBox.classList.remove('hidden');
          setSaveStatus('error', 'Error al guardar');
          return;
        }
        if (skipped.length) {
          queueToast(
            'Creadas ' + created + ' · omitidas ' + skipped.length + ': ' + skipped.slice(0, 2).join(' · '),
            true
          );
        } else {
          queueToast(created === 1 ? 'Ausencia creada' : (created + ' ausencias creadas'));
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
      drawerDirty = false;
      if (Array.isArray(data.absences) && data.absences.length) {
        paintAbsences(data.absences);
      }
      closeDrawer();
      refreshCalendarPage();
    } catch (err) {
      errBox.textContent = 'Error de red al guardar. Reintenta.';
      errBox.classList.remove('hidden');
      setSaveStatus('error', 'Error al guardar');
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
      const delAbs = e.target.closest('.schedule-absence-delete');
      if (!canEdit && !(canDelete && (delShift || delAbs))) return;
      if (delShift) {
        e.preventDefault();
        e.stopPropagation();
        deleteShift(delShift.dataset.shiftId);
        return;
      }
      if (delAbs) {
        e.preventDefault();
        e.stopPropagation();
        deleteAbsence(delAbs.dataset.absenceId);
        return;
      }
      if (state.suppressNextClick) {
        state.suppressNextClick = false;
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

  // —— Menú contextual de celdas ——
  const cellContextMenu = document.getElementById('cell-context-menu');
  let longPressTimer = null;
  let longPressOrigin = null;

  function hideCellContextMenu() {
    if (!cellContextMenu) return;
    cellContextMenu.classList.add('hidden');
    cellContextMenu.setAttribute('hidden', 'hidden');
  }

  function positionCellContextMenu(clientX, clientY) {
    if (!cellContextMenu) return;
    cellContextMenu.classList.remove('hidden');
    cellContextMenu.removeAttribute('hidden');
    const pad = 8;
    const rect = cellContextMenu.getBoundingClientRect();
    let left = clientX;
    let top = clientY;
    if (left + rect.width > window.innerWidth - pad) {
      left = Math.max(pad, window.innerWidth - rect.width - pad);
    }
    if (top + rect.height > window.innerHeight - pad) {
      top = Math.max(pad, window.innerHeight - rect.height - pad);
    }
    cellContextMenu.style.left = left + 'px';
    cellContextMenu.style.top = top + 'px';
  }

  function openCellContextMenu(cell, event) {
    if (!cellContextMenu || !cell) return;
    hideCellContextMenu();
    document.getElementById('row-transfer-context')?.classList.add('hidden');

    const key = cellKey(cell);
    if (!state.selected.has(key)) {
      selectCell(cell, false);
    }

    const cells = selectedCells();
    const shiftBlocks = uniqueShiftBlocksInSelection();
    const absenceBlocks = uniqueAbsenceBlocksInSelection();
    const emptyCells = cells.filter(cellIsEmptyForShift);
    const singleEditable = cells.length === 1 && shiftBlocks.length === 1 && !absenceBlocks.length;

    const createEditBtn = cellContextMenu.querySelector('[data-action="create-edit"]');
    const copyBtn = cellContextMenu.querySelector('[data-action="copy"]');
    const pasteBtn = cellContextMenu.querySelector('[data-action="paste"]');
    const deleteShiftBtn = cellContextMenu.querySelector('[data-action="delete-shifts"]');
    const deleteAbsBtn = cellContextMenu.querySelector('[data-action="delete-absences"]');
    const label = createEditBtn?.querySelector('[data-label]');

    if (singleEditable) {
      if (label) label.textContent = 'Editar turno';
      createEditBtn.disabled = false;
      createEditBtn.dataset.mode = 'edit';
    } else if (emptyCells.length) {
      if (label) label.textContent = emptyCells.length > 1 ? ('Crear turno (' + emptyCells.length + ')') : 'Crear turno';
      createEditBtn.disabled = false;
      createEditBtn.dataset.mode = 'create';
    } else {
      if (label) label.textContent = 'Crear turno';
      createEditBtn.disabled = true;
      createEditBtn.dataset.mode = '';
    }

    copyBtn.disabled = !(shiftBlocks.length || absenceBlocks.length);
    pasteBtn.disabled = !clipboardHasContent();
    const deleteShiftLabel = deleteShiftBtn?.querySelector('span:last-child');
    if (shiftBlocks.length && absenceBlocks.length) {
      deleteShiftBtn.disabled = false;
      if (deleteShiftLabel) deleteShiftLabel.textContent = 'Eliminar selección';
    } else if (shiftBlocks.length) {
      deleteShiftBtn.disabled = false;
      if (deleteShiftLabel) deleteShiftLabel.textContent = shiftBlocks.length > 1 ? 'Eliminar turnos' : 'Eliminar turno';
    } else if (absenceBlocks.length) {
      deleteShiftBtn.disabled = false;
      if (deleteShiftLabel) deleteShiftLabel.textContent = absenceBlocks.length > 1 ? 'Eliminar ausencias' : 'Eliminar ausencia';
    } else {
      deleteShiftBtn.disabled = true;
      if (deleteShiftLabel) deleteShiftLabel.textContent = 'Eliminar turno';
    }

    if (absenceBlocks.length && shiftBlocks.length) {
      deleteAbsBtn.classList.remove('hidden');
      deleteAbsBtn.classList.add('flex');
      deleteAbsBtn.disabled = false;
    } else {
      deleteAbsBtn.classList.add('hidden');
      deleteAbsBtn.classList.remove('flex');
      deleteAbsBtn.disabled = true;
    }

    const x = event?.clientX ?? (cell.getBoundingClientRect().left + 12);
    const y = event?.clientY ?? (cell.getBoundingClientRect().top + 12);
    positionCellContextMenu(x, y);
  }

  cellContextMenu?.querySelectorAll('[data-action]').forEach((btn) => {
    btn.addEventListener('click', async (e) => {
      e.preventDefault();
      e.stopPropagation();
      const action = btn.dataset.action;
      hideCellContextMenu();
      if (btn.disabled) return;

      if (action === 'create-edit') {
        if (btn.dataset.mode === 'edit') {
          const block = uniqueShiftBlocksInSelection()[0];
          if (block) openEditShift(block);
          return;
        }
        openCreateForCells(selectedCells());
        return;
      }
      if (action === 'copy') {
        copySelectionToClipboard();
        return;
      }
      if (action === 'paste') {
        await pasteClipboard();
        return;
      }
      if (action === 'delete-shifts') {
        await deleteSelectedPlanningItems();
        return;
      }
      if (action === 'delete-absences') {
        await deleteSelectedAbsences();
      }
    });
  });

  document.querySelectorAll('.schedule-cell').forEach((cell) => {
    cell.addEventListener('contextmenu', (e) => {
      e.preventDefault();
      e.stopPropagation();
      openCellContextMenu(cell, e);
    });

    cell.addEventListener('touchstart', (e) => {
      if (e.touches.length !== 1) return;
      const touch = e.touches[0];
      longPressOrigin = { x: touch.clientX, y: touch.clientY, cell };
      clearTimeout(longPressTimer);
      longPressTimer = setTimeout(() => {
        if (!longPressOrigin || longPressOrigin.cell !== cell) return;
        state.suppressNextClick = true;
        openCellContextMenu(cell, { clientX: longPressOrigin.x, clientY: longPressOrigin.y });
        longPressOrigin = null;
      }, 520);
    }, { passive: true });

    cell.addEventListener('touchmove', (e) => {
      if (!longPressOrigin || !e.touches[0]) return;
      const touch = e.touches[0];
      const dx = Math.abs(touch.clientX - longPressOrigin.x);
      const dy = Math.abs(touch.clientY - longPressOrigin.y);
      if (dx > 12 || dy > 12) {
        clearTimeout(longPressTimer);
        longPressOrigin = null;
      }
    }, { passive: true });

    cell.addEventListener('touchend', () => {
      clearTimeout(longPressTimer);
      longPressOrigin = null;
    });
    cell.addEventListener('touchcancel', () => {
      clearTimeout(longPressTimer);
      longPressOrigin = null;
    });
  });

  document.addEventListener('click', (e) => {
    if (e.target.closest?.('#cell-context-menu')) return;
    hideCellContextMenu();
  });
  document.addEventListener('scroll', hideCellContextMenu, true);

  function shiftBlockToClipboardItem(block) {
    const cell = block.closest('.schedule-cell');
    let slots = [];
    try { slots = JSON.parse(block.dataset.slots || '[]'); } catch (_) { slots = []; }
    if (!slots.length) {
      slots = [{ starts_at: block.dataset.startsAt, ends_at: block.dataset.endsAt }];
    }
    return {
      kind: 'shift',
      employee_id: block.dataset.employeeId ? Number(block.dataset.employeeId) : null,
      schedule_role_id: block.dataset.roleId ? Number(block.dataset.roleId) : null,
      planned_break_minutes: Number(block.dataset.break || 0),
      notes: block.dataset.notes || null,
      source_date: cell?.dataset.date || String(slots[0]?.starts_at || block.dataset.startsAt || '').slice(0, 10),
      slots: slots.map((s) => ({
        starts_at: s.starts_at || s.startsAt,
        ends_at: s.ends_at || s.endsAt,
        starts_utc_offset_minutes: s.starts_utc_offset_minutes ?? null,
        ends_utc_offset_minutes: s.ends_utc_offset_minutes ?? null,
        start_offset: s.start_offset || null,
        end_offset: s.end_offset || null,
      })),
      _shiftId: Number(block.dataset.shiftId),
    };
  }

  async function deleteShift(id) {
    if (!canDelete || !id) return;
    await deleteShiftsByIds([id], {
      confirmMsg: '¿Eliminar turno del borrador?',
    });
  }

  async function deleteAbsence(id) {
    if (!canDelete || !id) return;
    await deleteAbsencesByIds([id], {
      confirmMsg: '¿Eliminar ausencia del borrador?',
    });
  }

  async function deleteDraftItemsBatch(shiftIds, absenceIds, options = {}) {
    const shifts = [...new Set((shiftIds || []).map(Number).filter((id) => Number.isFinite(id) && id > 0))];
    const absences = [...new Set((absenceIds || []).map(Number).filter((id) => Number.isFinite(id) && id > 0))];
    if (!canDelete || (!shifts.length && !absences.length)) return false;
    if (options.confirmMsg && !confirm(options.confirmMsg)) return false;

    const res = await trackedFetch(deleteBatchUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: jsonHeaders(),
      body: JSON.stringify({
        plan_version_id: Number(planVersionId),
        shift_ids: shifts,
        absence_ids: absences,
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      setSaveStatus('error', 'Error al guardar');
      alert(data.message || Object.values(data.errors || {}).flat().join(' ') || 'No se pudo eliminar.');
      return false;
    }

    const deletedShifts = Array.isArray(data.shifts) ? data.shifts : [];
    const deletedAbsences = Array.isArray(data.absences) ? data.absences : [];
    if (!options.skipUndo) {
      state.undoStack.push({
        type: 'delete_batch',
        shifts: deletedShifts,
        absences: deletedAbsences,
      });
      state.redoStack = [];
      persistHistory();
    }

    const total = deletedShifts.length + deletedAbsences.length;
    if (!options.silentToast) {
      if (deletedShifts.length && !deletedAbsences.length) {
        queueToast(deletedShifts.length === 1 ? 'Turno eliminado' : (deletedShifts.length + ' turnos eliminados'));
      } else if (deletedAbsences.length && !deletedShifts.length) {
        queueToast(deletedAbsences.length === 1 ? 'Ausencia eliminada' : (deletedAbsences.length + ' ausencias eliminadas'));
      } else {
        queueToast(total + ' elementos eliminados');
      }
    }
    refreshCalendarPage();
    return total > 0;
  }

  async function deleteShiftsByIds(ids, options = {}) {
    return deleteDraftItemsBatch(ids, [], options);
  }

  async function deleteAbsencesByIds(ids, options = {}) {
    return deleteDraftItemsBatch([], ids, options);
  }

  document.querySelectorAll('.drawer-tab').forEach((btn) => {
    btn.addEventListener('click', () => setTab(btn.dataset.tab));
  });
  document.getElementById('drawer-close')?.addEventListener('click', closeDrawer);
  document.getElementById('drawer-cancel')?.addEventListener('click', closeDrawer);
  backdrop?.addEventListener('click', closeDrawer);
  document.getElementById('drawer-save')?.addEventListener('click', () => {
    clearTimeout(drawerAutosaveTimer);
    saveDrawer();
  });

  function markDrawerDirty() {
    if (!drawer || drawer.getAttribute('aria-hidden') === 'true') return;
    drawerDirty = true;
    clearTimeout(drawerAutosaveTimer);
    // Sin autosave: el drawer se cierra y recarga al guardar, así que un timer cortaba
    // la edición (sobre todo crear en varias celdas) antes de terminar horas/puesto/descanso.
    setSaveStatus('idle', 'Sin guardar');
  }

  [formShift, formAbsence].forEach((form) => {
    form?.addEventListener('input', markDrawerDirty);
    form?.addEventListener('change', markDrawerDirty);
  });
  document.getElementById('btn-open-editor')?.addEventListener('click', () => {
    openCreate({ date: new Date().toISOString().slice(0, 10), employeeId: '', employeeName: 'Sin asignar' }, 'shift');
  });
  document.getElementById('btn-copy-week')?.addEventListener('click', () => {
    document.getElementById('modal-copy-week')?.showModal();
  });

  ['shift_start', 'shift_end', 'shift_start_2', 'shift_end_2', 'shift_break'].forEach((id) => {
    document.getElementById(id)?.addEventListener('input', () => {
      if (id === 'shift_start') {
        const el = document.getElementById('shift_start_offset');
        if (el) el.value = '';
      }
      if (id === 'shift_end') {
        const el = document.getElementById('shift_end_offset');
        if (el) el.value = '';
      }
      if (id === 'shift_start_2') {
        const el = document.getElementById('shift_start_offset_2');
        if (el) el.value = '';
      }
      if (id === 'shift_end_2') {
        const el = document.getElementById('shift_end_offset_2');
        if (el) el.value = '';
      }
      updateDuration();
    });
  });
  document.getElementById('shift_end_next_day')?.addEventListener('change', updateDuration);
  document.getElementById('shift_role_id')?.addEventListener('change', updateRolePreview);
  bindRepeatSelectAll('.shift-repeat-day', 'shift-repeat-select-all');
  bindRepeatSelectAll('.absence-repeat-day', 'absence-repeat-select-all');
  document.getElementById('shift_date_display')?.addEventListener('change', (e) => {
    document.getElementById('shift_date').value = e.target.value;
    ['shift_start_offset', 'shift_end_offset', 'shift_start_offset_2', 'shift_end_offset_2'].forEach((id) => {
      const el = document.getElementById(id);
      if (el) el.value = '';
    });
    updateDuration();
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
    const items = uniqueShiftBlocksInSelection().map(shiftBlockToClipboardItem);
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

  function clipboardHasContent() {
    return !!(state.clipboard?.items?.length);
  }

  function copySelectionToClipboard() {
    const items = collectShiftsFromSelection();
    if (!items.length) {
      showToast('No hay turnos ni ausencias en la selección para copiar.', true);
      return false;
    }
    state.clipboard = { mode: 'copy', items };
    try { navigator.clipboard.writeText(JSON.stringify(state.clipboard)); } catch (_) {}
    showToast(items.length === 1 ? 'Copiado' : (items.length + ' elementos copiados'));
    return true;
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
      slots: (item.slots || []).map((s) => {
        const keepChoice = offsetDays === 0;
        const startOff = s.starts_utc_offset_minutes;
        const endOff = s.ends_utc_offset_minutes;
        const hasStart = startOff !== null && startOff !== undefined && startOff !== '';
        const hasEnd = endOff !== null && endOff !== undefined && endOff !== '';

        return {
          starts_at: addDaysToWallClock(s.starts_at, offsetDays),
          ends_at: addDaysToWallClock(s.ends_at, offsetDays),
          starts_utc_offset_minutes: keepChoice ? (startOff ?? null) : null,
          ends_utc_offset_minutes: keepChoice ? (endOff ?? null) : null,
          dst_choice_confirmed: keepChoice && (hasStart || hasEnd),
        };
      }),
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
          msg += ' · ' + errors.length + ' omitida' + (errors.length === 1 ? '' : 's') + ': ' + errors[0];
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

    const sourceKeys = [...new Set(clip.items.map((item) =>
      String(item.employee_id ?? '') + '|' + itemSourceDate(item)
    ))];
    const isSingleStamp = clip.items.filter((i) => i.kind === 'shift').length <= 1
      && clip.items.filter((i) => i.kind === 'absence').length <= 1
      && sourceKeys.length <= 1;

    if (!isSingleStamp && targets.length > 1 && targets.length !== sourceKeys.length) {
      const ok = confirm(
        'El bloque copiado tiene ' + sourceKeys.length + ' celda(s) de origen y hay '
        + targets.length + ' destinos. La distribución es ambigua: se pegará el bloque completo en cada destino '
        + '(pueden surgir solapes omitidos). ¿Continuar?'
      );
      if (!ok) return;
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
    } else if (!isSingleStamp && targets.length === sourceKeys.length) {
      // Mapear bloque 1:1 ordenando orígenes y destinos.
      const sortedTargets = [...targets].sort((a, b) =>
        String(a.dataset.date).localeCompare(String(b.dataset.date))
        || String(a.dataset.employeeId || '').localeCompare(String(b.dataset.employeeId || ''))
      );
      const groups = new Map();
      clip.items.forEach((item) => {
        const key = String(item.employee_id ?? '') + '|' + itemSourceDate(item);
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(item);
      });
      const sortedKeys = [...groups.keys()].sort((a, b) => {
        const [, da] = a.split('|');
        const [, db] = b.split('|');
        return String(da).localeCompare(String(db)) || a.localeCompare(b);
      });
      sortedKeys.forEach((key, idx) => {
        const cell = sortedTargets[idx];
        if (!cell) return;
        const sourceDate = key.split('|')[1];
        const offset = daysBetweenDates(sourceDate, cell.dataset.date);
        const employeeId = cell.dataset.employeeId ? Number(cell.dataset.employeeId) : null;
        groups.get(key).forEach((item) => {
          const built = buildPastePayloadItem(item, offset, employeeId);
          const pKey = pastePayloadKey(built);
          if (seenPayload.has(pKey)) return;
          seenPayload.add(pKey);
          payload.push(built);
        });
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
      itemsPerTarget: isSingleStamp ? 1 : clip.items.length,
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
    if (entry.type === 'delete_batch' || entry.type === 'delete_shifts') {
      const shifts = entry.type === 'delete_batch'
        ? (entry.shifts || [])
        : (entry.items || []).map((item) => ({
            id: item._shiftId,
            fingerprint: item.fingerprint,
          })).filter((row) => row.id && row.fingerprint);
      const absences = entry.type === 'delete_batch' ? (entry.absences || []) : [];
      if (!shifts.length && !absences.length) {
        alert('No se puede deshacer: faltan datos de la eliminación.');
        return;
      }
      const res = await trackedFetch(restoreDeletedBatchUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: jsonHeaders(),
        body: JSON.stringify({
          plan_version_id: Number(planVersionId),
          shifts,
          absences,
        }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        state.undoStack.push(entry);
        persistHistory();
        alert(data.message || Object.values(data.errors || {}).flat().join(' ') || 'No se pudo deshacer la eliminación.');
        return;
      }
      state.redoStack.push(entry);
      persistHistory();
      queueToast('Eliminación deshecha');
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
    if (entry.type === 'delete_batch' || entry.type === 'delete_shifts') {
      const shifts = entry.type === 'delete_batch'
        ? (entry.shifts || [])
        : (entry.items || []).map((item) => ({
            id: item._shiftId,
            fingerprint: item.fingerprint,
          })).filter((row) => row.id && row.fingerprint);
      const absences = entry.type === 'delete_batch' ? (entry.absences || []) : [];
      const res = await trackedFetch(redeleteRestoredBatchUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: jsonHeaders(),
        body: JSON.stringify({
          plan_version_id: Number(planVersionId),
          shifts,
          absences,
        }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        state.redoStack.push(entry);
        persistHistory();
        alert(data.message || Object.values(data.errors || {}).flat().join(' ') || 'No se pudo rehacer la eliminación.');
        return;
      }
      // Actualizar fingerprints por si el servidor regenera (deben coincidir).
      entry.shifts = Array.isArray(data.shifts) ? data.shifts : shifts;
      entry.absences = Array.isArray(data.absences) ? data.absences : absences;
      entry.type = 'delete_batch';
      state.undoStack.push(entry);
      persistHistory();
      queueToast('Eliminación rehecha');
      refreshCalendarPage();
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

  function selectionDeleteMessage(shiftCount, absenceCount) {
    const parts = [];
    if (shiftCount === 1) parts.push('1 turno');
    else if (shiftCount > 1) parts.push(shiftCount + ' turnos');
    if (absenceCount === 1) parts.push('1 ausencia');
    else if (absenceCount > 1) parts.push(absenceCount + ' ausencias');
    return '¿Eliminar ' + parts.join(' y ') + ' del borrador?';
  }

  async function deleteSelectedPlanningItems() {
    const shiftIds = uniqueShiftBlocksInSelection().map((b) => b.dataset.shiftId).filter(Boolean);
    const absenceIds = uniqueAbsenceBlocksInSelection().map((b) => b.dataset.absenceId).filter(Boolean);
    if (!shiftIds.length && !absenceIds.length) return;
    await deleteDraftItemsBatch(shiftIds, absenceIds, {
      confirmMsg: selectionDeleteMessage(shiftIds.length, absenceIds.length),
    });
  }

  async function deleteSelectedShifts() {
    await deleteSelectedPlanningItems();
  }

  async function deleteSelectedAbsences() {
    const blocks = uniqueAbsenceBlocksInSelection();
    if (!blocks.length) return;
    const ids = blocks.map((b) => b.dataset.absenceId);
    const msg = ids.length === 1
      ? '¿Eliminar 1 ausencia del borrador?'
      : ('¿Eliminar ' + ids.length + ' ausencias del borrador?');
    await deleteAbsencesByIds(ids, { confirmMsg: msg });
  }

  function drawerIsOpen() {
    return drawer && drawer.getAttribute('aria-hidden') !== 'true'
      && !drawer.classList.contains('translate-x-full');
  }

  function anyDialogOpen() {
    return !!document.querySelector('dialog[open]');
  }

  function calendarKeysEnabled(e) {
    if (Kbd?.shouldHandleCalendarKeys) {
      return Kbd.shouldHandleCalendarKeys(e.target, {
        drawerOpen: drawerIsOpen(),
        dialogOpen: anyDialogOpen(),
      });
    }
    if (anyDialogOpen()) return false;
    if (isTypingTarget(e.target)) return false;
    if (drawerIsOpen() && e.target?.closest?.('#schedule-drawer')) return false;
    return !!(
      e.target?.classList?.contains('schedule-cell')
      || e.target?.closest?.('#schedule-grid')
    );
  }

  function moveActiveByArrow(dir, extend) {
    const grid = getScheduleGrid();
    const current = state.activeCell || state.anchorCell || document.activeElement?.closest?.('.schedule-cell');
    if (!current) return false;
    const next = Kbd?.neighborCell
      ? Kbd.neighborCell(grid, current, dir)
      : null;
    if (!next) return true; // handled, boundary
    if (extend) {
      const anchor = state.anchorCell || current;
      selectRange(anchor, next);
    } else {
      selectCell(next, false);
    }
    return true;
  }

  function openEditorForSelection() {
    const cells = selectedCells();
    if (!cells.length) {
      const fallback = state.activeCell || state.anchorCell;
      if (!fallback) return;
      cells.push(fallback);
      selectCell(fallback, false);
    }
    const shiftBlocks = uniqueShiftBlocksInSelection();
    const absenceBlocks = uniqueAbsenceBlocksInSelection();
    const empty = cells.filter(cellIsEmptyForShift);
    if (cells.length === 1 && shiftBlocks.length === 1 && !absenceBlocks.length) {
      openEditShift(shiftBlocks[0]);
      return;
    }
    if (empty.length) {
      openCreateForCells(cells);
      return;
    }
    if (cells.length === 1 && absenceBlocks.length === 1 && !shiftBlocks.length) {
      openEditAbsence(absenceBlocks[0]);
      return;
    }
    showToast('La selección no admite crear/editar con Enter. Usa el menú contextual.', true);
  }

  function selectAllEditableCells() {
    const grid = getScheduleGrid();
    const flat = grid.flat();
    if (!flat.length) return;
    clearSelection();
    flat.forEach((cell) => {
      cell.classList.add('selected', 'ring-2', 'ring-brand-500');
      state.selected.add(cellKey(cell));
    });
    state.anchorCell = flat[0];
    markActiveCell(flat[flat.length - 1]);
    showToast(flat.length + ' celdas seleccionadas');
  }

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      if (cellContextMenu && !cellContextMenu.classList.contains('hidden')) {
        e.preventDefault();
        hideCellContextMenu();
        state.activeCell?.focus?.({ preventScroll: true });
        return;
      }
      if (drawerIsOpen()) {
        e.preventDefault();
        if (drawerDirty && !confirm('Hay cambios sin guardar en el editor. ¿Cerrar sin guardar?')) {
          return;
        }
        closeDrawer();
        state.activeCell?.focus?.({ preventScroll: true });
        return;
      }
      if (!calendarKeysEnabled(e) && !state.activeCell) return;
      if (state.selected.size > 1) {
        e.preventDefault();
        collapseSelectionToActive();
      }
      return;
    }

    if (!canEdit || !calendarKeysEnabled(e)) return;

    if (e.key === 'ContextMenu' || (e.shiftKey && e.key === 'F10')) {
      const cell = state.activeCell || document.activeElement?.closest?.('.schedule-cell') || state.anchorCell;
      if (cell) {
        e.preventDefault();
        openCellContextMenu(cell, null);
      }
      return;
    }

    const arrowMap = {
      ArrowLeft: 'left',
      ArrowRight: 'right',
      ArrowUp: 'up',
      ArrowDown: 'down',
    };
    if (arrowMap[e.key]) {
      e.preventDefault();
      hideCellContextMenu();
      moveActiveByArrow(arrowMap[e.key], e.shiftKey);
      return;
    }

    if (e.key === 'Enter') {
      if (e.repeat) return;
      e.preventDefault();
      hideCellContextMenu();
      openEditorForSelection();
      return;
    }

    const meta = e.metaKey || e.ctrlKey;
    const key = e.key.toLowerCase();
    if (meta && key === 'a') {
      e.preventDefault();
      selectAllEditableCells();
      return;
    }
    if (meta && key === 'c') {
      e.preventDefault();
      copySelectionToClipboard();
      return;
    }
    if (meta && key === 'x') {
      e.preventDefault();
      state.clipboard = { mode: 'cut', items: collectShiftsFromSelection() };
      return;
    }
    if (meta && key === 'v') {
      e.preventDefault();
      pasteClipboard();
      return;
    }
    if (key === 'delete' || key === 'backspace') {
      if (!canDelete) return;
      e.preventDefault();
      deleteSelectedPlanningItems();
      return;
    }
    if (meta && key === 'z' && !e.shiftKey) {
      e.preventDefault();
      undoLastAction();
      return;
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
    const sourceShifts = Number(preview?.source_shifts ?? from.shifts ?? 0);
    const targetShifts = Number(preview?.target_shifts ?? to.shifts ?? 0);
    const sourceAbs = Number(preview?.source_absences ?? from.absences ?? 0);
    const targetAbs = Number(preview?.target_absences ?? to.absences ?? 0);
    pendingTransfer = {
      fromId: Number(fromId),
      toId: Number(toId),
    };
    if (transferSummary) {
      transferSummary.textContent = 'De «' + from.name + '» (' + sourceShifts + ' turnos, ' + sourceAbs + ' ausencias) a «'
        + to.name + '» (' + targetShifts + ' turnos, ' + targetAbs + ' ausencias).';
    }

    const replaceCount = Number(preview?.replace_target_shifts ?? to.shifts ?? 0);
    if (transferReplace) {
      if (replaceCount > 0) {
        transferReplace.textContent = 'Copiar horarios sustituirá '
          + replaceCount + ' turno' + (replaceCount === 1 ? '' : 's')
          + ' existente' + (replaceCount === 1 ? '' : 's')
          + ' de «' + to.name + '». Las ausencias del destino se quedan en su sitio.';
        transferReplace.classList.remove('hidden');
      } else {
        transferReplace.textContent = '';
        transferReplace.classList.add('hidden');
      }
    }

    const warnings = Array.isArray(preview?.warnings) ? preview.warnings.slice() : [];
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
    pendingTransfer = null;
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

  // —— Publicar horarios (multi-semana) ——
  const publishModal = document.getElementById('modal-publish-schedules');
  const publishPreviewUrl = app.dataset.publishPreviewUrl;
  const publishReviewUrl = app.dataset.publishReviewUrl;
  const publishBatchUrl = app.dataset.publishBatchUrl;
  const currentWeekStart = app.dataset.weekStart;
  const storeId = app.dataset.storeId;
  let publishMonthAnchor = currentWeekStart || new Date().toISOString().slice(0, 10);
  let publishWeeksCache = [];
  let publishReviewData = null;
  let publishBatchId = null;

  function badgeClass(status) {
    if (status === 'published') return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200';
    if (status === 'unpublished_changes') return 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200';
    if (status === 'draft') return 'bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200';
    return 'bg-slate-100 text-slate-600 dark:bg-slate-700/60 dark:text-slate-300';
  }

  async function loadPublishWeeks() {
    const url = new URL(publishPreviewUrl, window.location.origin);
    url.searchParams.set('store_id', storeId);
    url.searchParams.set('month', publishMonthAnchor);
    const res = await fetch(url.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const data = await res.json();
    if (!res.ok) throw new Error(data.message || 'No se pudo cargar el mes');
    document.getElementById('publish-month-label').textContent = data.month_label || data.month;
    document.getElementById('publish-store-label').textContent = data.store_name || storeName;
    publishWeeksCache = data.weeks || [];
    publishMonthAnchor = data.month ? data.month + '-01' : publishMonthAnchor;
    renderPublishWeeks();
    document.getElementById('publish-prev-month').dataset.month = data.prev_month;
    document.getElementById('publish-next-month').dataset.month = data.next_month;
  }

  function renderPublishWeeks() {
    const list = document.getElementById('publish-weeks-list');
    if (!list) return;
    list.innerHTML = publishWeeksCache.map((w) => {
      const disabled = !w.publishable;
      const checked = w.publishable && w.week_start === currentWeekStart ? 'checked' : '';
      return (
        '<label class="flex items-center gap-2 rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 ' +
        (disabled ? 'opacity-60' : '') + '">' +
        '<input type="checkbox" class="publish-week-cb rounded border-slate-300" value="' + escapeHtml(w.week_start) + '" ' +
        'data-fingerprint="' + escapeHtml(w.fingerprint || '') + '" ' +
        (disabled ? 'disabled' : '') + ' ' + checked + '>' +
        '<span class="flex-1 text-sm text-slate-800 dark:text-slate-100">' + escapeHtml(w.label) + '</span>' +
        '<span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-semibold ' + badgeClass(w.status) + '">' +
        escapeHtml(w.status_label) + '</span></label>'
      );
    }).join('');
    list.querySelectorAll('.publish-week-cb').forEach((cb) => cb.addEventListener('change', updatePublishCount));
    updatePublishCount();
  }

  function selectedPublishWeeks() {
    return [...document.querySelectorAll('.publish-week-cb:checked')].map((cb) => ({
      week: cb.value,
      fingerprint: cb.dataset.fingerprint || '',
    }));
  }

  function updatePublishCount() {
    const n = selectedPublishWeeks().length;
    const el = document.getElementById('publish-selected-count');
    if (el) el.textContent = n + (n === 1 ? ' seleccionada' : ' seleccionadas');
  }

  function showPublishStep(step) {
    const select = document.getElementById('publish-step-select');
    const review = document.getElementById('publish-step-review');
    const reviewBtn = document.getElementById('publish-review-btn');
    const confirmBtn = document.getElementById('publish-confirm-btn');
    const backBtn = document.getElementById('publish-back');
    if (step === 'review') {
      select?.classList.add('hidden');
      review?.classList.remove('hidden');
      reviewBtn?.classList.add('hidden');
      confirmBtn?.classList.remove('hidden');
      backBtn?.classList.remove('hidden');
    } else {
      select?.classList.remove('hidden');
      review?.classList.add('hidden');
      reviewBtn?.classList.remove('hidden');
      confirmBtn?.classList.add('hidden');
      backBtn?.classList.add('hidden');
    }
  }

  document.getElementById('btn-publish-schedules')?.addEventListener('click', async () => {
    publishBatchId = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now());
    publishReviewData = null;
    showPublishStep('select');
    publishModal?.showModal();
    try {
      await loadPublishWeeks();
    } catch (err) {
      alert(err.message || 'Error al cargar semanas');
      publishModal?.close();
    }
  });

  document.getElementById('publish-cancel')?.addEventListener('click', () => publishModal?.close());
  document.getElementById('publish-back')?.addEventListener('click', () => showPublishStep('select'));
  document.getElementById('publish-prev-month')?.addEventListener('click', async (e) => {
    publishMonthAnchor = e.currentTarget.dataset.month || publishMonthAnchor;
    await loadPublishWeeks();
  });
  document.getElementById('publish-next-month')?.addEventListener('click', async (e) => {
    publishMonthAnchor = e.currentTarget.dataset.month || publishMonthAnchor;
    await loadPublishWeeks();
  });
  document.getElementById('publish-select-all')?.addEventListener('click', () => {
    document.querySelectorAll('.publish-week-cb:not(:disabled)').forEach((cb) => { cb.checked = true; });
    updatePublishCount();
  });
  document.getElementById('publish-deselect-all')?.addEventListener('click', () => {
    document.querySelectorAll('.publish-week-cb').forEach((cb) => { cb.checked = false; });
    updatePublishCount();
  });

  document.getElementById('publish-review-btn')?.addEventListener('click', async () => {
    const selected = selectedPublishWeeks();
    if (!selected.length) {
      alert('Selecciona al menos una semana publicable.');
      return;
    }
    const res = await fetch(publishReviewUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: jsonHeaders(),
      body: JSON.stringify({
        store_id: Number(storeId),
        weeks: selected.map((s) => s.week),
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      alert(data.message || Object.values(data.errors || {}).flat().join(' ') || 'No se pudo revisar');
      return;
    }
    publishReviewData = data.review;
    const weeks = publishReviewData.weeks || [];
    const weekCount = weeks.length;
    document.getElementById('publish-review-summary').innerHTML =
      '<p class="font-semibold">Confirmar publicación</p>' +
      '<p class="text-sm">Establecimiento: <span class="font-medium">' + escapeHtml(publishReviewData.store_name || '') + '</span></p>' +
      '<p class="text-sm">' + weekCount + (weekCount === 1 ? ' semana se publicará' : ' semanas se publicarán') + ':</p>' +
      '<ul class="text-xs space-y-1 list-disc pl-4">' +
      weeks.map((w) =>
        '<li>' + escapeHtml(w.label) +
        ' <span class="text-slate-500">(' + escapeHtml(w.status_label || '') + ')</span></li>'
      ).join('') +
      '</ul>';

    const comps = publishReviewData.compensations || [];
    const compBox = document.getElementById('publish-review-compensations');
    if (compBox) {
      if (!comps.length) {
        compBox.classList.add('hidden');
        compBox.innerHTML = '';
      } else {
        compBox.classList.remove('hidden');
        const fmtH = (sec) => {
          const h = (Number(sec) || 0) / 3600;
          return (Math.round(h * 100) / 100).toString().replace(/\.0+$/, '').replace(/(\.\d)0$/, '$1');
        };
        compBox.innerHTML =
          '<div class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 space-y-2">' +
          '<p class="text-xs font-semibold text-slate-700 dark:text-slate-200">Compensaciones con bolsa de horas</p>' +
          '<p class="text-[11px] text-slate-500">Se reservan al publicar. No se consumen hasta confirmar el disfrute.</p>' +
          comps.map((c) => {
            const key = escapeHtml(c.key || (String(c.employee_id) + ':' + String(c.week_start)));
            const proposed = fmtH(c.proposed_seconds);
            const status = c.status || '';
            const canAccept = (c.proposed_seconds || 0) > 0 && (status === 'ready' || status === 'needs_review');
            const defaultAccept = !!c.default_accept && canAccept;
            const reasons = (c.ambiguity_reasons || []).join(' · ');
            let statusLine = 'sin compensaciones';
            if ((c.proposed_seconds || 0) > 0) {
              statusLine = proposed + ' h de bolsa propuestas para compensar';
              if (status === 'needs_review') statusLine += ' · pendiente de revisión';
            } else if (status === 'insufficient') {
              statusLine = 'déficit sin saldo suficiente';
            } else if (status === 'blocked') {
              statusLine = 'no aplicable automáticamente';
            }
            return (
              '<div class="flex flex-wrap items-start gap-2 border-t border-slate-100 dark:border-slate-700 pt-2 first:border-0 first:pt-0">' +
              '<div class="flex-1 min-w-[12rem]">' +
              '<div class="text-sm font-medium text-slate-800 dark:text-slate-100">' + escapeHtml(c.employee_name || '') + '</div>' +
              '<div class="text-[11px] text-slate-500">' + escapeHtml(c.week_start || '') + ' · ' + escapeHtml(statusLine) + '</div>' +
              (reasons ? '<div class="text-[10px] text-amber-700 dark:text-amber-300 mt-0.5">' + escapeHtml(reasons) + '</div>' : '') +
              '</div>' +
              (canAccept
                ? '<label class="inline-flex items-center gap-1 text-[11px] font-semibold text-[#1F8F84]">' +
                  '<input type="checkbox" class="publish-comp-cb rounded border-slate-300" data-comp-key="' + key + '" ' +
                  (defaultAccept ? 'checked' : '') + '> Aceptar</label>'
                : '<span class="text-[11px] text-slate-400">—</span>') +
              '</div>'
            );
          }).join('') +
          '</div>';
      }
    }

    const errBox = document.getElementById('publish-review-errors');
    const blocking = publishReviewData.blocking_errors || [];
    if (blocking.length) {
      errBox.classList.remove('hidden');
      errBox.innerHTML = blocking.map((e) => '<div>' + escapeHtml(e) + '</div>').join('');
      document.getElementById('publish-confirm-btn')?.setAttribute('disabled', 'disabled');
    } else {
      errBox.classList.add('hidden');
      document.getElementById('publish-confirm-btn')?.removeAttribute('disabled');
    }

    showPublishStep('review');
  });

  function collectCompensationDecisions() {
    const decisions = {};
    const comps = (publishReviewData && publishReviewData.compensations) || [];
    comps.forEach((c) => {
      const key = c.key || (String(c.employee_id) + ':' + String(c.week_start));
      const canAccept = (c.proposed_seconds || 0) > 0 && (c.status === 'ready' || c.status === 'needs_review');
      if (!canAccept) {
        decisions[key] = 'discard';
        return;
      }
      const cb = document.querySelector('.publish-comp-cb[data-comp-key="' + key + '"]');
      decisions[key] = cb && cb.checked ? 'accept' : 'discard';
    });
    return decisions;
  }

  document.getElementById('publish-confirm-btn')?.addEventListener('click', async () => {
    const selected = selectedPublishWeeks();
    if (!selected.length || !publishReviewData) return;
    if ((publishReviewData.blocking_errors || []).length) return;
    const fingerprints = {};
    (publishReviewData.weeks || []).forEach((w) => {
      if (w.fingerprint) fingerprints[w.week_start] = w.fingerprint;
    });
    const btn = document.getElementById('publish-confirm-btn');
    if (btn) { btn.disabled = true; btn.textContent = 'Publicando…'; }
    try {
      const res = await trackedFetch(publishBatchUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: jsonHeaders(),
        body: JSON.stringify({
          store_id: Number(storeId),
          weeks: selected.map((s) => s.week),
          fingerprints,
          batch_id: publishBatchId,
          compensation_decisions: collectCompensationDecisions(),
        }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        alert(data.message || Object.values(data.errors || {}).flat().join(' ') || 'No se pudo publicar');
        return;
      }
      publishModal?.close();
      refreshCalendarPage();
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = 'Confirmar publicación'; }
    }
  });

  setTab('shift');
  restorePersistedFocus();
})();

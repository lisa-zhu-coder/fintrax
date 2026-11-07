/**
 * Fintrax Workforce · Validación de jornadas (4.3.8)
 * Clic en Planificado/Fichado → propone Validado (sin persistir solo).
 */
(function () {
  const app = document.getElementById('validation-app');
  if (!app) return;

  const csrf = app.dataset.csrf;
  const storeId = Number(app.dataset.storeId);
  const canPropose = app.dataset.canPropose === '1';
  const canReconcile = app.dataset.canReconcile === '1';

  function headers() {
    return {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrf,
      'X-Requested-With': 'XMLHttpRequest',
    };
  }

  function rowState(tr) {
    if (!tr._proposal) {
      const data = JSON.parse(tr.dataset.row || '{}');
      tr._proposal = {
        data,
        intervals: Array.isArray(data.proposal?.intervals) ? [...data.proposal.intervals] : [],
        breaks: Array.isArray(data.proposal?.breaks) ? [...data.proposal.breaks] : [],
      };
    }
    return tr._proposal;
  }

  function renderProposal(tr) {
    const state = rowState(tr);
    const label = tr.querySelector('[data-proposal-label]');
    if (!label) return;
    if (!state.intervals.length) {
      label.textContent = '—';
      return;
    }
    label.innerHTML = state.intervals
      .map((i) => {
        const start = (i.start || i.starts_at || '').slice(11, 16);
        const end = (i.end || i.ends_at || '').slice(11, 16);
        const src = i.source || 'manual';
        return `<span class="source-${src}">${start}–${end}</span>`;
      })
      .join(' · ');
  }

  function ensureInterval(state) {
    if (!state.intervals.length) {
      state.intervals.push({ start: null, end: null, source: 'manual' });
    }
    return state.intervals[0];
  }

  document.querySelectorAll('.validation-row').forEach((tr) => {
    renderProposal(tr);

    tr.querySelectorAll('.time-chip').forEach((btn) => {
      btn.addEventListener('click', () => {
        if (!canPropose) return;
        const state = rowState(tr);
        const interval = ensureInterval(state);
        const role = btn.dataset.role;
        const value = btn.dataset.value;
        const source = btn.dataset.source || 'manual';
        if (role === 'start') {
          interval.start = value;
          interval.source_start = source;
        } else {
          interval.end = value;
          interval.source_end = source;
        }
        // source agregado: si ambos iguales, ese; si no, mixed → manual etiqueta por tramo
        interval.source =
          interval.source_start && interval.source_end && interval.source_start === interval.source_end
            ? interval.source_start
            : interval.source_start && !interval.source_end
              ? interval.source_start
              : interval.source_end && !interval.source_start
                ? interval.source_end
                : 'manual';
        renderProposal(tr);
      });
    });

    tr.querySelector('.btn-save-proposal')?.addEventListener('click', async () => {
      const state = rowState(tr);
      const body = {
        store_id: storeId,
        employee_id: state.data.employee_id,
        work_date: state.data.work_date,
        workday_id: state.data.workday_id,
        proposal_intervals: state.intervals.filter((i) => i.start && i.end),
        proposal_breaks: state.breaks,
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
        body.confirmed_schedule_shift_ids = pick.split(',').map((x) => Number(x.trim())).filter(Boolean);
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
      location.reload();
    });

    tr.querySelector('.btn-confirm-correction')?.addEventListener('click', async () => {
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
        proposal_breaks: state.breaks,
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
      location.reload();
    });

    tr.querySelector('.btn-reconcile')?.addEventListener('click', async (e) => {
      const btn = e.currentTarget;
      const id = btn.dataset.id;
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
      location.reload();
    });

    tr.querySelector('.btn-reopen')?.addEventListener('click', async (e) => {
      const id = e.currentTarget.dataset.id;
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
      location.reload();
    });
  });

  document.querySelectorAll('.day-select-all').forEach((box) => {
    box.addEventListener('change', () => {
      const section = box.closest('section');
      section.querySelectorAll('.row-check:not(:disabled)').forEach((c) => {
        c.checked = box.checked;
      });
    });
  });

  document.getElementById('btn-bulk-reconcile')?.addEventListener('click', async () => {
    if (!canReconcile) return;
    const ids = [...document.querySelectorAll('.row-check:checked')]
      .map((c) => Number(c.value))
      .filter(Boolean);
    if (!ids.length) {
      alert('Selecciona jornadas elegibles (checkbox activo).');
      return;
    }
    const previewRes = await fetch(app.dataset.bulkPreviewUrl, {
      method: 'POST',
      headers: headers(),
      body: JSON.stringify({ validation_ids: ids }),
    });
    const preview = await previewRes.json();
    const msg =
      'Elegibles: ' +
      (preview.eligible || []).length +
      '\nExcluidas:\n' +
      (preview.excluded || []).map((e) => '#' + e.id + ' — ' + e.reason).join('\n');
    if (!confirm(msg + '\n\n¿Conciliar las elegibles?')) return;
    if (!(preview.eligible || []).length) return;
    const res = await fetch(app.dataset.bulkReconcileUrl, {
      method: 'POST',
      headers: headers(),
      body: JSON.stringify({ validation_ids: preview.eligible }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      alert('Error en conciliación masiva');
      return;
    }
    alert(
      'Conciliadas: ' +
        (data.reconciled || []).length +
        '\nExcluidas: ' +
        (data.excluded || []).length
    );
    location.reload();
  });
})();

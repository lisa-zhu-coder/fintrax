@php
    $exportEmployees = $exportEmployees ?? $employees ?? collect();
    $exportStoreId = $exportStoreId ?? ($store->id ?? null);
    $exportFrom = $exportFrom ?? ($weekStart->toDateString() ?? now()->toDateString());
    $exportTo = $exportTo ?? ($weekEnd->toDateString() ?? now()->toDateString());
@endphp
<dialog id="tc-export-modal" class="rounded-2xl p-0 shadow-2xl backdrop:bg-slate-900/45 w-[min(26rem,94vw)] bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
    <form method="POST" action="{{ route('workforce.time-control.export') }}" class="p-5 space-y-4" id="tc-export-form">
        @csrf
        <input type="hidden" name="store_id" value="{{ $exportStoreId }}">
        <input type="hidden" name="date_from" id="tc-export-from" value="{{ $exportFrom }}">
        <input type="hidden" name="date_to" id="tc-export-to" value="{{ $exportTo }}">

        <div class="flex items-center justify-between">
            <h3 class="text-lg font-bold">Descargar fichajes</h3>
            <button type="button" class="text-slate-400 hover:text-slate-700 text-xl leading-none" data-close-export aria-label="Cerrar">×</button>
        </div>

        <div class="relative" data-export-emp-wrap>
            <p class="text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Seleccionar empleados</p>
            <button type="button" id="tc-export-emp-trigger" class="w-full flex items-center justify-between gap-2 rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2.5 text-sm text-left" aria-haspopup="listbox" aria-expanded="false">
                <span id="tc-export-emp-summary" class="truncate text-slate-500">Ej.: Todos los empleados</span>
                <svg class="h-4 w-4 shrink-0 text-slate-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M5 8l5 5 5-5"/></svg>
            </button>
            <div id="tc-export-emp-panel" class="absolute z-30 mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800 shadow-xl overflow-hidden hidden" role="listbox">
                <div class="relative border-b border-slate-100 dark:border-slate-700">
                    <input type="search" id="tc-export-search" placeholder="Buscar un empleado" class="w-full border-0 bg-transparent px-3 py-2.5 text-sm focus:ring-0" aria-label="Buscar empleado">
                </div>
                <label class="flex items-start gap-2.5 px-3 py-2.5 border-b border-slate-100 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700/40 cursor-pointer">
                    <input type="checkbox" id="tc-export-select-all-box" class="mt-0.5 rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]">
                    <span>
                        <span class="block text-sm font-semibold">Seleccionar todo</span>
                        <span class="block text-[11px] text-slate-500" id="tc-export-count">0 empleados seleccionados</span>
                    </span>
                </label>
                <div id="tc-export-list" class="max-h-48 overflow-y-auto">
                    @foreach($exportEmployees as $emp)
                        <label class="flex items-center gap-2.5 px-3 py-2 text-sm hover:bg-slate-50 dark:hover:bg-slate-700/40 tc-export-emp cursor-pointer" data-name="{{ mb_strtolower($emp->full_name) }}">
                            <input type="checkbox" name="employee_ids[]" value="{{ $emp->id }}" class="tc-export-check rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]">
                            <span class="truncate">{{ $emp->full_name }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="relative" data-export-period-wrap>
            <p class="text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Seleccionar período</p>
            <button type="button" id="tc-export-period-trigger" class="w-full flex items-center justify-between gap-2 rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2.5 text-sm text-left" aria-haspopup="dialog" aria-expanded="false">
                <span id="tc-export-period-summary" class="truncate text-slate-500">Selecciona un período</span>
                <svg class="h-4 w-4 shrink-0 text-slate-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6 2a1 1 0 00-1 1v1H4a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V6a2 2 0 00-2-2h-1V3a1 1 0 10-2 0v1H7V3a1 1 0 00-1-1z"/></svg>
            </button>
            <div id="tc-export-period-panel" class="absolute z-30 mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800 shadow-xl p-3 hidden">
                <div class="flex flex-wrap gap-1.5 mb-2">
                    <button type="button" class="tc-period-btn rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ring-slate-200 dark:ring-slate-600" data-period="this_week">Esta semana</button>
                    <button type="button" class="tc-period-btn rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ring-slate-200 dark:ring-slate-600" data-period="this_month">Este mes</button>
                    <button type="button" class="tc-period-btn rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ring-slate-200 dark:ring-slate-600" data-period="prev_month">Mes anterior</button>
                    <button type="button" class="tc-period-btn rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ring-slate-200 dark:ring-slate-600" data-period="custom">Personalizado</button>
                </div>
                <div id="tc-export-cal" class="tc-cal-pop is-open" style="position:static;width:100%;box-shadow:none;border:0;padding:0;display:block"></div>
                <p class="mt-2 text-[11px] text-slate-500" id="tc-export-period-hint">Elige fecha inicial y después fecha final.</p>
            </div>
        </div>

        <div class="flex items-center gap-4 text-xs">
            <label class="inline-flex items-center gap-1.5 font-semibold"><input type="radio" name="format" value="pdf" checked class="text-[#25AD9F] focus:ring-[#25AD9F]"> PDF</label>
            <label class="inline-flex items-center gap-1.5 font-semibold"><input type="radio" name="format" value="csv" class="text-[#25AD9F] focus:ring-[#25AD9F]"> CSV</label>
        </div>

        <div class="flex justify-end gap-2 pt-1">
            <button type="button" data-close-export class="rounded-full px-4 py-2 text-sm font-bold ring-1 ring-slate-300 dark:ring-slate-500">Cancelar</button>
            <button type="submit" id="tc-export-submit" disabled class="rounded-full px-4 py-2 text-sm font-bold text-white bg-[#25AD9F] disabled:bg-slate-300 disabled:cursor-not-allowed">Descargar</button>
        </div>
    </form>
</dialog>
<script>
(() => {
  const modal = document.getElementById('tc-export-modal');
  if (!modal) return;
  const from = document.getElementById('tc-export-from');
  const to = document.getElementById('tc-export-to');
  const submit = document.getElementById('tc-export-submit');
  const countEl = document.getElementById('tc-export-count');
  const selectAll = document.getElementById('tc-export-select-all-box');
  const empTrigger = document.getElementById('tc-export-emp-trigger');
  const empPanel = document.getElementById('tc-export-emp-panel');
  const empSummary = document.getElementById('tc-export-emp-summary');
  const periodTrigger = document.getElementById('tc-export-period-trigger');
  const periodPanel = document.getElementById('tc-export-period-panel');
  const periodSummary = document.getElementById('tc-export-period-summary');
  const calRoot = document.getElementById('tc-export-cal');
  const hint = document.getElementById('tc-export-period-hint');

  const DOW = ['Lu','Ma','Mi','Ju','Vi','Sá','Do'];
  const MONTHS = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];
  let viewMonth = new Date();
  let picking = 'start';

  const fmt = (d) => {
    const y = d.getFullYear(), m = String(d.getMonth()+1).padStart(2,'0'), day = String(d.getDate()).padStart(2,'0');
    return `${y}-${m}-${day}`;
  };
  const parseYmd = (s) => { const [y,m,d] = (s||'').split('-').map(Number); return new Date(y,(m||1)-1,d||1); };
  const es = (s) => (s||'').split('-').reverse().join('/');
  const mondayOf = (d) => { const x = new Date(d.getFullYear(), d.getMonth(), d.getDate()); const day=(x.getDay()+6)%7; x.setDate(x.getDate()-day); return x; };
  const isoWeek = (d) => {
    const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
    const dayNum = t.getUTCDay() || 7; t.setUTCDate(t.getUTCDate() + 4 - dayNum);
    const ys = new Date(Date.UTC(t.getUTCFullYear(),0,1));
    return Math.ceil((((t - ys) / 86400000) + 1) / 7);
  };

  function updateEmpSummary() {
    const checked = [...document.querySelectorAll('.tc-export-check:checked')];
    const n = checked.length;
    if (countEl) countEl.textContent = n + ' empleado' + (n===1?'':'s') + ' seleccionado' + (n===1?'':'s');
    if (selectAll) {
      const visible = [...document.querySelectorAll('.tc-export-emp:not(.hidden) .tc-export-check')];
      selectAll.checked = visible.length > 0 && visible.every((c) => c.checked);
      selectAll.indeterminate = visible.some((c) => c.checked) && !selectAll.checked;
    }
    if (empSummary) {
      if (n === 0) empSummary.textContent = 'Ej.: Todos los empleados';
      else if (n === 1) empSummary.textContent = checked[0].closest('label')?.querySelector('span')?.textContent?.trim() || '1 empleado';
      else empSummary.textContent = n + ' empleados seleccionados';
      empSummary.classList.toggle('text-slate-500', n === 0);
    }
    refreshSubmit();
  }

  function refreshSubmit() {
    const n = document.querySelectorAll('.tc-export-check:checked').length;
    const okDates = from?.value && to?.value && from.value <= to.value;
    if (submit) submit.disabled = !(n > 0 && okDates);
    if (periodSummary && from?.value && to?.value) {
      periodSummary.textContent = es(from.value) + ' – ' + es(to.value);
      periodSummary.classList.remove('text-slate-500');
    }
  }

  function renderCal() {
    if (!calRoot) return;
    const y = viewMonth.getFullYear(), m = viewMonth.getMonth();
    const first = new Date(y, m, 1);
    const startGrid = mondayOf(first);
    const a = from?.value ? parseYmd(from.value) : null;
    const b = to?.value ? parseYmd(to.value) : null;
    let html = `<div class="tc-cal-nav"><button type="button" class="tc-icon-btn" data-ex-prev>←</button><strong>${MONTHS[m]} ${y}</strong><button type="button" class="tc-icon-btn" data-ex-next>→</button></div>`;
    html += '<div class="tc-cal-grid"><span class="hd"></span>';
    DOW.forEach((d) => html += `<span class="hd">${d}</span>`);
    for (let i = 0; i < 42; i++) {
      const day = new Date(startGrid); day.setDate(startGrid.getDate() + i);
      if (i % 7 === 0) html += `<span class="tc-cal-week">S${isoWeek(day)}</span>`;
      const key = fmt(day);
      const inMonth = day.getMonth() === m;
      const isStart = a && key === fmt(a);
      const isEnd = b && key === fmt(b);
      const inRange = a && b && day >= a && day <= b;
      const cls = ['tc-cal-day', inMonth?'':'is-muted', inRange?'is-range':'', isStart?'is-range-start':'', isEnd?'is-range-end':''].filter(Boolean).join(' ');
      html += `<button type="button" class="${cls}" data-ex-day="${key}">${day.getDate()}</button>`;
    }
    html += '</div>';
    calRoot.innerHTML = html;
  }

  function openEmp(open) {
    empPanel?.classList.toggle('hidden', !open);
    empTrigger?.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) { periodPanel?.classList.add('hidden'); periodTrigger?.setAttribute('aria-expanded','false'); }
  }
  function openPeriod(open) {
    periodPanel?.classList.toggle('hidden', !open);
    periodTrigger?.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) {
      openEmp(false);
      // Si ya hay rango completo, permitir reajustar empezando por inicio;
      // si solo hay inicio, seguir esperando el fin.
      if (from?.value && !to?.value) {
        picking = 'end';
        if (hint) hint.textContent = 'Ahora elige la fecha final.';
      } else {
        picking = 'start';
        if (hint) hint.textContent = 'Elige fecha inicial y después fecha final.';
      }
      if (from?.value) viewMonth = parseYmd(from.value);
      renderCal();
    }
  }

  document.querySelectorAll('[data-open-export]').forEach((btn) => btn.addEventListener('click', () => { modal.showModal(); updateEmpSummary(); refreshSubmit(); }));
  modal.querySelectorAll('[data-close-export]').forEach((btn) => btn.addEventListener('click', () => modal.close()));
  modal.addEventListener('click', (e) => { if (e.target === modal) modal.close(); });

  empTrigger?.addEventListener('click', (e) => { e.stopPropagation(); openEmp(empPanel?.classList.contains('hidden')); });
  periodTrigger?.addEventListener('click', (e) => { e.stopPropagation(); openPeriod(periodPanel?.classList.contains('hidden')); });
  // Evitar que el clic del calendario se propague al document (tras re-render el target queda desconectado).
  document.querySelector('[data-export-period-wrap]')?.addEventListener('click', (e) => e.stopPropagation());
  document.querySelector('[data-export-emp-wrap]')?.addEventListener('click', (e) => e.stopPropagation());

  document.getElementById('tc-export-search')?.addEventListener('input', (e) => {
    const q = (e.target.value || '').toLowerCase().trim();
    document.querySelectorAll('.tc-export-emp').forEach((row) => {
      row.classList.toggle('hidden', q !== '' && !(row.getAttribute('data-name') || '').includes(q));
    });
    updateEmpSummary();
  });

  selectAll?.addEventListener('change', () => {
    document.querySelectorAll('.tc-export-emp:not(.hidden) .tc-export-check').forEach((c) => { c.checked = selectAll.checked; });
    updateEmpSummary();
  });
  document.querySelectorAll('.tc-export-check').forEach((c) => c.addEventListener('change', updateEmpSummary));

  calRoot?.addEventListener('click', (e) => {
    const t = e.target.closest('[data-ex-prev],[data-ex-next],[data-ex-day]');
    if (!t) return;
    e.preventDefault();
    e.stopPropagation();
    if (t.hasAttribute('data-ex-prev')) { viewMonth = new Date(viewMonth.getFullYear(), viewMonth.getMonth()-1, 1); renderCal(); return; }
    if (t.hasAttribute('data-ex-next')) { viewMonth = new Date(viewMonth.getFullYear(), viewMonth.getMonth()+1, 1); renderCal(); return; }
    const day = t.getAttribute('data-ex-day');
    if (!day) return;
    // Flujo Skello: primer clic = inicio, segundo = fin; el panel permanece abierto.
    if (picking === 'start' || !from.value || (to.value && from.value)) {
      from.value = day; to.value = ''; picking = 'end';
      if (hint) hint.textContent = 'Ahora elige la fecha final.';
    } else {
      if (day < from.value) { to.value = from.value; from.value = day; }
      else { to.value = day; }
      picking = 'start';
      if (hint) hint.textContent = 'Periodo listo. Puedes ajustar o descargar.';
    }
    renderCal(); refreshSubmit();
  });

  document.querySelectorAll('.tc-period-btn').forEach((btn) => {
    btn.addEventListener('click', (e) => {
      e.stopPropagation();
      const now = new Date();
      let start, end;
      if (btn.dataset.period === 'this_week') { start = mondayOf(now); end = new Date(start); end.setDate(start.getDate()+6); }
      else if (btn.dataset.period === 'this_month') { start = new Date(now.getFullYear(), now.getMonth(), 1); end = new Date(now.getFullYear(), now.getMonth()+1, 0); }
      else if (btn.dataset.period === 'prev_month') { start = new Date(now.getFullYear(), now.getMonth()-1, 1); end = new Date(now.getFullYear(), now.getMonth(), 0); }
      else { picking = 'start'; to.value = ''; if (hint) hint.textContent = 'Elige fecha inicial y después fecha final.'; renderCal(); refreshSubmit(); return; }
      from.value = fmt(start); to.value = fmt(end); picking = 'start'; viewMonth = start; renderCal(); refreshSubmit();
    });
  });

  document.addEventListener('click', (e) => {
    if (!modal.open) return;
    if (!e.target.closest('[data-export-emp-wrap]')) openEmp(false);
    // No cerrar mientras se espera la fecha final (inicio ya elegido).
    if (picking === 'end' && from?.value && !to?.value) return;
    if (!e.target.closest('[data-export-period-wrap]')) openPeriod(false);
  });
  modal.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { openEmp(false); openPeriod(false); }
  });

  document.getElementById('tc-export-form')?.addEventListener('submit', (e) => {
    if (document.querySelectorAll('.tc-export-check:checked').length === 0) { e.preventDefault(); alert('Selecciona al menos un empleado.'); return; }
    if (!from.value || !to.value || from.value > to.value) { e.preventDefault(); alert('Selecciona un período válido.'); }
  });

  updateEmpSummary();
  refreshSubmit();
})();
</script>

@php
    /** @var \Carbon\CarbonImmutable $weekStart */
    /** @var \Carbon\CarbonImmutable $weekEnd */
    $pickerId = $pickerId ?? 'tc-week-'.uniqid();
    $weekParam = $weekParam ?? 'week';
    $baseUrl = $baseUrl ?? url()->current();
    $keepParams = $keepParams ?? [];
    $label = $weekStart->locale('es')->isoFormat('D MMM').' – '.$weekEnd->locale('es')->isoFormat('D MMM YYYY');
    $weekNumber = $weekNumber ?? (int) $weekStart->isoWeek();
@endphp
<div class="tc-week-wrap" data-week-picker id="{{ $pickerId }}"
     data-week-start="{{ $weekStart->toDateString() }}"
     data-base-url="{{ $baseUrl }}"
     data-week-param="{{ $weekParam }}"
     data-keep='@json($keepParams)'>
    <a href="{{ $baseUrl }}?{{ http_build_query(array_filter(array_merge($keepParams, [$weekParam => $weekStart->subWeek()->toDateString()]))) }}"
       class="tc-icon-btn" title="Semana anterior" aria-label="Semana anterior">←</a>
    <button type="button" class="tc-week-trigger" data-week-trigger aria-haspopup="dialog" aria-expanded="false" aria-controls="{{ $pickerId }}-cal">
        <span data-week-label>{{ $label }}</span>
        <span class="rounded-md bg-slate-100 dark:bg-slate-700 px-2 py-0.5 text-[11px] font-bold">Semana {{ $weekNumber }}</span>
        <svg class="h-3.5 w-3.5 opacity-60" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6 8l4 4 4-4"/></svg>
    </button>
    <a href="{{ $baseUrl }}?{{ http_build_query(array_filter(array_merge($keepParams, [$weekParam => $weekStart->addWeek()->toDateString()]))) }}"
       class="tc-icon-btn" title="Semana siguiente" aria-label="Semana siguiente">→</a>
    <div class="tc-cal-pop" id="{{ $pickerId }}-cal" data-week-calendar role="dialog" aria-label="Seleccionar semana" hidden></div>
</div>
@once
@push('scripts')
<script>
(() => {
  const DOW = ['Lu','Ma','Mi','Ju','Vi','Sá','Do'];
  const MONTHS = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];

  function parseYmd(s) {
    const [y,m,d] = (s || '').split('-').map(Number);
    return new Date(y, (m||1)-1, d||1);
  }
  function fmt(d) {
    const y = d.getFullYear();
    const m = String(d.getMonth()+1).padStart(2,'0');
    const day = String(d.getDate()).padStart(2,'0');
    return `${y}-${m}-${day}`;
  }
  function mondayOf(d) {
    const x = new Date(d.getFullYear(), d.getMonth(), d.getDate());
    const day = (x.getDay() + 6) % 7;
    x.setDate(x.getDate() - day);
    return x;
  }
  function isoWeek(d) {
    const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
    const dayNum = t.getUTCDay() || 7;
    t.setUTCDate(t.getUTCDate() + 4 - dayNum);
    const yearStart = new Date(Date.UTC(t.getUTCFullYear(),0,1));
    return Math.ceil((((t - yearStart) / 86400000) + 1) / 7);
  }
  function buildUrl(base, weekParam, weekStart, keep) {
    const u = new URL(base, window.location.origin);
    Object.entries(keep || {}).forEach(([k,v]) => {
      if (v === null || v === undefined || v === '') u.searchParams.delete(k);
      else u.searchParams.set(k, v);
    });
    u.searchParams.set(weekParam, weekStart);
    return u.pathname + u.search;
  }

  function renderCalendar(root, viewMonth) {
    const weekStart = parseYmd(root.dataset.weekStart);
    const mon = mondayOf(weekStart);
    const sun = new Date(mon); sun.setDate(mon.getDate()+6);
    const cal = root.querySelector('[data-week-calendar]');
    if (!cal) return;
    const y = viewMonth.getFullYear();
    const m = viewMonth.getMonth();
    const first = new Date(y, m, 1);
    const startGrid = mondayOf(first);
    let html = `<div class="tc-cal-nav">
      <button type="button" class="tc-icon-btn" data-cal-prev aria-label="Mes anterior">←</button>
      <strong>${MONTHS[m]} ${y}</strong>
      <button type="button" class="tc-icon-btn" data-cal-next aria-label="Mes siguiente">→</button>
    </div><div class="tc-cal-grid"><span class="hd"></span>`;
    DOW.forEach(d => { html += `<span class="hd">${d}</span>`; });
    for (let i = 0; i < 42; i++) {
      const day = new Date(startGrid); day.setDate(startGrid.getDate() + i);
      if (i % 7 === 0) {
        html += `<span class="tc-cal-week">S${isoWeek(day)}</span>`;
      }
      const inMonth = day.getMonth() === m;
      const inWeek = day >= mon && day <= sun;
      const isSel = fmt(day) === fmt(weekStart) || (inWeek && day.getDay() === 1);
      const cls = ['tc-cal-day',
        inMonth ? '' : 'is-muted',
        inWeek ? 'is-in-week' : '',
        fmt(day) === fmt(mon) ? 'is-selected' : '',
      ].filter(Boolean).join(' ');
      html += `<button type="button" class="${cls}" data-cal-day="${fmt(day)}">${day.getDate()}</button>`;
    }
    html += '</div>';
    cal.innerHTML = html;
    cal.dataset.viewMonth = `${y}-${m}`;
  }

  function openPicker(root) {
    const cal = root.querySelector('[data-week-calendar]');
    const trigger = root.querySelector('[data-week-trigger]');
    if (!cal) return;
    cal.hidden = false;
    cal.classList.add('is-open');
    trigger?.setAttribute('aria-expanded', 'true');
    const ws = parseYmd(root.dataset.weekStart);
    renderCalendar(root, new Date(ws.getFullYear(), ws.getMonth(), 1));
  }
  function closePicker(root) {
    const cal = root.querySelector('[data-week-calendar]');
    const trigger = root.querySelector('[data-week-trigger]');
    if (!cal) return;
    cal.hidden = true;
    cal.classList.remove('is-open');
    trigger?.setAttribute('aria-expanded', 'false');
  }

  document.querySelectorAll('[data-week-picker]').forEach((root) => {
    let keep = {};
    try { keep = JSON.parse(root.dataset.keep || '{}'); } catch (_) {}
    root.querySelector('[data-week-trigger]')?.addEventListener('click', (e) => {
      e.stopPropagation();
      const cal = root.querySelector('[data-week-calendar]');
      if (cal?.classList.contains('is-open')) closePicker(root); else openPicker(root);
    });
    root.addEventListener('click', (e) => {
      const t = e.target.closest('[data-cal-prev],[data-cal-next],[data-cal-day]');
      if (!t) return;
      e.preventDefault();
      e.stopPropagation();
      const cal = root.querySelector('[data-week-calendar]');
      const [vy, vm] = (cal?.dataset.viewMonth || '0-0').split('-').map(Number);
      if (t.hasAttribute('data-cal-prev')) {
        renderCalendar(root, new Date(vy, vm - 1, 1));
        return;
      }
      if (t.hasAttribute('data-cal-next')) {
        renderCalendar(root, new Date(vy, vm + 1, 1));
        return;
      }
      const day = t.getAttribute('data-cal-day');
      if (!day) return;
      const weekStart = fmt(mondayOf(parseYmd(day)));
      window.location.href = buildUrl(root.dataset.baseUrl, root.dataset.weekParam || 'week', weekStart, keep);
    });
  });

  document.addEventListener('click', (e) => {
    document.querySelectorAll('[data-week-picker]').forEach((root) => {
      if (!root.contains(e.target)) closePicker(root);
    });
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      document.querySelectorAll('[data-week-picker]').forEach(closePicker);
    }
  });
})();
</script>
@endpush
@endonce

@extends('layouts.app')

@section('title', 'Ajustes · Puestos de planificación')

@section('content')
@php
    $storesPayload = $stores->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values();
    $roleRowGrid = 'role-row role-form grid gap-2 items-center px-3 py-2';
@endphp
<div class="space-y-4" id="schedule-roles-page"
     data-presets='@json($presetColors)'
     data-stores='@json($storesPayload)'
     data-store-count="{{ (int) $storeCount }}"
     data-store-url="{{ route('workforce.schedule-roles.store') }}"
     data-csrf="{{ csrf_token() }}">
<style>
  .wf-roles-head, .wf-roles-row { grid-template-columns: 2.75rem minmax(11rem, 1.5fr) 5.5rem minmax(10rem, 1fr) 11rem; }
  .color-preset[aria-pressed="true"] {
    box-shadow: 0 0 0 2px #fff, 0 0 0 4px #224D5F;
  }
  html.dark .color-preset[aria-pressed="true"] {
    box-shadow: 0 0 0 2px #1e293b, 0 0 0 4px #e2e8f0;
  }
</style>
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        @include('partials.settings-section-tabs', ['group' => 'hr'])
        <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Puestos de planificación</h1>
        <p class="text-sm text-slate-500 dark:text-slate-400">
            Independientes del puesto contractual. Color y descanso son sugerencias al planificar turnos.
        </p>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">{{ session('status') }}</div>
    @endif
    @if(session('error'))
        <div class="rounded-xl bg-amber-50 dark:bg-amber-900/30 px-4 py-3 text-sm text-amber-900 dark:text-amber-100">
            {{ session('error') }}
            @if(session('archive_confirm_id'))
                <form method="POST" action="{{ route('workforce.schedule-roles.destroy', session('archive_confirm_id')) }}" class="mt-2 inline-flex flex-wrap items-center gap-2">
                    @csrf @method('DELETE')
                    <input type="hidden" name="confirmed" value="1">
                    <span class="text-xs">«{{ session('archive_confirm_name') }}» aparece en {{ session('archive_confirm_shifts') }} turno(s).</span>
                    <button class="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white">Confirmar archivado</button>
                </form>
            @endif
        </div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
            <ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="overflow-x-auto">
            <div class="min-w-[48rem]">
                <div class="wf-roles-head grid gap-2 border-b border-slate-100 bg-slate-50 px-3 py-2.5 text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:border-slate-700 dark:bg-slate-900/50 dark:text-slate-400">
                    <div>Color</div>
                    <div>Nombre del puesto</div>
                    <div>Descanso</div>
                    <div>Establecimientos</div>
                    <div class="text-right">Acciones</div>
                </div>

                <div id="roles-list" class="divide-y divide-slate-100 dark:divide-slate-700/80">
                    @forelse($roles as $role)
                        @php
                            $assigned = $role->stores->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
                            $summary = count($assigned) === 0
                                ? 'Todos los establecimientos'
                                : (count($assigned) === 1
                                    ? ($role->stores->first()->name ?? '1 establecimiento')
                                    : count($assigned).' establecimientos');
                            $archiveMsg = $role->shifts_count > 0
                                ? 'Este puesto aparece en '.$role->shifts_count.' turno(s). ¿Archivar de todos modos? Los turnos publicados no se modifican.'
                                : '¿Archivar este puesto?';
                            $originalPayload = [
                                'name' => $role->name,
                                'color' => $role->color,
                                'default_break_minutes' => (int) $role->default_break_minutes,
                                'store_ids' => $assigned,
                            ];
                        @endphp
                        <form method="POST"
                              action="{{ route('workforce.schedule-roles.update', $role) }}"
                              class="wf-roles-row {{ $roleRowGrid }} hover:bg-slate-50/80 dark:hover:bg-slate-900/30"
                              data-role-id="{{ $role->id }}"
                              data-destroy-url="{{ route('workforce.schedule-roles.destroy', $role) }}"
                              data-archive-msg="{{ $archiveMsg }}"
                              data-original="{{ e(json_encode($originalPayload)) }}">
                            @csrf
                            <input type="hidden" name="_method" value="PUT" class="role-method">
                            <input type="hidden" name="sort_order" value="{{ $role->sort_order }}">
                            <input type="hidden" name="color" class="role-color-input" value="{{ $role->color }}">
                            <input type="hidden" name="confirmed" value="1" disabled class="role-confirmed">

                            <div class="relative">
                                <button type="button" class="color-swatch h-7 w-7 rounded-full shadow-sm ring-2 ring-white ring-offset-1 ring-offset-slate-200 dark:ring-slate-800 dark:ring-offset-slate-700"
                                        style="background:{{ $role->color }}" title="{{ $role->color }}" aria-label="Elegir color"></button>
                                <div class="color-popover hidden absolute left-0 z-30 mt-2 w-56 rounded-xl bg-white p-3 shadow-lg ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-slate-600">
                                    <div class="mb-2 flex flex-wrap gap-1.5">
                                        @foreach($presetColors as $c)
                                            <button type="button" class="color-preset h-7 w-7 rounded-full ring-1 ring-black/10" style="background:{{ $c }}" data-color="{{ $c }}" title="{{ $c }}" aria-label="{{ $c }}" aria-pressed="{{ strtoupper($role->color) === strtoupper($c) ? 'true' : 'false' }}"></button>
                                        @endforeach
                                    </div>
                                    <label class="block text-[11px] font-semibold text-slate-500">Personalizado
                                        <input type="color" class="color-custom mt-1 h-8 w-full cursor-pointer rounded-lg border border-slate-200 bg-transparent dark:border-slate-600" value="{{ $role->color }}">
                                    </label>
                                    <label class="mt-2 block text-[11px] font-semibold text-slate-500">HEX
                                        <input type="text" class="color-hex mt-1 w-full rounded-lg border border-slate-200 bg-white px-2 py-1 font-mono text-xs uppercase dark:border-slate-600 dark:bg-slate-700" value="{{ $role->color }}" maxlength="7">
                                    </label>
                                </div>
                            </div>

                            <input type="text" name="name" value="{{ $role->name }}" required maxlength="120"
                                   class="role-name w-full rounded-lg border border-transparent bg-transparent px-2 py-1.5 text-sm font-medium text-slate-900 hover:border-slate-200 focus:border-[#25AD9F] focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#25AD9F]/30 dark:text-slate-100 dark:hover:border-slate-600 dark:focus:bg-slate-700">

                            <input type="number" name="default_break_minutes" min="0" max="480" value="{{ (int) $role->default_break_minutes }}"
                                   class="role-break w-full rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-sm tabular-nums dark:border-slate-600 dark:bg-slate-700"
                                   title="Sugerencia al crear un turno. No modifica turnos publicados."
                                   aria-label="Descanso predeterminado en minutos">

                            <div class="relative min-w-0">
                                <button type="button" class="stores-toggle inline-flex w-full max-w-full items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-left text-xs text-slate-700 hover:border-[#25AD9F] dark:border-slate-600 dark:bg-slate-700 dark:text-slate-200">
                                    <span class="stores-summary truncate">{{ $summary }}</span>
                                    <svg class="h-3.5 w-3.5 shrink-0 opacity-50" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                </button>
                                <div class="stores-popover hidden absolute left-0 z-30 mt-1 w-64 rounded-xl bg-white p-3 shadow-lg ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-slate-600">
                                    <p class="mb-2 text-[11px] text-slate-500">Vacío = todos los establecimientos</p>
                                    <div class="max-h-48 space-y-1.5 overflow-y-auto">
                                        @foreach($stores as $store)
                                            <label class="flex items-center gap-2 rounded-lg px-1.5 py-1 text-xs hover:bg-slate-50 dark:hover:bg-slate-700/60">
                                                <input type="checkbox" name="store_ids[]" value="{{ $store->id }}" class="role-store" @checked(in_array((int) $store->id, $assigned, true))>
                                                <span>{{ $store->name }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center justify-end gap-1.5">
                                <span class="dirty-badge hidden rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">Sin guardar</span>
                                <button type="submit" class="save-btn hidden rounded-lg bg-[#25AD9F] px-2.5 py-1.5 text-xs font-semibold text-white hover:opacity-90">Guardar</button>
                                <button type="submit" class="archive-btn rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:border-rose-300 hover:text-rose-700 dark:border-slate-600 dark:text-slate-300 dark:hover:text-rose-300">Archivar</button>
                            </div>
                        </form>
                    @empty
                        <p class="px-4 py-8 text-center text-sm text-slate-500" id="roles-empty">Todavía no hay puestos. Añade el primero.</p>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="border-t border-slate-100 px-3 py-3 dark:border-slate-700">
            <button type="button" id="add-role-btn" class="inline-flex items-center gap-2 rounded-xl border border-dashed border-slate-300 px-3 py-2 text-sm font-semibold text-[#224D5F] hover:border-[#25AD9F] hover:bg-slate-50 dark:border-slate-600 dark:text-teal-300 dark:hover:bg-slate-900/40">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>
                Añadir puesto
            </button>
        </div>
    </div>

    <p class="px-1 text-xs text-slate-500 dark:text-slate-400">
        El descanso predeterminado solo se sugiere al crear un turno nuevo. Cambiarlo aquí no altera turnos ya publicados ni el tiempo fichado.
    </p>
</div>

<script>
(function () {
  const page = document.getElementById('schedule-roles-page');
  if (!page) return;
  const presets = JSON.parse(page.dataset.presets || '[]');
  const stores = JSON.parse(page.dataset.stores || '[]');
  const storeCount = Number(page.dataset.storeCount || 0);
  const rowClass = 'wf-roles-row role-row role-form grid gap-2 items-center px-3 py-2';

  function normalizeHex(v) {
    let s = String(v || '').trim().toUpperCase();
    if (/^[0-9A-F]{6}$/.test(s)) s = '#' + s;
    return /^#[0-9A-F]{6}$/.test(s) ? s : null;
  }

  function storeSummary(ids) {
    if (!ids.length) return 'Todos los establecimientos';
    if (ids.length === 1) {
      const s = stores.find((x) => Number(x.id) === Number(ids[0]));
      return s ? s.name : '1 establecimiento';
    }
    if (storeCount > 0 && ids.length >= storeCount) return 'Todos los establecimientos';
    return ids.length + ' establecimientos';
  }

  function closePopovers() {
    page.querySelectorAll('.color-popover, .stores-popover').forEach((el) => el.classList.add('hidden'));
  }

  function markDirty(row) {
    if (!row || row.classList.contains('role-row-new')) return;
    let original;
    try { original = JSON.parse(row.dataset.original || '{}'); } catch (e) { original = {}; }
    const name = (row.querySelector('.role-name')?.value || '').trim();
    const color = normalizeHex(row.querySelector('.role-color-input')?.value) || '';
    const br = Number(row.querySelector('.role-break')?.value || 0);
    const storeIds = [...row.querySelectorAll('.role-store:checked')].map((c) => Number(c.value)).sort((a, b) => a - b);
    const origStores = (original.store_ids || []).map(Number).sort((a, b) => a - b);
    const dirty = name !== (original.name || '')
      || color !== String(original.color || '').toUpperCase()
      || br !== Number(original.default_break_minutes || 0)
      || JSON.stringify(storeIds) !== JSON.stringify(origStores);
    row.querySelector('.dirty-badge')?.classList.toggle('hidden', !dirty);
    row.querySelector('.save-btn')?.classList.toggle('hidden', !dirty);
    row.classList.toggle('bg-amber-50/50', dirty);
    row.classList.toggle('dark:bg-amber-900/15', dirty);
  }

  function setColor(row, hex) {
    const clean = normalizeHex(hex);
    if (!clean) return;
    const input = row.querySelector('.role-color-input');
    const swatch = row.querySelector('.color-swatch');
    const custom = row.querySelector('.color-custom');
    const hexInput = row.querySelector('.color-hex');
    if (input) input.value = clean;
    if (swatch) { swatch.style.background = clean; swatch.title = clean; }
    if (custom) custom.value = clean.toLowerCase();
    if (hexInput) hexInput.value = clean;
    row.querySelectorAll('.color-preset').forEach((btn) => {
      btn.setAttribute('aria-pressed', normalizeHex(btn.dataset.color) === clean ? 'true' : 'false');
    });
    markDirty(row);
  }

  function placeColorPopover(row) {
    const pop = row.querySelector('.color-popover');
    const anchor = row.querySelector('.color-swatch');
    if (!pop || !anchor) return;
    const rect = anchor.getBoundingClientRect();
    const width = 248;
    let left = rect.left;
    if (left + width > window.innerWidth - 8) left = window.innerWidth - width - 8;
    pop.style.position = 'fixed';
    pop.style.left = Math.max(8, left) + 'px';
    pop.style.top = (rect.bottom + 8) + 'px';
    pop.style.width = width + 'px';
    pop.style.margin = '0';
    pop.style.zIndex = '80';
    const bounds = pop.getBoundingClientRect();
    if (bounds.bottom > window.innerHeight - 8) {
      pop.style.top = Math.max(8, rect.top - bounds.height - 8) + 'px';
    }
  }

  function bindRow(row) {
    if (!row || row.dataset.bound === '1') return;
    row.dataset.bound = '1';
    row.querySelectorAll('.color-popover, .stores-popover').forEach((el) => {
      el.addEventListener('click', (e) => e.stopPropagation());
    });

    row.querySelector('.color-swatch')?.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      const pop = row.querySelector('.color-popover');
      const opening = pop?.classList.contains('hidden');
      closePopovers();
      if (opening) {
        pop.classList.remove('hidden');
        placeColorPopover(row);
      }
    });

    row.querySelectorAll('.color-preset').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        setColor(row, btn.dataset.color);
        closePopovers();
      });
    });
    row.querySelector('.color-custom')?.addEventListener('input', (e) => setColor(row, e.target.value));
    row.querySelector('.color-hex')?.addEventListener('change', (e) => setColor(row, e.target.value));

    row.querySelector('.stores-toggle')?.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      const pop = row.querySelector('.stores-popover');
      const opening = pop?.classList.contains('hidden');
      closePopovers();
      if (opening) pop.classList.remove('hidden');
    });

    const refreshStores = () => {
      const ids = [...row.querySelectorAll('.role-store:checked')].map((c) => Number(c.value));
      const label = row.querySelector('.stores-summary');
      if (label) label.textContent = storeSummary(ids);
      markDirty(row);
    };
    row.querySelectorAll('.role-store').forEach((c) => c.addEventListener('change', refreshStores));
    row.querySelector('.role-name')?.addEventListener('input', () => markDirty(row));
    row.querySelector('.role-break')?.addEventListener('input', () => markDirty(row));

    row.querySelector('.archive-btn')?.addEventListener('click', (e) => {
      const msg = row.dataset.archiveMsg || '¿Archivar este puesto?';
      if (!confirm(msg)) {
        e.preventDefault();
        return;
      }
      row.action = row.dataset.destroyUrl;
      const method = row.querySelector('.role-method');
      if (method) method.value = 'DELETE';
      const confirmed = row.querySelector('.role-confirmed');
      if (confirmed) confirmed.disabled = false;
    });

    row.addEventListener('submit', (e) => {
      const hex = normalizeHex(row.querySelector('.role-color-input')?.value);
      if (hex) row.querySelector('.role-color-input').value = hex;
      // Si es guardar (PUT), no enviar confirmed
      if ((row.querySelector('.role-method')?.value || 'PUT') === 'PUT') {
        const confirmed = row.querySelector('.role-confirmed');
        if (confirmed) confirmed.disabled = true;
      }
    });
  }

  page.querySelectorAll('.role-row').forEach(bindRow);
  document.addEventListener('click', () => closePopovers());
  window.addEventListener('resize', () => closePopovers());
  page.querySelector('.overflow-x-auto')?.addEventListener('scroll', () => closePopovers());
  page.querySelectorAll('.color-popover, .stores-popover').forEach((el) => {
    el.addEventListener('click', (e) => e.stopPropagation());
  });

  document.getElementById('add-role-btn')?.addEventListener('click', () => {
    if (page.querySelector('.role-row-new')) {
      page.querySelector('.role-row-new .role-name')?.focus();
      return;
    }
    document.getElementById('roles-empty')?.remove();
    const row = document.createElement('form');
    row.method = 'POST';
    row.action = page.dataset.storeUrl;
    row.className = rowClass + ' role-row-new bg-[#25AD9F]/5 dark:bg-teal-900/20';
    row.dataset.roleId = 'new';

    const presetsHtml = presets.map((c) =>
      '<button type="button" class="color-preset h-7 w-7 rounded-full ring-1 ring-black/10" style="background:' + c + '" data-color="' + c + '" title="' + c + '" aria-label="' + c + '" aria-pressed="false"></button>'
    ).join('');

    row.innerHTML =
      '<input type="hidden" name="_token" value="' + page.dataset.csrf + '">' +
      '<input type="hidden" name="sort_order" value="0">' +
      '<input type="hidden" name="color" class="role-color-input" value="#25AD9F">' +
      '<div class="relative">' +
      '<button type="button" class="color-swatch h-7 w-7 rounded-full shadow-sm ring-2 ring-white dark:ring-slate-800" style="background:#25AD9F" title="#25AD9F" aria-label="Elegir color"></button>' +
      '<div class="color-popover hidden absolute left-0 z-30 mt-2 w-56 rounded-xl bg-white p-3 shadow-lg ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-slate-600">' +
      '<div class="mb-2 flex flex-wrap gap-1.5">' + presetsHtml + '</div>' +
      '<label class="block text-[11px] font-semibold text-slate-500">Personalizado<input type="color" class="color-custom mt-1 h-8 w-full cursor-pointer rounded-lg border border-slate-200 dark:border-slate-600" value="#25AD9F"></label>' +
      '<label class="mt-2 block text-[11px] font-semibold text-slate-500">HEX<input type="text" class="color-hex mt-1 w-full rounded-lg border border-slate-200 bg-white px-2 py-1 font-mono text-xs uppercase dark:border-slate-600 dark:bg-slate-700" value="#25AD9F" maxlength="7"></label>' +
      '</div></div>' +
      '<input type="text" name="name" required maxlength="120" placeholder="Nombre del puesto" class="role-name w-full rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-sm dark:border-slate-600 dark:bg-slate-700">' +
      '<input type="number" name="default_break_minutes" min="0" max="480" value="0" class="role-break w-full rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-sm dark:border-slate-600 dark:bg-slate-700">' +
      '<div class="relative min-w-0">' +
      '<button type="button" class="stores-toggle inline-flex w-full items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-left text-xs dark:border-slate-600 dark:bg-slate-700">' +
      '<span class="stores-summary truncate">Todos los establecimientos</span>' +
      '<svg class="h-3.5 w-3.5 shrink-0 opacity-50" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg></button>' +
      '<div class="stores-popover hidden absolute left-0 z-30 mt-1 w-64 rounded-xl bg-white p-3 shadow-lg ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-slate-600">' +
      '<p class="mb-2 text-[11px] text-slate-500">Vacío = todos</p><div class="max-h-48 space-y-1.5 overflow-y-auto stores-checks"></div></div></div>' +
      '<div class="flex items-center justify-end gap-1.5">' +
      '<button type="button" class="cancel-new rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-semibold text-slate-600 dark:border-slate-600">Cancelar</button>' +
      '<button type="submit" class="rounded-lg bg-[#25AD9F] px-2.5 py-1.5 text-xs font-semibold text-white">Crear</button>' +
      '</div>';

    document.getElementById('roles-list').appendChild(row);
    const checks = row.querySelector('.stores-checks');
    stores.forEach((s) => {
      const lab = document.createElement('label');
      lab.className = 'flex items-center gap-2 rounded-lg px-1.5 py-1 text-xs hover:bg-slate-50 dark:hover:bg-slate-700/60';
      lab.innerHTML = '<input type="checkbox" name="store_ids[]" value="' + s.id + '" class="role-store"> <span></span>';
      lab.querySelector('span').textContent = s.name;
      checks.appendChild(lab);
    });
    bindRow(row);
    setColor(row, '#25AD9F');
    row.querySelector('.cancel-new')?.addEventListener('click', () => row.remove());
    row.querySelector('.role-name')?.focus();
  });
})();
</script>
@endsection

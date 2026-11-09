@extends('layouts.app')

@section('title', 'Ajustes · Tipos de ausencia')

@section('content')
@php
    $filters = [
        'all' => 'Todas',
        'included' => 'Incluidas en el contador',
        'excluded' => 'No incluidas en el contador',
        'neutral' => 'Neutras en el contador',
        'inactive' => 'Inactivas',
    ];
    $groupHelp = [
        'included' => 'Cubre la jornada en el contador. No implica trabajo efectivo ni remuneración.',
        'excluded' => 'No cubre la jornada en el contador.',
        'neutral' => 'Sin efecto automático en el contador hasta configurar.',
    ];
@endphp
<div class="space-y-3" id="absence-types-page"
     data-can-edit="{{ $canEdit ? '1' : '0' }}"
     data-filter="{{ $filter }}"
     data-q="{{ $q }}"
     data-open-advanced="{{ $openAdvancedId ?: '' }}"
     data-advanced-url-template="{{ url('/settings/workforce/absence-types/__ID__/advanced') }}">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-3 sm:p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
        @include('partials.settings-section-tabs', ['group' => 'hr'])
        <div class="flex flex-wrap items-end justify-between gap-2">
            <div class="min-w-0">
                <h1 class="text-base sm:text-lg font-semibold text-[#224D5F] dark:text-slate-100">Tipos de ausencia</h1>
                <p class="mt-0.5 text-xs sm:text-sm text-slate-500 dark:text-slate-400 max-w-3xl">
                    Ajusta lo habitual en la tabla. El <strong class="font-medium text-slate-700 dark:text-slate-200">contador</strong>
                    mide cobertura de jornada (incluida ≠ trabajada ≠ remunerada). En el calendario todas se muestran en gris.
                </p>
            </div>
            <div class="text-right">
                <p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Empresa</p>
                <p class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ $companyName }}</p>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-1.5">
            @foreach($filters as $key => $label)
                <a href="{{ route('settings.workforce.absence-types', array_filter(['filter' => $key, 'q' => $q ?: null])) }}"
                   class="rounded-full px-3 py-1.5 text-xs font-semibold ring-1 transition
                   {{ $filter === $key
                        ? 'bg-[#25AD9F] text-white ring-[#25AD9F]'
                        : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 ring-slate-200 dark:ring-slate-600 hover:bg-slate-50 dark:hover:bg-slate-700' }}">
                    {{ $label }}
                </a>
            @endforeach
            <form method="GET" class="ml-auto">
                <input type="hidden" name="filter" value="{{ $filter }}">
                <input type="search" name="q" value="{{ $q }}" placeholder="Buscar tipo…"
                       class="rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 py-1.5 text-sm text-slate-800 dark:text-slate-100 w-44 sm:w-56">
            </form>
        </div>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200" role="status">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
            <ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="POST"
          action="{{ route('settings.workforce.absence-types.bulk') }}"
          id="absence-bulk-form"
          class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        @csrf
        <input type="hidden" name="filter" value="{{ $filter }}">
        <input type="hidden" name="q" value="{{ $q }}">

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-[11px] uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2.5 w-16">Activar</th>
                        <th class="px-3 py-2.5 min-w-[12rem]">Tipo de ausencia</th>
                        <th class="px-3 py-2.5 min-w-[9rem]">Grupo del contador</th>
                        <th class="px-3 py-2.5 min-w-[9rem]">Adquisición de vacaciones</th>
                        <th class="px-3 py-2.5 min-w-[9rem]">Puede solicitarlo el empleado</th>
                        <th class="px-3 py-2.5 text-right w-24"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($types as $index => $type)
                        @php
                            $accrues = $type->propertyDecision('accrues_vacation_rights', $companyId);
                            $requestable = $type->propertyDecision('employee_requestable', $companyId);
                            $isCompany = $type->company_id !== null;
                            $accruesLocked = $type->isFlagLocked('accrues_vacation_rights');
                            $requestLocked = $type->isFlagLocked('employee_requestable');
                            $groupLocked = $type->isFlagLocked('counter_group');
                            $accruesHint = $type->propertyDecisionHint('accrues_vacation_rights', $companyId);
                            $requestHint = $type->propertyDecisionHint('employee_requestable', $companyId);
                        @endphp
                        <tr data-row-id="{{ $type->id }}">
                            <td class="px-3 py-2.5 align-middle">
                                <input type="hidden" name="rows[{{ $index }}][id]" value="{{ $type->id }}">
                                <input type="hidden" name="rows[{{ $index }}][is_active]" value="0">
                                @if($canEdit)
                                    <input type="checkbox" name="rows[{{ $index }}][is_active]" value="1"
                                           class="abs-field rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]"
                                           @checked($type->is_active)
                                           title="Activar / desactivar">
                                @else
                                    <span class="text-xs {{ $type->is_active ? 'text-emerald-600' : 'text-slate-400' }}">{{ $type->is_active ? 'Sí' : 'No' }}</span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 align-middle">
                                <div class="font-medium text-slate-900 dark:text-slate-100">{{ $type->name }}</div>
                            </td>
                            <td class="px-3 py-2.5 align-middle">
                                @if($canEdit && $isCompany && ! $groupLocked)
                                    <select name="rows[{{ $index }}][counter_group]"
                                            class="abs-field w-full max-w-[10rem] rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2 py-1.5 text-xs"
                                            title="{{ $groupHelp[$type->counter_group ?? 'neutral'] }}"
                                            data-group-select>
                                        <option value="included" @selected($type->counter_group === 'included')>Incluida</option>
                                        <option value="excluded" @selected($type->counter_group === 'excluded')>No incluida</option>
                                        <option value="neutral" @selected(($type->counter_group ?? 'neutral') === 'neutral')>Neutra</option>
                                    </select>
                                @else
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-slate-200 dark:ring-slate-600
                                        {{ $type->counter_group === 'included' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-200' : '' }}
                                        {{ $type->counter_group === 'excluded' ? 'bg-amber-50 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200' : '' }}
                                        {{ $type->counter_group === 'neutral' || ! $type->counter_group ? 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300' : '' }}"
                                          title="{{ $groupHelp[$type->counter_group ?? 'neutral'] }}">
                                        {{ $type->counterGroupShortLabel() }}
                                    </span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 align-middle">
                                @if($canEdit && $isCompany && ! $accruesLocked)
                                    <select name="rows[{{ $index }}][accrues_vacation_rights]"
                                            class="abs-field w-full max-w-[9rem] rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2 py-1.5 text-xs">
                                        <option value="yes" @selected($accrues === 'yes')>Sí</option>
                                        <option value="no" @selected($accrues === 'no')>No</option>
                                        <option value="pending" @selected($accrues === 'pending')>Por configurar</option>
                                    </select>
                                @else
                                    <span class="text-xs {{ $accrues === 'pending' ? 'text-slate-400 dark:text-slate-500' : 'font-medium text-slate-700 dark:text-slate-200' }}"
                                          @if($accruesHint) title="{{ $accruesHint }}" @endif>
                                        {{ $type->propertyDecisionLabel('accrues_vacation_rights', $companyId) }}
                                    </span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 align-middle">
                                @if($canEdit && $isCompany && ! $requestLocked)
                                    <select name="rows[{{ $index }}][employee_requestable]"
                                            class="abs-field w-full max-w-[9rem] rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2 py-1.5 text-xs">
                                        <option value="yes" @selected($requestable === 'yes')>Sí</option>
                                        <option value="no" @selected($requestable === 'no')>No</option>
                                        <option value="pending" @selected($requestable === 'pending')>Por configurar</option>
                                    </select>
                                @else
                                    <span class="text-xs {{ $requestable === 'pending' ? 'text-slate-400 dark:text-slate-500' : 'font-medium text-slate-700 dark:text-slate-200' }}"
                                          @if($requestHint) title="{{ $requestHint }}" @endif>
                                        {{ $type->propertyDecisionLabel('employee_requestable', $companyId) }}
                                    </span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 align-middle text-right">
                                <button type="button"
                                        class="text-[11px] font-semibold text-[#1F8F84] hover:underline"
                                        data-open-advanced="{{ $type->id }}"
                                        data-advanced-name="{{ $type->name }}">
                                    Avanzado
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">No hay tipos con este filtro.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($canEdit && $types->isNotEmpty())
            <div class="sticky bottom-0 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 dark:border-slate-700 bg-white/95 dark:bg-slate-800/95 px-4 py-3 backdrop-blur">
                <p id="abs-dirty" class="text-xs text-amber-700 dark:text-amber-300 hidden">Hay cambios sin guardar en la tabla.</p>
                <p id="abs-clean" class="text-xs text-slate-400">Sin cambios pendientes.</p>
                <button type="submit" id="abs-save"
                        class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-50"
                        disabled>
                    Guardar cambios
                </button>
            </div>
        @endif
    </form>
</div>

{{-- Drawer lateral (patrón planificación) --}}
<div id="absence-advanced-backdrop" class="fixed inset-0 z-40 bg-slate-900/40 hidden" aria-hidden="true"></div>
<aside id="absence-advanced-drawer"
       class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md translate-x-full transform flex-col bg-white dark:bg-slate-800 shadow-2xl transition-transform duration-200"
       aria-hidden="true"
       role="dialog"
       aria-modal="true"
       aria-labelledby="absence-advanced-title">
    <div class="flex items-start justify-between gap-3 border-b border-slate-100 dark:border-slate-700 px-4 py-3">
        <div class="min-w-0">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Configuración avanzada</p>
            <h2 class="truncate text-base font-semibold text-[#224D5F] dark:text-slate-100" id="absence-advanced-title">—</h2>
        </div>
        <button type="button" id="absence-advanced-close"
                class="rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-sm text-slate-600 dark:text-slate-300"
                aria-label="Cerrar">✕</button>
    </div>
    <div id="absence-advanced-body" class="flex-1 overflow-y-auto px-4 py-4">
        <p class="text-sm text-slate-500">Cargando…</p>
    </div>
</aside>

<script>
(() => {
    const page = document.getElementById('absence-types-page');
    if (!page) return;

    const form = document.getElementById('absence-bulk-form');
    const dirtyEl = document.getElementById('abs-dirty');
    const cleanEl = document.getElementById('abs-clean');
    const saveBtn = document.getElementById('abs-save');
    const backdrop = document.getElementById('absence-advanced-backdrop');
    const drawer = document.getElementById('absence-advanced-drawer');
    const drawerBody = document.getElementById('absence-advanced-body');
    const drawerTitle = document.getElementById('absence-advanced-title');
    const closeBtn = document.getElementById('absence-advanced-close');
    const urlTemplate = page.dataset.advancedUrlTemplate || '';
    const filter = page.dataset.filter || 'all';
    const q = page.dataset.q || '';
    let allowUnload = false;
    let dirty = false;
    let openId = null;
    let loadToken = 0;

    function snapshot() {
        if (!form) return '';
        return new URLSearchParams(new FormData(form)).toString();
    }
    let baseline = snapshot();

    function mark() {
        if (!form) return;
        dirty = snapshot() !== baseline;
        if (dirtyEl) dirtyEl.classList.toggle('hidden', !dirty);
        if (cleanEl) cleanEl.classList.toggle('hidden', dirty);
        if (saveBtn) saveBtn.disabled = !dirty;
    }

    function advancedUrl(id) {
        const url = new URL(urlTemplate.replace('__ID__', String(id)), window.location.origin);
        url.searchParams.set('filter', filter);
        if (q) url.searchParams.set('q', q);
        return url.toString();
    }

    function syncUrl(id) {
        const url = new URL(window.location.href);
        if (id) url.searchParams.set('advanced', String(id));
        else url.searchParams.delete('advanced');
        if (filter) url.searchParams.set('filter', filter);
        if (q) url.searchParams.set('q', q);
        else url.searchParams.delete('q');
        window.history.replaceState({}, '', url.toString());
    }

    function openDrawer(id, name) {
        openId = String(id);
        const token = ++loadToken;
        if (drawerTitle) drawerTitle.textContent = name || 'Tipo de ausencia';
        if (drawerBody) drawerBody.innerHTML = '<p class="text-sm text-slate-500">Cargando…</p>';
        backdrop?.classList.remove('hidden');
        drawer?.classList.remove('translate-x-full');
        drawer?.setAttribute('aria-hidden', 'false');
        backdrop?.setAttribute('aria-hidden', 'false');
        document.documentElement.classList.add('overflow-hidden');
        syncUrl(id);

        fetch(advancedUrl(id), {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
            credentials: 'same-origin',
        })
            .then((r) => {
                if (!r.ok) throw new Error('No se pudo cargar');
                return r.text();
            })
            .then((html) => {
                if (token !== loadToken || openId !== String(id)) return;
                if (drawerBody) drawerBody.innerHTML = html;
                const loaded = drawerBody?.querySelector('[data-advanced-type-id]');
                if (loaded && loaded.getAttribute('data-advanced-type-id') !== String(id)) {
                    drawerBody.innerHTML = '<p class="text-sm text-rose-600">Error al cargar el tipo seleccionado.</p>';
                }
            })
            .catch(() => {
                if (token !== loadToken) return;
                if (drawerBody) {
                    drawerBody.innerHTML = '<p class="text-sm text-rose-600">No se pudo abrir la configuración avanzada.</p>';
                }
            });
    }

    function closeDrawer() {
        openId = null;
        loadToken += 1;
        drawer?.classList.add('translate-x-full');
        drawer?.setAttribute('aria-hidden', 'true');
        backdrop?.classList.add('hidden');
        backdrop?.setAttribute('aria-hidden', 'true');
        document.documentElement.classList.remove('overflow-hidden');
        syncUrl(null);
        if (drawerBody) drawerBody.innerHTML = '<p class="text-sm text-slate-500">Cargando…</p>';
        if (drawerTitle) drawerTitle.textContent = '—';
    }

    page.querySelectorAll('[data-open-advanced]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            openDrawer(btn.getAttribute('data-open-advanced'), btn.getAttribute('data-advanced-name'));
        });
    });

    closeBtn?.addEventListener('click', closeDrawer);
    backdrop?.addEventListener('click', closeDrawer);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && openId) closeDrawer();
    });

    if (form) {
        form.addEventListener('input', mark);
        form.addEventListener('change', mark);
        form.addEventListener('submit', (e) => {
            mark();
            if (!dirty) {
                e.preventDefault();
                return;
            }
            if (!confirm('¿Guardar los cambios de la tabla? No publica excepciones avanzadas.')) {
                e.preventDefault();
                return;
            }
            allowUnload = true;
        });
        window.addEventListener('beforeunload', (e) => {
            if (dirty && !allowUnload) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
        mark();
    }

    const initial = page.dataset.openAdvanced;
    if (initial) {
        const btn = page.querySelector('[data-open-advanced="' + initial + '"]');
        openDrawer(initial, btn?.getAttribute('data-advanced-name') || 'Tipo de ausencia');
    }
})();
</script>
@endsection

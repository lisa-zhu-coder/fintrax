@extends('layouts.app')

@section('title', 'Ajustes · Perfiles contractuales')

@section('content')
@php
    $canEdit = $canEdit ?? false;
    $dayKeys = ['mon' => 'Lun', 'tue' => 'Mar', 'wed' => 'Mié', 'thu' => 'Jue', 'fri' => 'Vie', 'sat' => 'Sáb', 'sun' => 'Dom'];
    $profilesJson = $profiles->map(function ($p) {
        $dist = is_array($p->weekly_distribution) ? $p->weekly_distribution : [];
        return [
            'id' => $p->id,
            'name' => $p->name,
            'weekly_hours' => $p->weekly_hours,
            'distribution_mode' => $p->isFixedDistribution() ? 'fixed' : 'variable',
            'store_id' => $p->store_id,
            'collective_agreement_ref' => $p->collective_agreement_ref,
            'notes' => $p->notes,
            'is_active' => (bool) $p->is_active,
            'dist' => [
                'mon' => $dist['mon'] ?? null,
                'tue' => $dist['tue'] ?? null,
                'wed' => $dist['wed'] ?? null,
                'thu' => $dist['thu'] ?? null,
                'fri' => $dist['fri'] ?? null,
                'sat' => $dist['sat'] ?? null,
                'sun' => $dist['sun'] ?? null,
            ],
            'update_url' => route('settings.workforce.contract-profiles.update', $p),
        ];
    })->values();
@endphp
<div class="space-y-4" id="contract-profiles-page"
     data-open-drawer="{{ !empty($openDrawer) ? '1' : '0' }}"
     data-edit-id="{{ $editProfileId ?? '' }}">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-3 sm:p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
        @include('partials.settings-section-tabs', ['group' => 'hr'])
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <h1 class="text-base sm:text-lg font-semibold text-[#224D5F] dark:text-slate-100">Perfiles contractuales</h1>
                <p class="mt-0.5 text-xs sm:text-sm text-slate-500 dark:text-slate-400 max-w-2xl">
                    Catálogo de jornadas reutilizables (p. ej. 40 h, 30 h, parcial).
                    La asignación a cada persona se hace en su ficha de empleado.
                </p>
            </div>
            @if($canEdit)
                <button type="button" id="cp-open-create"
                        class="inline-flex shrink-0 items-center rounded-xl bg-[#25AD9F] px-3 py-2 text-sm font-semibold text-white hover:bg-[#1F8F84]">
                    Nuevo perfil
                </button>
            @endif
        </div>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
            <ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    @if($profiles->isEmpty())
        <div class="rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-6 py-12 text-center shadow-soft">
            <p class="text-sm font-semibold text-slate-800 dark:text-slate-100">Todavía no hay perfiles de jornada</p>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400 max-w-md mx-auto">
                Crea el primero para reutilizarlo en varios empleados (por ejemplo «Completa 40 h» o «Parcial 20 h»).
            </p>
            @if($canEdit)
                <button type="button" data-cp-open-create
                        class="mt-4 inline-flex items-center rounded-xl bg-[#25AD9F] px-3 py-2 text-sm font-semibold text-white hover:bg-[#1F8F84]">
                    Crear el primer perfil
                </button>
            @endif
        </div>
    @else
        <div class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 dark:bg-slate-900/40 text-[11px] uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold">Nombre</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Horas/sem</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Tipo</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Distribución</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Empleados</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Estado</th>
                            @if($canEdit)
                                <th class="px-3 py-2.5 text-right font-semibold">Acciones</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                        @foreach($profiles as $profile)
                            <tr class="{{ $profile->is_active ? '' : 'opacity-60' }}">
                                <td class="px-3 py-2.5">
                                    <div class="font-medium text-slate-900 dark:text-slate-100">{{ $profile->name }}</div>
                                    @if($profile->collective_agreement_ref)
                                        <div class="text-[11px] text-slate-500">{{ $profile->collective_agreement_ref }}</div>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 tabular-nums text-slate-800 dark:text-slate-200">
                                    {{ $profile->weekly_hours !== null ? rtrim(rtrim(number_format((float) $profile->weekly_hours, 2, '.', ''), '0'), '.') : '—' }}
                                </td>
                                <td class="px-3 py-2.5 text-slate-700 dark:text-slate-300">{{ $profile->distributionModeLabel() }}</td>
                                <td class="px-3 py-2.5 text-xs text-slate-600 dark:text-slate-400 max-w-[14rem]">{{ $profile->distributionSummary() }}</td>
                                <td class="px-3 py-2.5 tabular-nums text-slate-800 dark:text-slate-200">{{ (int) $profile->active_assignments_count }}</td>
                                <td class="px-3 py-2.5">
                                    @if($profile->is_active)
                                        <span class="inline-flex rounded-full bg-emerald-50 dark:bg-emerald-900/30 px-2 py-0.5 text-[11px] font-semibold text-emerald-800 dark:text-emerald-200">Activo</span>
                                    @else
                                        <span class="inline-flex rounded-full bg-slate-100 dark:bg-slate-700 px-2 py-0.5 text-[11px] font-semibold text-slate-600 dark:text-slate-300">Inactivo</span>
                                    @endif
                                </td>
                                @if($canEdit)
                                    <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                        <button type="button"
                                                class="text-xs font-semibold text-[#1F8F84] hover:underline"
                                                data-cp-edit="{{ $profile->id }}">Editar</button>
                                        @if($profile->is_active)
                                            <form method="POST" action="{{ route('settings.workforce.contract-profiles.deactivate', $profile) }}" class="inline ml-2"
                                                  onsubmit="return confirm('¿Desactivar este perfil? Las asignaciones ya hechas se conservan.');">
                                                @csrf
                                                <button type="submit" class="text-xs font-semibold text-slate-500 hover:text-rose-600 dark:hover:text-rose-300">Desactivar</button>
                                            </form>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

@if($canEdit)
<div id="cp-drawer-backdrop" class="fixed inset-0 z-40 bg-slate-900/40 hidden" aria-hidden="true"></div>
<aside id="cp-drawer"
       class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md translate-x-full transform flex-col bg-white dark:bg-slate-800 shadow-2xl transition-transform duration-200"
       aria-hidden="true"
       role="dialog"
       aria-modal="true"
       aria-labelledby="cp-drawer-title">
    <div class="flex items-start justify-between gap-2 border-b border-slate-100 dark:border-slate-700 px-4 py-3">
        <div>
            <h2 id="cp-drawer-title" class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Nuevo perfil</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">Define una jornada reutilizable. No asume 5×8 h.</p>
        </div>
        <button type="button" id="cp-drawer-close" class="rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-sm" aria-label="Cerrar">✕</button>
    </div>
    <form id="cp-form" method="POST" action="{{ route('settings.workforce.contract-profiles.store') }}" class="flex flex-1 flex-col overflow-hidden">
        @csrf
        <div id="cp-method-spoof"></div>
        <div class="flex-1 overflow-y-auto px-4 py-4 space-y-4">
            <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                Nombre del perfil
                <input type="text" name="name" id="cp-name" required maxlength="120"
                       placeholder="Ej. Completa 40 h, Parcial 20 h…"
                       class="mt-1 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-2 text-sm">
            </label>
            <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                Horas semanales pactadas
                <input type="number" name="weekly_hours" id="cp-weekly-hours" step="0.25" min="0" max="80"
                       placeholder="Ej. 40"
                       class="mt-1 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-2 text-sm">
            </label>
            <fieldset>
                <legend class="text-xs font-semibold text-slate-600 dark:text-slate-300">Distribución de jornada</legend>
                <div class="mt-1.5 grid grid-cols-2 gap-2">
                    <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm has-[:checked]:border-[#25AD9F] has-[:checked]:bg-teal-50 dark:has-[:checked]:bg-teal-900/20">
                        <input type="radio" name="distribution_mode" value="variable" id="cp-mode-variable" checked class="text-[#25AD9F]">
                        Variable
                    </label>
                    <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm has-[:checked]:border-[#25AD9F] has-[:checked]:bg-teal-50 dark:has-[:checked]:bg-teal-900/20">
                        <input type="radio" name="distribution_mode" value="fixed" id="cp-mode-fixed" class="text-[#25AD9F]">
                        Fija
                    </label>
                </div>
                <p class="mt-1 text-[11px] text-slate-500">Variable: solo horas semanales. Fija: horas por día de lunes a domingo.</p>
            </fieldset>

            <div id="cp-calendar" class="hidden space-y-2 rounded-xl border border-slate-200 dark:border-slate-600 bg-slate-50 dark:bg-slate-900/40 p-3">
                <p class="text-xs font-semibold text-slate-600 dark:text-slate-300">Calendario semanal</p>
                <div class="grid grid-cols-4 sm:grid-cols-7 gap-2">
                    @foreach($dayKeys as $key => $lab)
                        <label class="text-[10px] font-semibold uppercase text-slate-500">
                            {{ $lab }}
                            <input type="number" name="dist_{{ $key }}" id="cp-dist-{{ $key }}" step="0.25" min="0" max="24"
                                   class="cp-dist mt-0.5 w-full rounded border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-1 py-1 text-xs tabular-nums">
                        </label>
                    @endforeach
                </div>
                <p class="text-xs text-slate-600 dark:text-slate-300">
                    Total: <span id="cp-dist-total" class="font-semibold tabular-nums">0</span> h
                    <span id="cp-dist-match" class="ml-1 text-[11px]"></span>
                </p>
            </div>

            <details class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2" id="cp-advanced">
                <summary class="cursor-pointer text-xs font-semibold text-slate-600 dark:text-slate-300">Opciones avanzadas</summary>
                <div class="mt-3 space-y-3">
                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                        Establecimiento (opcional)
                        <select name="store_id" id="cp-store" class="mt-1 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-2 text-sm">
                            <option value="">Toda la empresa</option>
                            @foreach($stores as $store)
                                <option value="{{ $store->id }}">{{ $store->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                        Convenio de referencia
                        <input type="text" name="collective_agreement_ref" id="cp-agreement" maxlength="255"
                               class="mt-1 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-2 text-sm">
                    </label>
                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                        Notas
                        <textarea name="notes" id="cp-notes" rows="2"
                                  class="mt-1 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-2 text-sm"></textarea>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-600 dark:text-slate-300">
                        <input type="checkbox" name="is_active" id="cp-active" value="1" checked class="rounded border-slate-300 text-[#25AD9F]">
                        Perfil activo
                    </label>
                </div>
            </details>
        </div>
        <div class="border-t border-slate-100 dark:border-slate-700 px-4 py-3 flex justify-end gap-2">
            <button type="button" id="cp-drawer-cancel" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200">Cancelar</button>
            <button type="submit" id="cp-submit" class="rounded-xl bg-[#25AD9F] px-3 py-2 text-sm font-semibold text-white hover:bg-[#1F8F84]">Guardar perfil</button>
        </div>
    </form>
</aside>

<script>
(() => {
    const page = document.getElementById('contract-profiles-page');
    const drawer = document.getElementById('cp-drawer');
    const backdrop = document.getElementById('cp-drawer-backdrop');
    const form = document.getElementById('cp-form');
    if (!page || !drawer || !form) return;

    const profiles = @json($profilesJson);
    const storeUrl = @json(route('settings.workforce.contract-profiles.store'));
    const titleEl = document.getElementById('cp-drawer-title');
    const methodBox = document.getElementById('cp-method-spoof');
    const calendar = document.getElementById('cp-calendar');
    const weeklyInput = document.getElementById('cp-weekly-hours');
    const totalEl = document.getElementById('cp-dist-total');
    const matchEl = document.getElementById('cp-dist-match');

    function openDrawer() {
        drawer.classList.remove('translate-x-full');
        drawer.setAttribute('aria-hidden', 'false');
        backdrop?.classList.remove('hidden');
        backdrop?.setAttribute('aria-hidden', 'false');
        document.body.classList.add('overflow-hidden');
    }

    function closeDrawer() {
        drawer.classList.add('translate-x-full');
        drawer.setAttribute('aria-hidden', 'true');
        backdrop?.classList.add('hidden');
        backdrop?.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('overflow-hidden');
    }

    function setMode(mode) {
        const fixed = mode === 'fixed';
        document.getElementById('cp-mode-fixed').checked = fixed;
        document.getElementById('cp-mode-variable').checked = !fixed;
        calendar?.classList.toggle('hidden', !fixed);
        updateTotal();
    }

    function distSum() {
        let sum = 0;
        document.querySelectorAll('.cp-dist').forEach((el) => {
            if (el.value !== '') sum += parseFloat(el.value) || 0;
        });
        return Math.round(sum * 100) / 100;
    }

    function updateTotal() {
        if (!totalEl) return;
        const sum = distSum();
        totalEl.textContent = String(sum);
        if (!matchEl) return;
        const weekly = weeklyInput?.value !== '' ? parseFloat(weeklyInput.value) : null;
        if (weekly == null || Number.isNaN(weekly) || !document.getElementById('cp-mode-fixed')?.checked) {
            matchEl.textContent = '';
            matchEl.className = 'ml-1 text-[11px]';
            return;
        }
        const ok = Math.abs(weekly - sum) <= 0.05;
        matchEl.textContent = ok ? '· Coincide con la jornada pactada' : '· No coincide con la jornada pactada';
        matchEl.className = 'ml-1 text-[11px] ' + (ok ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-700 dark:text-amber-300');
    }

    function resetCreate() {
        form.action = storeUrl;
        methodBox.innerHTML = '';
        titleEl.textContent = 'Nuevo perfil';
        form.reset();
        document.getElementById('cp-active').checked = true;
        setMode('variable');
        document.getElementById('cp-advanced')?.removeAttribute('open');
    }

    function fillEdit(id) {
        const p = profiles.find((x) => String(x.id) === String(id));
        if (!p) return;
        form.action = p.update_url;
        methodBox.innerHTML = '<input type="hidden" name="_method" value="PUT">';
        titleEl.textContent = 'Editar perfil';
        document.getElementById('cp-name').value = p.name || '';
        document.getElementById('cp-weekly-hours').value = p.weekly_hours ?? '';
        document.getElementById('cp-store').value = p.store_id ?? '';
        document.getElementById('cp-agreement').value = p.collective_agreement_ref || '';
        document.getElementById('cp-notes').value = p.notes || '';
        document.getElementById('cp-active').checked = !!p.is_active;
        ['mon','tue','wed','thu','fri','sat','sun'].forEach((k) => {
            const el = document.getElementById('cp-dist-' + k);
            if (el) el.value = p.dist?.[k] ?? '';
        });
        setMode(p.distribution_mode || 'variable');
        if (p.collective_agreement_ref || p.notes || p.store_id) {
            document.getElementById('cp-advanced')?.setAttribute('open', 'open');
        }
        openDrawer();
    }

    document.getElementById('cp-open-create')?.addEventListener('click', () => { resetCreate(); openDrawer(); });
    document.querySelectorAll('[data-cp-open-create]').forEach((btn) => {
        btn.addEventListener('click', () => { resetCreate(); openDrawer(); });
    });
    document.querySelectorAll('[data-cp-edit]').forEach((btn) => {
        btn.addEventListener('click', () => fillEdit(btn.getAttribute('data-cp-edit')));
    });
    document.getElementById('cp-drawer-close')?.addEventListener('click', closeDrawer);
    document.getElementById('cp-drawer-cancel')?.addEventListener('click', closeDrawer);
    backdrop?.addEventListener('click', closeDrawer);
    document.querySelectorAll('input[name="distribution_mode"]').forEach((el) => {
        el.addEventListener('change', () => setMode(el.value));
    });
    document.querySelectorAll('.cp-dist').forEach((el) => el.addEventListener('input', updateTotal));
    weeklyInput?.addEventListener('input', updateTotal);

    if (page.dataset.openDrawer === '1') {
        const editId = page.dataset.editId;
        if (editId) fillEdit(editId);
        else { resetCreate(); openDrawer(); }
    }

    @if($errors->any())
        resetCreate();
        openDrawer();
        @if(old('distribution_mode') === 'fixed') setMode('fixed'); @endif
        document.getElementById('cp-name').value = @json(old('name', ''));
        document.getElementById('cp-weekly-hours').value = @json(old('weekly_hours', ''));
        @if(old('collective_agreement_ref') || old('notes') || old('store_id'))
            document.getElementById('cp-advanced')?.setAttribute('open', 'open');
        @endif
    @endif
})();
</script>
@endif
@endsection

@extends('layouts.app')

@section('title', 'Ajustes · Políticas laborales')

@section('content')
@php
    $canEdit = auth()->user()->hasPermission('settings.workforce_labor_policies.edit');
    $section = request('section', 'breaks');
    $sections = [
        'breaks' => 'Descansos',
        'tolerances' => 'Tolerancias',
        'hours' => 'Cálculo de horas',
        'bands' => 'Noches y festivos',
        'advanced' => 'Configuración avanzada',
    ];
    if (! array_key_exists($section, $sections)) {
        $section = 'breaks';
    }
    $scopeLabels = [
        'defaults' => 'Valores recomendados (sin política guardada)',
        'company' => 'Personalizada · toda la empresa',
        'store' => 'Personalizada · establecimiento',
        'profile' => 'Personalizada · perfil contractual',
        'store+profile' => 'Personalizada · establecimiento + perfil',
    ];
    $scopeLabel = $scopeLabels[$resolved['scope']] ?? $resolved['scope'];
    $isInheritedView = in_array($resolved['scope'], ['defaults', 'company'], true) && ($selectedStoreId || $selectedProfileId);
    $companyName = $companyName ?? 'Empresa actual';
    $autoDeduct = (bool) data_get($rules, 'breaks.auto_deduct_uncredited');
    $tc = $timeControlTolerances ?? [];
@endphp
<div class="space-y-3" id="labor-policies-page"
     data-section="{{ $section }}"
     data-can-edit="{{ $canEdit ? '1' : '0' }}">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-3 sm:p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
        @include('partials.settings-section-tabs', ['group' => 'hr'])

        <div class="flex flex-wrap items-end justify-between gap-2">
            <div class="min-w-0">
                <h1 class="text-base sm:text-lg font-semibold text-[#224D5F] dark:text-slate-100">Políticas laborales</h1>
                <p class="mt-0.5 text-xs sm:text-sm text-slate-500 dark:text-slate-400 max-w-2xl">
                    Descansos, avisos de puntualidad y comparaciones de horas.
                    Independiente de
                    <a href="{{ route('settings.workforce.time-control') }}" class="font-medium text-[#1F8F84] hover:underline">Control horario</a>
                    (propuestas Validado).
                </p>
            </div>
            {{-- Selector local (evita una tercera fila de pestañas) --}}
            <label class="block text-[10px] font-semibold uppercase tracking-wide text-slate-500 min-w-[11rem]">
                Sección
                <select id="lp-section-select"
                        class="mt-0.5 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-1.5 text-sm font-medium text-slate-800 dark:text-slate-100"
                        aria-label="Sección de política laboral">
                    @foreach($sections as $key => $label)
                        <option value="{{ $key }}" @selected($section === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>

        {{-- Ámbito compacto --}}
        <form method="GET" id="lp-scope-form" class="rounded-xl border border-slate-200 dark:border-slate-600 bg-slate-50 dark:bg-slate-900/40 px-3 py-2">
            <input type="hidden" name="section" id="lp-scope-section" value="{{ $section }}">
            <div class="flex flex-wrap items-end gap-x-3 gap-y-2">
                <div class="min-w-[9rem]">
                    <p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Empresa</p>
                    <p class="text-sm font-medium text-slate-900 dark:text-slate-100 truncate" title="{{ $companyName }}">{{ $companyName }}</p>
                </div>
                <label class="block text-[10px] font-semibold uppercase tracking-wide text-slate-500 min-w-[11rem] flex-1">
                    Ámbito
                    <select name="store_id" class="mt-0.5 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-1.5 text-sm" data-scope-change>
                        <option value="">Toda la empresa</option>
                        @foreach($stores as $store)
                            <option value="{{ $store->id }}" @selected((int) $selectedStoreId === (int) $store->id)>{{ $store->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-[10px] font-semibold uppercase tracking-wide text-slate-500 min-w-[11rem] flex-1">
                    Perfil contractual
                    <select name="contract_profile_id" class="mt-0.5 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-1.5 text-sm" data-scope-change>
                        <option value="">Todos los perfiles</option>
                        @foreach($profiles as $profile)
                            <option value="{{ $profile->id }}" @selected((int) $selectedProfileId === (int) $profile->id)>{{ $profile->name }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="flex flex-wrap items-center gap-1.5 pb-0.5">
                    <span class="rounded-full bg-white dark:bg-slate-800 px-2 py-0.5 text-[11px] font-medium text-slate-700 dark:text-slate-200 ring-1 ring-slate-200 dark:ring-slate-600">
                        {{ $scopeLabel }}
                    </span>
                    @if($resolved['version'])
                        <span class="text-[11px] text-slate-500">v{{ $resolved['version'] }}</span>
                    @endif
                    @if($isInheritedView)
                        <span class="text-[11px] text-amber-700 dark:text-amber-300">Heredada · al guardar crearás una excepción</span>
                    @elseif($selectedStoreId || $selectedProfileId)
                        <span class="text-[11px] text-slate-500">Excepción (no cambia la política general)</span>
                    @endif
                </div>
            </div>
        </form>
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
          action="{{ route('settings.workforce.labor-policies.update') }}"
          id="labor-policy-form"
          class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        @csrf
        <input type="hidden" name="store_id" value="{{ $selectedStoreId }}">
        <input type="hidden" name="contract_profile_id" value="{{ $selectedProfileId }}">
        <input type="hidden" name="section" id="lp-form-section" value="{{ $section }}">
        <input type="hidden" name="breaks_auto_deduct_uncredited" value="0">

        <div class="p-4 sm:p-5 space-y-4">
            {{-- Descansos --}}
            <div data-section-panel="breaks" class="{{ $section === 'breaks' ? '' : 'hidden' }} space-y-3">
                <div>
                    <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Descansos</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        ¿Qué ocurre cuando un empleado tiene un descanso previsto pero no lo registra?
                    </p>
                </div>
                <div class="rounded-xl border border-slate-200 dark:border-slate-600 bg-slate-50 dark:bg-slate-900/40 p-4 space-y-3">
                    <p class="text-sm text-slate-700 dark:text-slate-200">
                        <strong class="font-semibold">Comportamiento actual:</strong>
                        Fintrax <em>no descuenta</em> automáticamente ese tiempo.
                        Se mantiene el tiempo fichado tal cual y la pausa no registrada queda pendiente de revisión humana.
                    </p>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Ejemplo: turno 09:00–17:00 con 30 min de descanso previstos. Si ficha de 09:00 a 17:00 sin marcar la pausa,
                        no se restan 30 minutos solos. Un responsable puede corregirlo después si procede.
                    </p>
                    <div class="rounded-lg bg-amber-50 dark:bg-amber-900/20 px-3 py-2 text-xs text-amber-800 dark:text-amber-200 ring-1 ring-amber-200/80 dark:ring-amber-800/50">
                        El descuento automático de pausas no fichadas está desactivado y bloqueado hasta contar con validación
                        jurídica / de convenio. No altera fichajes originales.
                    </div>
                    @if($autoDeduct)
                        <p class="text-xs text-rose-600 dark:text-rose-300">
                            Esta política tenía activado el descuento automático. Al guardar se forzará a «no descontar».
                        </p>
                    @endif
                </div>
            </div>

            {{-- Tolerancias --}}
            <div data-section-panel="tolerances" class="{{ $section === 'tolerances' ? '' : 'hidden' }} space-y-3">
                <div>
                    <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Avisos de puntualidad</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        Margen (en minutos) para <strong class="font-medium text-slate-700 dark:text-slate-200">avisar</strong>
                        de entradas o salidas fuera de lo previsto en la política laboral.
                        No eliminan minutos fichados ni cambian la columna Validado.
                    </p>
                </div>
                <div class="rounded-xl border border-dashed border-slate-300 dark:border-slate-600 px-3 py-2 text-xs text-slate-600 dark:text-slate-300 space-y-1">
                    <p>
                        <strong class="font-semibold text-slate-700 dark:text-slate-200">No confundir con Control horario.</strong>
                        Allí las tolerancias clasifican avisos al <em>proponer</em> la hora Validado
                        (<a href="{{ route('settings.workforce.time-control', array_filter(['store_id' => $selectedStoreId])) }}" class="font-medium text-[#1F8F84] hover:underline">abrir Control horario</a>.
                    </p>
                    <p>
                        Aquí preparan avisos y futuras comparaciones de la <em>política laboral</em> (aún sin motor diario).
                        Son conceptos distintos; no se sincronizan automáticamente.
                    </p>
                    @if($tc)
                        <p class="text-slate-500">
                            Referencia actual en Control horario (solo lectura):
                            anticipada {{ (int) ($tc['tolerance_early_arrival_minutes'] ?? 5) }} /
                            tardía {{ (int) ($tc['tolerance_late_arrival_minutes'] ?? 5) }} /
                            salida ant. {{ (int) ($tc['tolerance_early_departure_minutes'] ?? 5) }} /
                            salida tard. {{ (int) ($tc['tolerance_late_departure_minutes'] ?? 5) }} min.
                        </p>
                    @endif
                </div>
                @php
                    $toleranceFields = [
                        ['tolerance_early_arrival_minutes', 'Entrada anticipada', 'Avisar si llega antes del inicio previsto a partir de…'],
                        ['tolerance_late_arrival_minutes', 'Entrada tardía', 'Avisar si llega después del inicio previsto a partir de…'],
                        ['tolerance_early_departure_minutes', 'Salida anticipada', 'Avisar si sale antes del fin previsto a partir de…'],
                        ['tolerance_late_departure_minutes', 'Salida tardía', 'Avisar si sale después del fin previsto a partir de…'],
                    ];
                    $ruleKeyMap = [
                        'tolerance_early_arrival_minutes' => 'early_arrival_minutes',
                        'tolerance_late_arrival_minutes' => 'late_arrival_minutes',
                        'tolerance_early_departure_minutes' => 'early_departure_minutes',
                        'tolerance_late_departure_minutes' => 'late_departure_minutes',
                    ];
                @endphp
                <div class="grid sm:grid-cols-2 gap-3">
                    @foreach($toleranceFields as [$name, $label, $help])
                        <label class="block rounded-xl border border-slate-200 dark:border-slate-600 p-3">
                            <span class="text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $label }}</span>
                            <span class="mt-0.5 block text-[11px] text-slate-500">{{ $help }}</span>
                            <div class="mt-2 flex items-center gap-2">
                                <input type="number" min="0" max="120" name="{{ $name }}"
                                       value="{{ (int) data_get($rules, 'tolerances.'.$ruleKeyMap[$name], 5) }}"
                                       class="lp-field w-24 rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm"
                                       @disabled(! $canEdit)>
                                <span class="text-xs text-slate-500">minutos</span>
                            </div>
                        </label>
                    @endforeach
                </div>
            </div>

            {{-- Horas --}}
            <div data-section-panel="hours" class="{{ $section === 'hours' ? '' : 'hidden' }} space-y-3">
                <div>
                    <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Cálculo de horas</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        Prepara las comparaciones que usará el motor en fases siguientes. Aún no calcula balances diarios.
                    </p>
                </div>
                <div class="space-y-3">
                    <input type="hidden" name="comparisons_vs_contractual" value="0">
                    <label class="flex gap-3 rounded-xl border border-slate-200 dark:border-slate-600 p-3 cursor-pointer">
                        <input type="checkbox" name="comparisons_vs_contractual" value="1"
                               class="lp-field mt-1 rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]"
                               @checked(data_get($rules, 'comparisons.vs_contractual', true)) @disabled(! $canEdit)>
                        <span>
                            <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Comparar horas con el contrato</span>
                            <span class="mt-0.5 block text-xs text-slate-500">
                                Ejemplo: contrato 40 h/semana y 42 h computables → diferencia contractual de 2 h (pendiente de autorización humana).
                            </span>
                        </span>
                    </label>
                    <input type="hidden" name="comparisons_vs_planned" value="0">
                    <label class="flex gap-3 rounded-xl border border-slate-200 dark:border-slate-600 p-3 cursor-pointer">
                        <input type="checkbox" name="comparisons_vs_planned" value="1"
                               class="lp-field mt-1 rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]"
                               @checked(data_get($rules, 'comparisons.vs_planned', true)) @disabled(! $canEdit)>
                        <span>
                            <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Comparar horas con el horario planificado</span>
                            <span class="mt-0.5 block text-xs text-slate-500">
                                Ejemplo: plan 38 h y fichaje computable 41 h → diferencia respecto al cuadrante, independiente del contrato.
                            </span>
                        </span>
                    </label>
                    <label class="block rounded-xl border border-slate-200 dark:border-slate-600 p-3">
                        <span class="text-sm font-semibold text-slate-800 dark:text-slate-100">Cómo medir el balance del contrato</span>
                        <span class="mt-0.5 block text-xs text-slate-500">Sin asumir 5 días × 8 horas. Elige el método que encaje con tu convenio.</span>
                        <select name="contractual_balance_method"
                                class="lp-field mt-2 w-full max-w-md rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm"
                                @disabled(! $canEdit)>
                            <option value="period" @selected(data_get($rules, 'contractual_balance.method') === 'period')>Por periodo (semana / mes)</option>
                            <option value="calendar" @selected(data_get($rules, 'contractual_balance.method') === 'calendar')>Según el calendario del perfil contractual</option>
                        </select>
                    </label>
                </div>
            </div>

            {{-- Noches y festivos --}}
            <div data-section-panel="bands" class="{{ $section === 'bands' ? '' : 'hidden' }} space-y-3">
                <div>
                    <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Noches y festivos</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        Identificar franjas especiales. Por ahora solo se marcan horas; no se calculan importes ni pluses.
                    </p>
                </div>
                <div class="space-y-3">
                    <input type="hidden" name="detect_night" value="0">
                    <label class="flex gap-3 rounded-xl border border-slate-200 dark:border-slate-600 p-3 cursor-pointer">
                        <input type="checkbox" name="detect_night" value="1"
                               class="lp-field mt-1 rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]"
                               @checked(data_get($rules, 'bands.detect_night')) @disabled(! $canEdit)>
                        <span>
                            <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Identificar trabajo nocturno</span>
                            <span class="mt-0.5 block text-xs text-slate-500">Ejemplo: marcar horas entre 22:00 y 06:00 para revisión posterior.</span>
                        </span>
                    </label>
                    <input type="hidden" name="detect_holiday" value="0">
                    <label class="flex gap-3 rounded-xl border border-slate-200 dark:border-slate-600 p-3 cursor-pointer">
                        <input type="checkbox" name="detect_holiday" value="1"
                               class="lp-field mt-1 rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]"
                               @checked(data_get($rules, 'bands.detect_holiday')) @disabled(! $canEdit)>
                        <span>
                            <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Identificar trabajo en festivos</span>
                            <span class="mt-0.5 block text-xs text-slate-500">Solo etiqueta las horas; los porcentajes económicos quedarán para una fase posterior.</span>
                        </span>
                    </label>
                </div>
            </div>

            {{-- Avanzada --}}
            <div data-section-panel="advanced" class="{{ $section === 'advanced' ? '' : 'hidden' }} space-y-3">
                <div>
                    <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Configuración avanzada</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Ajustes poco habituales, historial y auditoría.</p>
                </div>

                <div class="rounded-xl border border-slate-200 dark:border-slate-600 p-4 space-y-3">
                    <h3 class="text-sm font-semibold text-slate-800 dark:text-slate-100">Redondeo informativo</h3>
                    <p class="text-xs text-slate-500">Solo para visualizar. El cálculo real usará minutos exactos; nunca se recorta tiempo trabajado.</p>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                            Mostrar redondeo
                            <select name="rounding_mode"
                                    class="lp-field mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm"
                                    @disabled(! $canEdit)>
                                <option value="display_only" @selected(data_get($rules, 'rounding.mode') === 'display_only')>Sí, solo en pantalla</option>
                                <option value="none" @selected(data_get($rules, 'rounding.mode') === 'none')>No mostrar</option>
                            </select>
                        </label>
                        <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                            Paso de simulación
                            <select name="rounding_minutes"
                                    class="lp-field mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm"
                                    @disabled(! $canEdit)>
                                @foreach([0 => 'Desactivado', 5 => '5 minutos', 10 => '10 minutos', 15 => '15 minutos'] as $m => $lab)
                                    <option value="{{ $m }}" @selected((int) data_get($rules, 'rounding.minutes') === $m)>{{ $lab }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                </div>

                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Motivo del cambio (queda en el historial)
                    <input type="text" name="change_notes" maxlength="500"
                           class="lp-field mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm"
                           placeholder="Ej.: ajuste de avisos para temporada alta" @disabled(! $canEdit)>
                </label>

                <div class="rounded-xl border border-slate-200 dark:border-slate-600 p-4 space-y-2">
                    <h3 class="text-sm font-semibold text-slate-800 dark:text-slate-100">Historial de esta configuración</h3>
                    <p class="text-xs text-slate-500">Cada guardado crea una nueva versión. Las anteriores siguen disponibles para consulta.</p>
                    <div class="space-y-2 max-h-56 overflow-y-auto">
                        @forelse($history as $row)
                            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-xs text-slate-600 dark:text-slate-300">
                                <span>
                                    Configuración nº {{ $row->version }}
                                    · {{ $row->effective_from?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}
                                    → {{ $row->effective_to?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?? 'en vigor' }}
                                </span>
                                <span class="text-slate-500">{{ $row->change_notes ?: 'Sin nota' }}</span>
                            </div>
                        @empty
                            <p class="text-xs text-slate-500">Todavía no hay versiones guardadas para este ámbito.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        @if($canEdit)
            <div class="sticky bottom-0 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 dark:border-slate-700 bg-white/95 dark:bg-slate-800/95 px-5 py-3 backdrop-blur">
                <p id="lp-dirty" class="text-xs text-amber-700 dark:text-amber-300 hidden">
                    Hay cambios sin guardar en
                    <strong class="text-slate-800 dark:text-slate-100">
                        @if($selectedStoreId)
                            {{ $stores->firstWhere('id', $selectedStoreId)?->name ?? 'establecimiento' }}
                        @else
                            toda la empresa
                        @endif
                        @if($selectedProfileId)
                            · {{ $profiles->firstWhere('id', $selectedProfileId)?->name }}
                        @endif
                    </strong>
                </p>
                <p id="lp-clean" class="text-xs text-slate-400">Sin cambios pendientes en esta pantalla.</p>
                <button type="submit"
                        id="lp-save"
                        class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-50"
                        disabled>
                    Guardar cambios
                </button>
            </div>
        @endif
    </form>
</div>

<script>
(() => {
    const page = document.getElementById('labor-policies-page');
    const form = document.getElementById('labor-policy-form');
    const scopeForm = document.getElementById('lp-scope-form');
    if (!page || !form) return;

    const canEdit = page.dataset.canEdit === '1';
    const dirtyEl = document.getElementById('lp-dirty');
    const cleanEl = document.getElementById('lp-clean');
    const saveBtn = document.getElementById('lp-save');
    const formSection = document.getElementById('lp-form-section');
    const scopeSection = document.getElementById('lp-scope-section');
    let currentSection = page.dataset.section || 'breaks';
    let allowUnload = false;
    let dirty = false;

    function snapshot() {
        return new URLSearchParams(new FormData(form)).toString();
    }

    let baseline = snapshot();

    function mark() {
        if (!canEdit) return;
        dirty = snapshot() !== baseline;
        if (dirtyEl) dirtyEl.classList.toggle('hidden', !dirty);
        if (cleanEl) cleanEl.classList.toggle('hidden', dirty);
        if (saveBtn) saveBtn.disabled = !dirty;
    }

    const sectionSelect = document.getElementById('lp-section-select');

    function activateSection(key) {
        currentSection = key;
        if (formSection) formSection.value = key;
        if (scopeSection) scopeSection.value = key;
        if (sectionSelect && sectionSelect.value !== key) {
            sectionSelect.value = key;
        }
        page.querySelectorAll('[data-section-panel]').forEach((panel) => {
            panel.classList.toggle('hidden', panel.getAttribute('data-section-panel') !== key);
        });
        const url = new URL(window.location.href);
        url.searchParams.set('section', key);
        window.history.replaceState({}, '', url.toString());
    }

    if (sectionSelect) {
        sectionSelect.addEventListener('change', () => activateSection(sectionSelect.value));
    }

    if (canEdit) {
        form.addEventListener('input', mark);
        form.addEventListener('change', mark);
        form.addEventListener('submit', (e) => {
            mark();
            if (!dirty) {
                e.preventDefault();
                return;
            }
            if (!confirm('Se guardará una nueva versión de la política para el ámbito seleccionado. ¿Continuar?')) {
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
    }

    if (scopeForm) {
        scopeForm.querySelectorAll('[data-scope-change]').forEach((el) => {
            el.dataset.prev = el.value;
            el.addEventListener('change', () => {
                if (canEdit && dirty) {
                    if (!confirm('Hay cambios sin guardar. Si cambias de ámbito se perderán. ¿Continuar?')) {
                        el.value = el.dataset.prev || '';
                        return;
                    }
                    allowUnload = true;
                }
                el.dataset.prev = el.value;
                scopeForm.submit();
            });
        });
    }

    mark();
})();
</script>
@endsection

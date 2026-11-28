@extends('layouts.app')

@section('title', 'Ajustes · Control horario')

@section('content')
@php
    $canEdit = auth()->user()->hasPermission('settings.workforce_time_control.edit');
@endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        @include('partials.settings-section-tabs', ['group' => 'hr'])
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Control horario</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    Reglas para proponer la columna «Validado». No alteran fichajes originales ni totales laborales definitivos.
                </p>
            </div>
            <form method="GET" class="flex items-end gap-2">
                <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Ámbito
                    <select name="store_id" class="mt-1 block rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" onchange="this.form.submit()">
                        <option value="">Empresa (general)</option>
                        @foreach($stores as $store)
                            <option value="{{ $store->id }}" @selected((int) $selectedStoreId === (int) $store->id)>{{ $store->name }}</option>
                        @endforeach
                    </select>
                </label>
            </form>
        </div>
        <p class="mt-2 text-xs text-slate-500">
            Ámbito activo:
            <strong class="text-slate-700 dark:text-slate-200">
                @if($resolved['scope'] === 'store') Establecimiento @elseif($resolved['scope'] === 'company') Empresa @else Predeterminado seguro @endif
            </strong>
            @if($resolved['version']) · versión {{ $resolved['version'] }} @endif
        </p>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
            <ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="POST" action="{{ route('settings.workforce.time-control.update') }}" class="rounded-2xl bg-white dark:bg-slate-800 p-5 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-5">
        @csrf
        <input type="hidden" name="store_id" value="{{ $selectedStoreId }}">

        <div>
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Propuestas de cómputo</h2>
            <p class="text-xs text-slate-500 mt-1">Solo generan propuestas administrativas editables en Validación.</p>
            <div class="mt-3 grid grid-cols-1 md:grid-cols-2 gap-3">
                @foreach([
                    'early_arrival' => 'Llegada anticipada',
                    'late_arrival' => 'Llegada tardía',
                    'early_departure' => 'Salida anticipada',
                    'late_departure' => 'Salida tardía',
                ] as $key => $label)
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                        {{ $label }}
                        <select name="{{ $key }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" @disabled(! $canEdit)>
                            @foreach($sources as $value => $text)
                                <option value="{{ $value }}" @selected(($rules[$key] ?? '') === $value)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
            </div>
        </div>

        <div>
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Tolerancias de propuesta Validado</h2>
            <p class="text-xs text-slate-500 mt-1">
                Clasifican si una diferencia está «dentro» o «fuera» de tolerancia al proponer la columna Validado.
                No modifican la hora fichada ni sustituyen los
                <a href="{{ route('settings.workforce.labor-policies') }}" class="font-medium text-[#1F8F84] hover:underline">avisos de puntualidad de Políticas laborales</a>
                (concepto distinto, no sincronizado).
            </p>
            <div class="mt-3 grid grid-cols-2 md:grid-cols-4 gap-3">
                @foreach([
                    'tolerance_early_arrival_minutes' => 'Llegada anticipada',
                    'tolerance_late_arrival_minutes' => 'Llegada tardía',
                    'tolerance_early_departure_minutes' => 'Salida anticipada',
                    'tolerance_late_departure_minutes' => 'Salida tardía',
                ] as $key => $label)
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                        {{ $label }} (min)
                        <input type="number" min="0" max="120" name="{{ $key }}" value="{{ old($key, $rules[$key] ?? 5) }}"
                               class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" @disabled(! $canEdit)>
                    </label>
                @endforeach
            </div>
        </div>

        <div>
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Redondeo (simulación)</h2>
            <p class="text-xs text-slate-500 mt-1">No se aplica a registros originales ni a totales definitivos. Solo informativo.</p>
            <div class="mt-3 flex flex-wrap gap-2">
                @foreach([0 => 'Desactivado', 5 => '5 min', 10 => '10 min', 15 => '15 min'] as $mins => $label)
                    <label class="inline-flex items-center gap-2 rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm @if(! $canEdit) opacity-70 @endif">
                        <input type="radio" name="rounding_minutes" value="{{ $mins }}" @checked((int)($rules['rounding_minutes'] ?? 0) === $mins) @disabled(! $canEdit)>
                        {{ $label }}
                    </label>
                @endforeach
            </div>
            <p class="mt-2 text-xs text-slate-500">Método: redondeo al múltiplo más cercano (p. ej. 10:03 → 10:05 con 5 min).</p>
        </div>

        <div class="rounded-xl border border-dashed border-slate-300 dark:border-slate-600 bg-slate-50 dark:bg-slate-900/40 p-4">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Descansos (preparación Fase 4.4)</h2>
            <p class="mt-1 text-xs text-slate-500">
                Estructura reservada: previstos · registrados · computables · diferencias.
                No se descuenta automáticamente una pausa no acreditada como no computable.
            </p>
            <p class="mt-2 text-xs font-medium text-slate-600 dark:text-slate-300">Modo actual: solo preparación (sin efecto en cómputo).</p>
        </div>

        @if($canEdit)
            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                Nota de cambio (auditoría)
                <input type="text" name="change_notes" maxlength="500" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" placeholder="Motivo del cambio…">
            </label>
            <div class="flex justify-end">
                <button type="submit" class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Publicar nueva versión</button>
            </div>
        @endif
    </form>

    <section class="rounded-2xl bg-white dark:bg-slate-800 p-5 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        <div>
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Simulador</h2>
            <p class="text-xs text-slate-500">Datos ficticios. No registra fichajes ni modifica jornadas.</p>
        </div>
        <form method="GET" action="{{ route('settings.workforce.time-control') }}" class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">
            @if($selectedStoreId)<input type="hidden" name="store_id" value="{{ $selectedStoreId }}">@endif
            <label class="text-xs font-semibold">Entrada planificada
                <input type="time" name="sim_planned_in" value="{{ $simulation['inputs']['planned_in'] }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="text-xs font-semibold">Salida planificada
                <input type="time" name="sim_planned_out" value="{{ $simulation['inputs']['planned_out'] }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="text-xs font-semibold">Entrada fichada
                <input type="time" name="sim_punched_in" value="{{ $simulation['inputs']['punched_in'] }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="text-xs font-semibold">Salida fichada
                <input type="time" name="sim_punched_out" value="{{ $simulation['inputs']['punched_out'] }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="text-xs font-semibold">Establecimiento
                <select name="sim_store_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                    <option value="">Empresa</option>
                    @foreach($stores as $store)
                        <option value="{{ $store->id }}" @selected((int)($simulation['inputs']['store_id'] ?? 0) === (int)$store->id)>{{ $store->name }}</option>
                    @endforeach
                </select>
            </label>
            <div class="flex items-end">
                <button type="submit" class="w-full rounded-xl bg-[#224D5F] px-3 py-2 text-sm font-semibold text-white">Simular</button>
            </div>
        </form>

        @php $sim = $simulation['result']; $int = $sim['intervals'][0] ?? null; @endphp
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-4 space-y-1">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Configuración aplicable</p>
                <p>Ámbito: <strong>{{ $simulation['resolved']['scope'] }}</strong>@if($simulation['resolved']['version']) · v{{ $simulation['resolved']['version'] }}@endif</p>
                <p class="text-xs text-slate-500">Entrada: {{ $sim['meta']['entry_rule'] ?? '—' }} → {{ $sim['meta']['entry_source'] ?? '—' }}</p>
                <p class="text-xs text-slate-500">Salida: {{ $sim['meta']['exit_rule'] ?? '—' }} → {{ $sim['meta']['exit_source'] ?? '—' }}</p>
            </div>
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-4 space-y-1">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Propuesta</p>
                @if($int)
                    <p class="text-lg font-semibold text-[#224D5F] dark:text-teal-300">
                        {{ \App\Support\Workforce\WorkforceDateTime::formatLocal($int['start'] ?? null, 'H:i') }}
                        –
                        {{ \App\Support\Workforce\WorkforceDateTime::formatLocal($int['end'] ?? null, 'H:i') }}
                    </p>
                @else
                    <p class="text-slate-500">Sin propuesta automática</p>
                @endif
                <p>Revisión manual: <strong>{{ $sim['requires_manual'] ? 'Sí' : 'No' }}</strong></p>
                <p>Difiere del fichaje: <strong>{{ $sim['differs_from_effective'] ? 'Sí' : 'No' }}</strong></p>
            </div>
        </div>
        @if(!empty($sim['warnings']))
            <ul class="text-xs text-amber-700 dark:text-amber-300 list-disc pl-5">
                @foreach($sim['warnings'] as $w)<li>{{ $w }}</li>@endforeach
            </ul>
        @endif
    </section>

    @if($history->isNotEmpty())
    <section class="rounded-2xl bg-white dark:bg-slate-800 p-5 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-3">Historial de versiones</h2>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-xs text-slate-500">
                    <tr>
                        <th class="py-2 pr-3">Versión</th>
                        <th class="py-2 pr-3">Vigencia</th>
                        <th class="py-2 pr-3">Estado</th>
                        <th class="py-2">Notas</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @foreach($history as $row)
                        <tr>
                            <td class="py-2 pr-3 font-semibold">v{{ $row->version }}</td>
                            <td class="py-2 pr-3 text-xs">{{ optional($row->effective_from)->timezone('Europe/Madrid')->format('d/m/Y H:i') }}
                                @if($row->effective_to) → {{ $row->effective_to->timezone('Europe/Madrid')->format('d/m/Y H:i') }} @else → vigente @endif
                            </td>
                            <td class="py-2 pr-3">{{ $row->is_active ? 'Activa' : 'Histórica' }}</td>
                            <td class="py-2 text-xs text-slate-500">{{ $row->change_notes ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif
</div>
@endsection

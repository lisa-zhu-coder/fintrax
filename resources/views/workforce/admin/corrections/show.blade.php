@extends('layouts.app')

@section('title', 'Detalle de corrección')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    $tz = $workday->timezone ?: 'Europe/Madrid';
    $returnContext = $returnContext ?? null;
    $validationBackUrl = $returnContext ? TimeControlNav::validationReturnUrl($returnContext) : null;
    $typeLabels = [
        'clock_in' => 'Entrada',
        'break_start' => 'Inicio descanso',
        'break_end' => 'Regreso',
        'clock_out' => 'Salida',
    ];
@endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
            <span class="mx-1">/</span>
            <a href="{{ route('workforce.corrections.index') }}" class="hover:text-brand-600">Incidencias</a>
            <span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">#{{ $correction->id }}</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ $correction->actionLabel() }}</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    {{ $correction->employee?->full_name }} · {{ $correction->store?->name }}
                </p>
            </div>
            <span @class([
                'rounded-full px-3 py-1 text-xs font-semibold',
                'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' => $correction->status === 'pending',
                'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' => $correction->status === 'approved',
                'bg-rose-50 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300' => $correction->status === 'rejected',
            ])>{{ $correction->statusLabel() }}</span>
        </div>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">{{ session('status') }}</div>
    @endif

    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200 ring-1 ring-rose-100 dark:ring-rose-800">
            <ul class="list-disc pl-5 space-y-1">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Solicitud</h2>
            <dl class="grid grid-cols-1 gap-2 text-sm">
                <div><dt class="text-xs text-slate-500">Motivo</dt><dd class="text-slate-800 dark:text-slate-200">{{ $correction->reason }}</dd></div>
                @if($correction->notes)
                    <div><dt class="text-xs text-slate-500">Observaciones</dt><dd class="text-slate-800 dark:text-slate-200">{{ $correction->notes }}</dd></div>
                @endif
                <div><dt class="text-xs text-slate-500">Solicitante</dt><dd>{{ $correction->requester?->name ?? '—' }} · {{ $correction->created_at?->timezone($tz)->format('d/m/Y H:i') }}</dd></div>
                @if($correction->punch_event_id)
                    <div><dt class="text-xs text-slate-500">Evento original</dt>
                        <dd>#{{ $correction->punch_event_id }} · {{ $typeLabels[$correction->original_type] ?? $correction->original_type }} · {{ $correction->original_origin_recorded_at?->timezone($tz)->format('d/m/Y H:i:s') }}</dd>
                    </div>
                @else
                    <div><dt class="text-xs text-slate-500">Vinculación</dt><dd>Fichaje omitido (sin evento original)</dd></div>
                @endif
                @if($correction->corrected_type || $correction->corrected_origin_recorded_at)
                    <div><dt class="text-xs text-slate-500">Propuesto</dt>
                        <dd>{{ $typeLabels[$correction->corrected_type] ?? $correction->corrected_type ?? '—' }}
                            @if($correction->corrected_origin_recorded_at)
                                · {{ $correction->corrected_origin_recorded_at->timezone($tz)->format('d/m/Y H:i:s') }}
                            @endif
                        </dd>
                    </div>
                @endif
                @if($correction->reviewed_at)
                    <div><dt class="text-xs text-slate-500">Resolución</dt>
                        <dd>{{ $correction->reviewer?->name ?? '—' }} · {{ $correction->reviewed_at->timezone($tz)->format('d/m/Y H:i') }}</dd>
                    </div>
                    @if($correction->resolution_notes)
                        <div><dt class="text-xs text-slate-500">Notas de resolución</dt><dd>{{ $correction->resolution_notes }}</dd></div>
                    @endif
                @endif
            </dl>
        </div>

        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Comparación de horas</h2>
            <div class="grid grid-cols-2 gap-3 text-sm">
                <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3">
                    <p class="text-xs font-semibold uppercase text-slate-500">Antes</p>
                    <p class="mt-1 text-xl font-bold tabular-nums text-slate-900 dark:text-slate-100">{{ $before['effective_summary']['worked_hours_label'] }}</p>
                    <p class="text-[11px] text-slate-500">{{ $before['hours_consolidated'] ? 'secuencia corregida' : 'provisionales' }}</p>
                </div>
                <div class="rounded-xl bg-brand-50/60 dark:bg-brand-900/20 p-3">
                    <p class="text-xs font-semibold uppercase text-slate-500">{{ $correction->isPending() ? 'Si se aprueba' : 'Después' }}</p>
                    <p class="mt-1 text-xl font-bold tabular-nums text-brand-700 dark:text-brand-400">{{ $after['effective_summary']['worked_hours_label'] }}</p>
                    <p class="text-[11px] text-slate-500">{{ $after['hours_consolidated'] ? 'secuencia corregida' : 'provisionales' }}</p>
                </div>
            </div>
            <p class="text-[11px] text-slate-500">La política definitiva de trabajo efectivo (descansos) se define en la Fase 4.4. Esta capa no escribe en horas extras ni nóminas.</p>
            @unless($after['sequence_valid'])
                <p class="text-sm text-rose-600 dark:text-rose-300">Secuencia resultante inválida: {{ $after['sequence_error'] }}</p>
            @endunless
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <div class="border-b border-slate-100 dark:border-slate-700 px-4 py-3">
                <h2 class="text-sm font-semibold">Secuencia efectiva actual</h2>
            </div>
            <ul class="divide-y divide-slate-100 dark:divide-slate-700 text-sm">
                @foreach(collect($before['effective_events'])->where('voided', false) as $ev)
                    <li class="px-4 py-2 flex justify-between gap-2">
                        <span>{{ $typeLabels[$ev['type']] ?? $ev['type'] }}</span>
                        <span class="tabular-nums text-slate-500">{{ $ev['at']->timezone($tz)->format('d/m/Y H:i') }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
        <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <div class="border-b border-slate-100 dark:border-slate-700 px-4 py-3">
                <h2 class="text-sm font-semibold">{{ $correction->isPending() ? 'Secuencia si se aprueba' : 'Secuencia tras resolución' }}</h2>
            </div>
            <ul class="divide-y divide-slate-100 dark:divide-slate-700 text-sm">
                @foreach(collect($after['effective_events'])->where('voided', false) as $ev)
                    <li class="px-4 py-2 flex justify-between gap-2">
                        <span>
                            {{ $typeLabels[$ev['type']] ?? $ev['type'] }}
                            @if($ev['is_virtual'] ?? false)
                                <span class="ml-1 text-[10px] font-semibold uppercase text-brand-600">nuevo</span>
                            @endif
                            @if(($ev['source'] ?? '') === 'amend')
                                <span class="ml-1 text-[10px] font-semibold uppercase text-amber-600">corregido</span>
                            @endif
                        </span>
                        <span class="tabular-nums text-slate-500">{{ $ev['at']->timezone($tz)->format('d/m/Y H:i') }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>

    @if($canReview)
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Resolver solicitud</h2>
            <p class="text-xs text-slate-500">No se modifican los eventos originales. La aprobación actualiza solo la capa efectiva.</p>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Observaciones de resolución (opcional)</span>
                <textarea rows="2" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" id="resolution_notes"></textarea>
            </label>
            <div class="flex flex-wrap gap-2">
                <form id="approve-form" method="POST" action="{{ route('workforce.corrections.approve', $correction) }}" class="inline">
                    @csrf
                    <input type="hidden" name="resolution_notes" id="approve_notes">
                    <button type="submit" class="rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700" onclick="document.getElementById('approve_notes').value=document.getElementById('resolution_notes').value">Aprobar</button>
                </form>
                <form method="POST" action="{{ route('workforce.corrections.reject', $correction) }}" class="inline">
                    @csrf
                    <input type="hidden" name="resolution_notes" id="reject_notes">
                    <button type="submit" class="rounded-xl bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700" onclick="document.getElementById('reject_notes').value=document.getElementById('resolution_notes').value">Rechazar</button>
                </form>
            </div>
        </div>
    @elseif($canSoleSelfReview ?? false)
        <div class="rounded-2xl bg-amber-50 dark:bg-amber-950/30 p-4 shadow-soft ring-1 ring-amber-200 dark:ring-amber-900/50 space-y-3">
            <h2 class="text-sm font-semibold text-amber-900 dark:text-amber-200">Aprobación excepcional (revisor único)</h2>
            <p class="text-xs text-amber-800 dark:text-amber-200/90">
                Eres el único usuario autorizado a corregir en esta empresa. La autoaprobación silenciosa no está permitida:
                debes confirmar explícitamente y dejar constancia en las notas de resolución.
            </p>
            <label class="block">
                <span class="text-xs font-semibold text-amber-900 dark:text-amber-200">Motivo de resolución (obligatorio, ≥ 15 caracteres)</span>
                <textarea rows="3" class="mt-1 w-full rounded-xl border border-amber-200 dark:border-amber-800 bg-white dark:bg-slate-800 px-3 py-2 text-sm" id="sole_resolution_notes" required></textarea>
            </label>
            <label class="flex items-start gap-2 text-sm text-amber-900 dark:text-amber-100">
                <input type="checkbox" id="sole_confirm" class="mt-1 rounded border-amber-300 text-brand-600 focus:ring-brand-500">
                <span>Confirmo que no hay otro revisor disponible y asumo la aprobación excepcional de esta solicitud.</span>
            </label>
            <form method="POST" action="{{ route('workforce.corrections.approve', $correction) }}" id="sole-approve-form">
                @csrf
                <input type="hidden" name="resolution_notes" id="sole_notes_field">
                <input type="hidden" name="confirm_sole_reviewer" value="0" id="sole_confirm_field">
                <button type="submit" class="rounded-xl bg-amber-700 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-800"
                    onclick="
                        if (!document.getElementById('sole_confirm').checked) { event.preventDefault(); alert('Debes confirmar explícitamente la aprobación excepcional.'); return; }
                        const notes = document.getElementById('sole_resolution_notes').value.trim();
                        if (notes.length < 15) { event.preventDefault(); alert('El motivo de resolución debe tener al menos 15 caracteres.'); return; }
                        document.getElementById('sole_notes_field').value = notes;
                        document.getElementById('sole_confirm_field').value = '1';
                    ">Aprobar con confirmación excepcional</button>
            </form>
        </div>
    @elseif($correction->isPending())
        <p class="text-sm text-amber-700 dark:text-amber-300">Pendiente de otro revisor (no puedes aprobar tu propia solicitud de forma silenciosa).</p>
    @endif

    <div class="flex flex-wrap gap-2">
        @if($validationBackUrl)
            <a href="{{ $validationBackUrl }}" class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Volver a validación</a>
        @endif
        <a href="{{ route('workforce.workdays.show', $workday) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200">Ver jornada</a>
        <a href="{{ route('workforce.corrections.index', ['store_id' => $correction->store_id, 'employee_id' => $correction->employee_id]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200">Listado de incidencias</a>
    </div>
</div>
@endsection

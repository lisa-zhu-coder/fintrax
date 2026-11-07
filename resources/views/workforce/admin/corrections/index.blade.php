@extends('layouts.app')

@section('title', 'Control horario · Incidencias')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    use App\Workforce\CorrectionStatus;
    $tabContext = [
        'store_id' => $filters['store_id'] ?? null,
        'employee_id' => $filters['employee_id'] ?? null,
        'date_from' => $filters['date_from'] ?? null,
        'date_to' => $filters['date_to'] ?? null,
        'status' => $filters['status'] ?? null,
    ];
@endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
                    <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
                    <span class="mx-1">/</span>
                    <span class="text-slate-700 dark:text-slate-300">Incidencias</span>
                </nav>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Control horario</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">Solicitudes auditadas. Los eventos originales nunca se sobrescriben.</p>
                @if(($pendingCount ?? 0) > 0)
                    <p class="mt-1 text-xs font-semibold text-orange-700 dark:text-orange-300">{{ $pendingCount }} pendiente(s) de revisión</p>
                @endif
            </div>
        </div>
        @include('workforce.admin.time-control._tabs', [
            'activeTab' => TimeControlNav::TAB_INCIDENTS,
            'tabContext' => $tabContext,
            'pendingIncidentsBadge' => $pendingCount ?? null,
        ])
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">{{ session('status') }}</div>
    @endif

    <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <form method="GET" action="{{ route('workforce.corrections.index') }}" class="grid grid-cols-1 gap-3 md:grid-cols-3 lg:grid-cols-5">
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Establecimiento</span>
                <select name="store_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                    <option value="">Todos</option>
                    @foreach($stores as $store)
                        <option value="{{ $store->id }}" @selected((string)($filters['store_id'] ?? '') === (string)$store->id)>{{ $store->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Empleado</span>
                <select name="employee_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                    <option value="">Todos</option>
                    @foreach($employees as $employee)
                        <option value="{{ $employee->id }}" @selected((string)($filters['employee_id'] ?? '') === (string)$employee->id)>{{ $employee->full_name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Desde</span>
                <input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100"/>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Hasta</span>
                <input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100"/>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Estado</span>
                <select name="status" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                    <option value="">Todos</option>
                    @foreach(CorrectionStatus::all() as $st)
                        <option value="{{ $st }}" @selected(($filters['status'] ?? '') === $st)>{{ CorrectionStatus::label($st) }}</option>
                    @endforeach
                </select>
            </label>
            <div class="md:col-span-3 lg:col-span-5 flex items-end gap-2">
                <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Filtrar</button>
                <a href="{{ route('workforce.corrections.index') }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200">Limpiar</a>
            </div>
        </form>
    </div>

    <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">Fecha</th>
                    <th class="px-4 py-3">Empleado</th>
                    <th class="px-4 py-3">Establecimiento</th>
                    <th class="px-4 py-3">Tipo</th>
                    <th class="px-4 py-3">Estado</th>
                    <th class="px-4 py-3">Solicitante</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                @forelse($corrections as $correction)
                    <tr class="text-slate-800 dark:text-slate-200">
                        <td class="px-4 py-3 tabular-nums">{{ $correction->created_at?->timezone('Europe/Madrid')->format('d/m/Y H:i') }}</td>
                        <td class="px-4 py-3 font-medium">{{ $correction->employee?->full_name ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $correction->store?->name ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $correction->actionLabel() }}</td>
                        <td class="px-4 py-3">
                            <span @class([
                                'rounded-full px-2 py-0.5 text-xs font-semibold',
                                'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' => $correction->status === 'pending',
                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' => $correction->status === 'approved',
                                'bg-rose-50 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300' => $correction->status === 'rejected',
                            ])>{{ $correction->statusLabel() }}</span>
                        </td>
                        <td class="px-4 py-3">{{ $correction->requester?->name ?? '—' }}</td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route('workforce.corrections.show', $correction) }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 dark:text-brand-400 hover:underline">
                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8Z"/><circle cx="12" cy="12" r="3"/></svg>
                                Ver
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">No hay correcciones con estos filtros.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>
        {{ $corrections->links() }}
    </div>
</div>
@endsection

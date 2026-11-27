@extends('layouts.app')

@section('title', 'Bolsa de horas')

@section('content')
@php
    $fmtHours = function (?int $seconds): string {
        if ($seconds === null) {
            return '—';
        }
        $sign = $seconds < 0 ? '-' : '';
        $abs = abs($seconds);
        $h = intdiv($abs, 3600);
        $m = intdiv($abs % 3600, 60);

        return sprintf('%s%d:%02d', $sign, $h, $m);
    };
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <span>RR.HH.</span><span class="mx-1">/</span>
            <span>Horas y compensaciones</span><span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">Bolsa de horas</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Bolsa de horas</h1>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    Saldo disponible y compensación ya programada en los horarios. Aquí solo aparecen las horas que todavía necesitan una decisión.
                </p>
            </div>
        </div>

        <form method="GET" action="{{ route('workforce.hour-bank.index') }}" class="mt-4 flex flex-wrap items-end gap-3">
            <div>
                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">Establecimiento</label>
                <select name="store_id" class="rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm text-slate-900 dark:text-slate-100 ring-1 ring-slate-200 dark:ring-slate-600">
                    <option value="">Todos</option>
                    @foreach($stores as $store)
                        <option value="{{ $store->id }}" @selected((int) $storeId === (int) $store->id)>{{ $store->name }}</option>
                    @endforeach
                </select>
            </div>
            <label class="inline-flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300 pb-2">
                <input type="checkbox" name="all" value="1" @checked($showAll) class="rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]">
                Incluir sin saldo
            </label>
            <button class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Ver</button>
        </form>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">
            {{ session('status') }}
        </div>
    @endif

    @php
        $showPending = $rows->contains(fn (array $row) => (int) ($row['pending_seconds'] ?? 0) > 0);
        $columnCount = $showPending ? 5 : 4;
    @endphp
    <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Empleada</th>
                        <th class="px-4 py-3 font-medium">Horas disponibles</th>
                        <th class="px-4 py-3 font-medium">Compensación programada</th>
                        @if($showPending)
                            <th class="px-4 py-3 font-medium">Pendientes de revisar</th>
                        @endif
                        <th class="px-4 py-3 font-medium">Historial</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($rows as $row)
                        <tr class="text-slate-800 dark:text-slate-100">
                            <td class="px-4 py-3 font-medium">{{ $row['employee']->full_name }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($row['balance']['available_seconds']) }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($row['balance']['reserved_seconds']) }}</td>
                            @if($showPending)
                                <td class="px-4 py-3 tabular-nums {{ ($row['pending_seconds'] ?? 0) > 0 ? 'text-amber-700 dark:text-amber-300' : '' }}">
                                    {{ ($row['pending_seconds'] ?? 0) > 0 ? $fmtHours($row['pending_seconds']) : '—' }}
                                </td>
                            @endif
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route('workforce.hour-bank.show', $row['employee']) }}" class="text-[#25AD9F] font-medium hover:underline">Ver</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $columnCount }}" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">
                                No hay empleados visibles para este filtro.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection

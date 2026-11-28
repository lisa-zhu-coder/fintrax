@extends('layouts.app')

@section('title', 'Plantillas de turno')

@section('content')
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500"><a href="{{ route('workforce.schedules.index') }}" class="hover:text-brand-600">Horarios</a> / Plantillas</nav>
        <h1 class="text-lg font-semibold">Plantillas reutilizables</h1>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">{{ session('status') }}</div>
    @endif

    <form method="POST" action="{{ route('workforce.schedule-templates.store') }}" class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
        @csrf
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <label class="text-xs font-semibold">Nombre
                <input name="name" required class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="text-xs font-semibold">Establecimiento
                <select name="store_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                    <option value="">Todas</option>
                    @foreach($stores as $store)
                        <option value="{{ $store->id }}">{{ $store->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold">Puesto
                <select name="schedule_role_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                    <option value="">—</option>
                    @foreach($roles as $role)
                        <option value="{{ $role->id }}">{{ $role->name }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-2">
            <label class="text-xs font-semibold">Inicio
                <input type="time" name="slots[0][starts_at]" required class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="text-xs font-semibold">Fin
                <input type="time" name="slots[0][ends_at]" required class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="text-xs font-semibold flex items-end gap-2 pb-2">
                <input type="checkbox" name="slots[0][ends_next_day]" value="1"> Termina día siguiente
            </label>
            <label class="text-xs font-semibold">Descanso (min)
                <input type="number" name="planned_break_minutes" value="0" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
        </div>
        <button class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white">Crear plantilla</button>
    </form>

    <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900/40 text-xs uppercase text-slate-500">
                <tr><th class="px-4 py-3 text-left">Nombre</th><th class="px-4 py-3">Franjas</th><th class="px-4 py-3">Puesto</th><th class="px-4 py-3"></th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                @forelse($templates as $tpl)
                    <tr>
                        <td class="px-4 py-3 font-medium">{{ $tpl->name }}</td>
                        <td class="px-4 py-3 tabular-nums">
                            @foreach($tpl->slots as $slot)
                                {{ substr((string)$slot->starts_at,0,5) }}–{{ substr((string)$slot->ends_at,0,5) }}{{ $slot->ends_next_day ? ' (+1)' : '' }}@if(!$loop->last), @endif
                            @endforeach
                        </td>
                        <td class="px-4 py-3">{{ $tpl->role?->name ?? '—' }}</td>
                        <td class="px-4 py-3 text-right">
                            <form method="POST" action="{{ route('workforce.schedule-templates.destroy', $tpl) }}" onsubmit="return confirm('¿Archivar?');">
                                @csrf @method('DELETE')
                                <button class="text-rose-600 font-semibold">Archivar</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-slate-500">Sin plantillas.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

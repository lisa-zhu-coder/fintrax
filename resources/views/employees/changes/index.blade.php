@extends('layouts.app')

@section('title', 'Solicitudes de empleados')

@section('content')
<div class="space-y-6">
    @if(session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('status') }}</div>
    @endif
    <header class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold">Solicitudes de empleados</h1>
                <div class="mt-2 flex gap-1">
                    @foreach(['pending' => 'Pendientes', 'approved' => 'Aprobadas', 'rejected' => 'Rechazadas'] as $value => $label)
                        <a href="{{ route('employees.changes.index', array_merge(request()->except('status'), ['status' => $value])) }}" class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $filters['status'] === $value ? 'bg-brand-100 text-brand-800' : 'text-slate-600 hover:bg-slate-100' }}">{{ $label }}</a>
                    @endforeach
                </div>
            </div>
            @if($canListUncovered)
                <a href="{{ route('employees.changes.uncovered') }}" class="text-sm font-semibold text-brand-700 hover:text-brand-800">Solicitudes sin revisor</a>
            @endif
        </div>
    </header>

    <div class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <form method="GET" action="{{ route('employees.changes.index') }}" class="flex flex-wrap items-end gap-3">
            <input type="hidden" name="status" value="{{ $filters['status'] }}">
            <label class="block">
                <span class="text-xs font-semibold text-slate-600">Empleado</span>
                <input type="search" name="q" value="{{ $filters['q'] }}" maxlength="80" class="mt-1 block w-full min-w-[180px] rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-600">Tipo de dato</span>
                <select name="field" class="mt-1 block w-full min-w-[180px] rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                    <option value="">Todos</option>
                    @foreach($fields as $field)
                        <option value="{{ $field['key'] }}" @selected($filters['field'] === $field['key'])>{{ $field['label'] }}</option>
                    @endforeach
                </select>
            </label>
            @if($stores !== [])
                <label class="block">
                    <span class="text-xs font-semibold text-slate-600">Establecimiento</span>
                    <select name="store_id" class="mt-1 block w-full min-w-[180px] rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                        <option value="">Todos</option>
                        @foreach($stores as $store)
                            <option value="{{ $store['id'] }}" @selected($filters['store_id'] === $store['id'])>{{ $store['name'] }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Filtrar</button>
        </form>
    </div>

    <div class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <div class="overflow-x-auto">
            <table class="min-w-full text-left text-sm">
                <thead class="text-xs uppercase text-slate-500">
                    <tr>
                        <th class="px-3 py-2">Empleado</th>
                        <th class="px-3 py-2">Dato solicitado</th>
                        <th class="px-3 py-2">Fecha</th>
                        <th class="px-3 py-2">Estado</th>
                        <th class="px-3 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($rows as $row)
                        <tr class="hover:bg-slate-50">
                            <td class="px-3 py-2 font-medium">{{ $row['employee'] }}</td>
                            <td class="px-3 py-2">{{ $row['label'] }}</td>
                            <td class="px-3 py-2">{{ $row['date'] }}</td>
                            <td class="px-3 py-2">
                                @include('employees.changes._status', ['status' => $row['status'], 'label' => $row['status_label']])
                            </td>
                            <td class="px-3 py-2 text-right">
                                <a href="{{ route('employees.changes.show', $row['id']) }}" class="inline-flex items-center whitespace-nowrap rounded-lg border border-brand-200 bg-brand-50/70 px-2.5 py-1 text-sm font-semibold text-brand-700 hover:bg-brand-100">Revisar</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-3 py-6 text-slate-500">No hay solicitudes en este filtro.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

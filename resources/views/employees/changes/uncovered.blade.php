@extends('layouts.app')

@section('title', 'Solicitudes sin revisor')

@section('content')
<div class="space-y-6">
    <a href="{{ route('employees.changes.index') }}" class="text-sm font-semibold text-brand-700">Volver a solicitudes</a>
    <header class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <h1 class="text-lg font-semibold">Solicitudes sin revisor</h1>
        <p class="mt-2 text-sm text-slate-600">Estas solicitudes pendientes no tienen a nadie autorizado para revisarlas. Los permisos se asignan en Roles.</p>
        <a href="{{ route('roles.index') }}" class="mt-3 inline-flex text-sm font-semibold text-brand-700">Abrir roles</a>
    </header>
    <div class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <div class="overflow-x-auto">
            <table class="min-w-full text-left text-sm">
                <thead class="text-xs uppercase text-slate-500">
                    <tr>
                        <th class="px-3 py-2">Empleado</th>
                        <th class="px-3 py-2">Tipo de solicitud</th>
                        <th class="px-3 py-2">Fecha</th>
                        <th class="px-3 py-2">Estado</th>
                        <th class="px-3 py-2">Revisión</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($rows as $row)
                        <tr>
                            <td class="px-3 py-2 font-medium">{{ $row['employee'] }}</td>
                            <td class="px-3 py-2">{{ $row['label'] }}</td>
                            <td class="px-3 py-2">{{ $row['date'] }}</td>
                            <td class="px-3 py-2">Pendiente</td>
                            <td class="px-3 py-2">Falta un revisor autorizado</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-3 py-6 text-slate-500">No hay solicitudes pendientes sin revisor.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

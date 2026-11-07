@extends('layouts.app')

@section('title', 'Ajustes · Tipos de ausencia')

@section('content')
@php $canEdit = auth()->user()->hasPermission('settings.workforce_absence_types.edit'); @endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        @include('partials.settings-section-tabs', ['group' => 'hr'])
        <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Tipos de ausencia</h1>
        <p class="text-sm text-slate-500 dark:text-slate-400">Catálogo laboral existente. En Horarios y turnos siguen mostrándose en gris. No es un sistema paralelo de vacaciones.</p>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">{{ session('status') }}</div>
    @endif

    <div class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">Nombre</th>
                    <th class="px-4 py-3">Código</th>
                    <th class="px-4 py-3">Categoría</th>
                    <th class="px-4 py-3">Activo</th>
                    <th class="px-4 py-3">Orden</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                @foreach($types as $type)
                    <tr>
                        <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">{{ $type->name }}</td>
                        <td class="px-4 py-3 font-mono text-xs text-slate-500">{{ $type->code }}</td>
                        <td class="px-4 py-3 text-xs">{{ $type->legal_category }}</td>
                        <td class="px-4 py-3" colspan="3">
                            @if($canEdit)
                                <form method="POST" action="{{ route('settings.workforce.absence-types.update', $type) }}" class="flex flex-wrap items-center gap-3">
                                    @csrf
                                    @method('PUT')
                                    <label class="inline-flex items-center gap-2 text-xs">
                                        <input type="checkbox" name="is_active" value="1" @checked($type->is_active)> Activo
                                    </label>
                                    <label class="inline-flex items-center gap-1 text-xs">
                                        Orden
                                        <input type="number" name="sort_order" value="{{ $type->sort_order }}" class="w-16 rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2 py-1">
                                    </label>
                                    @if($type->company_id)
                                        <label class="inline-flex items-center gap-2 text-xs">
                                            <input type="checkbox" name="requires_approval" value="1" @checked($type->requires_approval)> Aprobación
                                        </label>
                                        <label class="inline-flex items-center gap-2 text-xs">
                                            <input type="checkbox" name="requires_documentation" value="1" @checked($type->requires_documentation)> Documentación
                                        </label>
                                    @endif
                                    <button type="submit" class="rounded-lg bg-[#25AD9F] px-3 py-1.5 text-xs font-semibold text-white">Guardar</button>
                                </form>
                            @else
                                <span class="text-xs">{{ $type->is_active ? 'Activo' : 'Inactivo' }} · orden {{ $type->sort_order }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection

@extends('layouts.app')

@section('title', 'Configurar puestos')

@section('content')
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500"><a href="{{ route('workforce.schedules.index') }}" class="hover:text-brand-600">Horarios</a> / Puestos</nav>
        <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Puestos de planificación</h1>
        <p class="text-sm text-slate-500">Independientes del puesto contractual. Eliges el color que verás en cada turno.</p>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
            <ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="POST" action="{{ route('workforce.schedule-roles.store') }}" class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3" id="role-create-form">
        @csrf
        <h2 class="text-sm font-semibold">Nuevo puesto</h2>
        <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
            <label class="text-xs font-semibold md:col-span-2">Nombre
                <input name="name" required class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="text-xs font-semibold">Color
                <input type="color" name="color" id="new-role-color" value="#25AD9F" class="mt-1 h-10 w-full rounded-xl border border-slate-200 dark:border-slate-600 cursor-pointer">
            </label>
            <label class="text-xs font-semibold">Orden
                <input type="number" name="sort_order" value="0" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
        </div>
        <div class="flex flex-wrap gap-2 items-center">
            <span class="text-[11px] text-slate-500">Presets:</span>
            @foreach($presetColors as $c)
                <button type="button" class="h-7 w-7 rounded-full ring-1 ring-slate-200 dark:ring-slate-600" style="background:{{ $c }}" onclick="document.getElementById('new-role-color').value='{{ $c }}'" title="{{ $c }}"></button>
            @endforeach
        </div>
        <fieldset>
            <legend class="text-xs font-semibold">Establecimientos (vacío = todos)</legend>
            <div class="mt-2 flex flex-wrap gap-3">
                @foreach($stores as $store)
                    <label class="text-sm flex items-center gap-1"><input type="checkbox" name="store_ids[]" value="{{ $store->id }}"> {{ $store->name }}</label>
                @endforeach
            </div>
        </fieldset>
        <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" checked> Activo</label>
        <button class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white">Crear</button>
    </form>

    <div class="space-y-3">
        @forelse($roles as $role)
            <form method="POST" action="{{ route('workforce.schedule-roles.update', $role) }}" class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
                @csrf @method('PUT')
                <div class="flex flex-wrap items-center gap-3">
                    <span class="inline-block h-8 w-8 rounded-lg ring-1 ring-black/10" style="background:{{ $role->color }}"></span>
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-3 flex-1">
                        <label class="text-xs font-semibold md:col-span-2">Nombre
                            <input name="name" value="{{ $role->name }}" required class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                        </label>
                        <label class="text-xs font-semibold">Color
                            <input type="color" name="color" id="role-color-{{ $role->id }}" value="{{ $role->color }}" class="mt-1 h-10 w-full rounded-xl border border-slate-200 dark:border-slate-600 cursor-pointer">
                        </label>
                        <label class="text-xs font-semibold">Orden
                            <input type="number" name="sort_order" value="{{ $role->sort_order }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                        </label>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    @foreach($presetColors as $c)
                        <button type="button" class="h-6 w-6 rounded-full ring-1 ring-slate-200" style="background:{{ $c }}" onclick="document.getElementById('role-color-{{ $role->id }}').value='{{ $c }}'"></button>
                    @endforeach
                </div>
                <div class="flex flex-wrap gap-3">
                    @foreach($stores as $store)
                        <label class="text-sm flex items-center gap-1">
                            <input type="checkbox" name="store_ids[]" value="{{ $store->id }}" @checked($role->stores->contains('id', $store->id))>
                            {{ $store->name }}
                        </label>
                    @endforeach
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" @checked($role->is_active)> Activo</label>
                    <button class="rounded-xl bg-brand-600 px-3 py-1.5 text-sm font-semibold text-white">Guardar</button>
                    <button form="destroy-role-{{ $role->id }}" class="rounded-xl border border-rose-200 text-rose-700 px-3 py-1.5 text-sm font-semibold" onclick="return confirm('¿Archivar puesto?');">Archivar</button>
                </div>
            </form>
            <form id="destroy-role-{{ $role->id }}" method="POST" action="{{ route('workforce.schedule-roles.destroy', $role) }}" class="hidden">
                @csrf @method('DELETE')
            </form>
        @empty
            <div class="rounded-2xl bg-white dark:bg-slate-800 p-8 text-center text-slate-500 shadow-soft">Sin puestos todavía.</div>
        @endforelse
    </div>
</div>
@endsection

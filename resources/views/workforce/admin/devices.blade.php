@extends('layouts.app')

@section('title', 'Control horario · Tablets')

@section('content')
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
                    <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
                    <span class="mx-1">/</span>
                    <span class="text-slate-700 dark:text-slate-300">Tablets</span>
                </nav>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Tablets de fichaje</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">Activa un iPad por establecimiento. El código solo se muestra una vez.</p>
            </div>
            <a href="{{ url('/workforce/terminal') }}" target="_blank" rel="noopener" class="rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-600">Abrir terminal</a>
        </div>
    </header>

    @if(session('activation_code'))
    <div class="rounded-2xl bg-emerald-50 dark:bg-emerald-900/30 p-4 ring-1 ring-emerald-100 dark:ring-emerald-800/50">
        <p class="text-sm font-semibold text-emerald-800 dark:text-emerald-200">Código para «{{ session('activation_device') }}»</p>
        <p class="mt-2 font-mono text-2xl font-bold tracking-widest text-emerald-900 dark:text-emerald-100">{{ session('activation_code') }}</p>
        <p class="mt-2 text-xs text-emerald-700 dark:text-emerald-300">Introdúcelo ahora en el iPad. No se volverá a mostrar completo.</p>
    </div>
    @endif

    <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <h2 class="mb-3 text-sm font-semibold text-slate-900 dark:text-slate-100">Nuevo terminal</h2>
        <form method="POST" action="{{ route('workforce.admin.devices.store') }}" class="grid grid-cols-1 gap-3 md:grid-cols-4">
            @csrf
            <label class="block md:col-span-2">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Establecimiento</span>
                <select name="store_id" required class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                    @foreach($stores as $store)
                        <option value="{{ $store->id }}">{{ $store->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Nombre</span>
                <input type="text" name="name" required maxlength="120" placeholder="iPad Caja" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm"/>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Tema</span>
                <select name="theme" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                    <option value="system">Sistema</option>
                    <option value="light">Día</option>
                    <option value="dark">Noche</option>
                </select>
            </label>
            <div class="md:col-span-4">
                <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Generar código de activación</button>
            </div>
        </form>
    </div>

    <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">Nombre</th>
                    <th class="px-4 py-3">Establecimiento</th>
                    <th class="px-4 py-3">Estado</th>
                    <th class="px-4 py-3">Tema</th>
                    <th class="px-4 py-3">Última sync</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                @forelse($devices as $device)
                <tr class="text-slate-800 dark:text-slate-200">
                    <td class="px-4 py-3 font-medium">{{ $device->name }}</td>
                    <td class="px-4 py-3">{{ $device->store?->name }}</td>
                    <td class="px-4 py-3">
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold
                            {{ $device->status === 'active' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' : ($device->status === 'revoked' ? 'bg-rose-50 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300' : 'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300') }}">
                            {{ $device->status }}
                        </span>
                    </td>
                    <td class="px-4 py-3">{{ $device->theme }}</td>
                    <td class="px-4 py-3 text-slate-500">{{ $device->last_synced_at?->format('d/m/Y H:i') ?: '—' }}</td>
                    <td class="px-4 py-3 text-right">
                        @if($device->status !== 'revoked')
                        <form method="POST" action="{{ route('workforce.admin.devices.revoke', $device->id) }}" onsubmit="return confirm('¿Revocar este terminal?');">
                            @csrf
                            <button type="submit" class="text-xs font-semibold text-rose-700 hover:underline">Revocar</button>
                        </form>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">No hay tablets todavía.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

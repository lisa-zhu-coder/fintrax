@extends('layouts.app')

@section('title', 'Cambiar mi contraseña')

@section('content')
<div class="mx-auto max-w-lg space-y-4">
    <header class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100 dark:bg-slate-800 dark:ring-slate-700">
        <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Cambiar mi contraseña</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Esta contraseña es la tuya y es la misma para Fintrax Web y Workforce Móvil.</p>
    </header>

    <form method="POST" action="{{ route('account.password.update') }}" class="space-y-4 rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100 dark:bg-slate-800 dark:ring-slate-700">
        @csrf

        @if($errors->any())
            <div class="rounded-xl bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-100 dark:bg-rose-900/30 dark:text-rose-200 dark:ring-rose-800/50">
                @foreach($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <label class="block text-sm font-medium text-slate-700 dark:text-slate-200" for="current_password">Contraseña actual</label>
        <input id="current_password" name="current_password" type="password" autocomplete="current-password" required @if($errors->has('current_password')) aria-invalid="true" @endif class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 outline-none ring-brand-200 focus:ring-4 dark:border-slate-600 dark:bg-slate-700 dark:text-slate-100">

        <label class="block text-sm font-medium text-slate-700 dark:text-slate-200" for="password">Contraseña nueva</label>
        <input id="password" name="password" type="password" autocomplete="new-password" required @if($errors->has('password')) aria-invalid="true" @endif class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 outline-none ring-brand-200 focus:ring-4 dark:border-slate-600 dark:bg-slate-700 dark:text-slate-100">

        <label class="block text-sm font-medium text-slate-700 dark:text-slate-200" for="password_confirmation">Confirmar nueva contraseña</label>
        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 outline-none ring-brand-200 focus:ring-4 dark:border-slate-600 dark:bg-slate-700 dark:text-slate-100">

        <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Guardar contraseña</button>
    </form>
</div>
@endsection

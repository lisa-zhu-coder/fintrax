@extends('portal.guest')

@section('title', 'Iniciar sesión · Fintrax Workforce')

@section('content')
    <form method="POST" action="{{ route('portal.login.store') }}" class="space-y-4" data-loading="Entrando…">
        @csrf

        @if(session('error'))
            <div class="rounded-xl bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-100 dark:bg-rose-900/30 dark:text-rose-200 dark:ring-rose-800/50">
                {{ session('error') }}
            </div>
        @endif

        @if($errors->any())
            <div class="rounded-xl bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-100 dark:bg-rose-900/30 dark:text-rose-200 dark:ring-rose-800/50">
                {{ $errors->first() }}
            </div>
        @endif

        <label class="block">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Usuario</span>
            <input
                type="text"
                name="username"
                required
                autocomplete="username"
                autocapitalize="none"
                autocorrect="off"
                spellcheck="false"
                value="{{ old('username') }}"
                @if($errors->has('username')) aria-invalid="true" @endif
                class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 outline-none ring-brand-200 focus:ring-4 dark:border-slate-600 dark:bg-slate-700 dark:text-slate-100"
                placeholder="Nombre de usuario"
            />
        </label>

        <label class="block">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Contraseña</span>
            <div class="relative mt-1">
                <input
                    type="password"
                    name="password"
                    required
                    autocomplete="current-password"
                    @if($errors->has('password')) aria-invalid="true" @endif
                    class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 pr-10 text-sm text-slate-900 outline-none ring-brand-200 focus:ring-4 dark:border-slate-600 dark:bg-slate-700 dark:text-slate-100"
                    placeholder="Contraseña"
                />
                <button type="button" class="js-toggle-password absolute right-2 top-1/2 -translate-y-1/2 rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-600 dark:hover:text-slate-200" title="Mostrar contraseña" aria-label="Mostrar contraseña">
                    <svg class="icon-eye h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                    </svg>
                    <svg class="icon-eye-off hidden h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878a4.5 4.5 0 106.262 6.262M4.5 4.5a10 10 0 0114.5 4.5"/>
                    </svg>
                </button>
            </div>
        </label>

        <button type="submit" class="w-full rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700 focus:outline-none focus:ring-4 focus:ring-brand-200 disabled:opacity-70">
            Iniciar sesión
        </button>
    </form>

    <p class="mt-4 text-center text-sm text-slate-600 dark:text-slate-400">
        <a href="{{ route('portal.recovery.create') }}" class="font-semibold text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300">¿Has olvidado tu contraseña?</a>
    </p>
@endsection

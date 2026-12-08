@extends('portal.guest')

@section('title', 'Recuperar acceso · Fintrax Workforce')

@section('content')
    <form method="POST" action="{{ route('portal.recovery.store') }}" class="space-y-4" data-loading="Enviando…">
        @csrf

        @if(session('status'))
            <div class="rounded-xl bg-green-50 p-3 text-sm text-green-800 ring-1 ring-green-100 dark:bg-green-900/30 dark:text-green-200 dark:ring-green-800/50">
                {{ session('status') }}
            </div>
        @endif

        @if($errors->any())
            <div class="rounded-xl bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-100 dark:bg-rose-900/30 dark:text-rose-200 dark:ring-rose-800/50">
                {{ $errors->first() }}
            </div>
        @endif

        <label class="block">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Correo</span>
            <input
                id="email"
                name="email"
                type="email"
                value="{{ old('email') }}"
                autocomplete="email"
                autocapitalize="none"
                autocorrect="off"
                spellcheck="false"
                required
                @if($errors->has('email')) aria-invalid="true" @endif
                class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 outline-none ring-brand-200 focus:ring-4 dark:border-slate-600 dark:bg-slate-700 dark:text-slate-100"
                placeholder="tu@correo.com"
            />
        </label>

        <button type="submit" class="w-full rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700 focus:outline-none focus:ring-4 focus:ring-brand-200 disabled:opacity-70">
            Enviar enlace
        </button>
    </form>

    <p class="mt-4 text-center text-sm text-slate-600 dark:text-slate-400">
        <a href="{{ route('portal.login') }}" class="font-semibold text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300">Volver a entrar</a>
    </p>
@endsection

@extends('portal.guest')

@section('title', 'Cuenta activada · Fintrax Workforce')

@section('content')
    <div class="space-y-4 text-center">
        <h1 class="text-xl font-semibold text-slate-900 dark:text-slate-100">Tu cuenta ya está activada</h1>
        <p class="text-sm text-slate-600 dark:text-slate-300">
            Ya puedes iniciar sesión en Workforce Móvil con el usuario
            <strong>{{ $username }}</strong>
            y la contraseña que acabas de elegir.
        </p>
        <a href="{{ $loginUrl }}" class="inline-flex w-full items-center justify-center rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">
            Iniciar sesión en Workforce Móvil
        </a>
    </div>
@endsection

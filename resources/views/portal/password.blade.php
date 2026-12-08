@extends('portal.layout')

@section('title', 'Contraseña · Fintrax Workforce')

@section('content')
    <section class="panel">
        <h1>{{ $forced ? 'Elige tu contraseña' : 'Cambiar contraseña' }}</h1>
        <p class="lede">
            @if($forced)
                La contraseña temporal solo sirve para este primer acceso.
            @else
                Esta contraseña es la misma para Fintrax Web y Workforce Móvil. Usa al menos 8 caracteres.
            @endif
        </p>
        @if($errors->any())
            @foreach($errors->all() as $error)
                <p class="alert">{{ $error }}</p>
            @endforeach
        @endif
        <form method="POST" action="{{ route('portal.password.update') }}">
            @csrf
            <label for="current_password">Contraseña actual</label>
            <div class="secret-input">
                <input id="current_password" name="current_password" type="password" autocomplete="current-password" required @if($errors->has('current_password')) aria-invalid="true" @endif>
                <button class="peek" type="button" aria-label="Mostrar contraseña" aria-pressed="false">
                    <svg class="eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    <svg class="eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 6.2A10.7 10.7 0 0 1 12 6c6.5 0 10 6 10 6a18.4 18.4 0 0 1-4.1 4.6"/><path d="M6.1 6.1C3.6 7.8 2 12 2 12a18.7 18.7 0 0 0 6.2 5.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                </button>
            </div>
            <label for="password">Contraseña nueva</label>
            <div class="secret-input">
                <input id="password" name="password" type="password" autocomplete="new-password" required @if($errors->has('password')) aria-invalid="true" @endif>
                <button class="peek" type="button" aria-label="Mostrar contraseña" aria-pressed="false">
                    <svg class="eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    <svg class="eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 6.2A10.7 10.7 0 0 1 12 6c6.5 0 10 6 10 6a18.4 18.4 0 0 1-4.1 4.6"/><path d="M6.1 6.1C3.6 7.8 2 12 2 12a18.7 18.7 0 0 0 6.2 5.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                </button>
            </div>
            <label for="password_confirmation">Repite la contraseña nueva</label>
            <div class="secret-input">
                <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
                <button class="peek" type="button" aria-label="Mostrar contraseña" aria-pressed="false">
                    <svg class="eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    <svg class="eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 6.2A10.7 10.7 0 0 1 12 6c6.5 0 10 6 10 6a18.4 18.4 0 0 1-4.1 4.6"/><path d="M6.1 6.1C3.6 7.8 2 12 2 12a18.7 18.7 0 0 0 6.2 5.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                </button>
            </div>
            <button class="btn" type="submit">Guardar</button>
        </form>
        <form method="POST" action="{{ route('portal.logout') }}">
            @csrf
            <button class="btn secondary" type="submit">Cerrar sesión</button>
        </form>
    </section>
@endsection

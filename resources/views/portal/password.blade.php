@extends('portal.layout')

@section('title', 'Contraseña · Fintrax Workforce')

@section('content')
    <h1>{{ $forced ? 'Elige tu contraseña' : 'Cambiar contraseña' }}</h1>
    <p class="lede">
        @if($forced)
            La contraseña temporal solo sirve para este primer acceso.
        @else
            Usa una contraseña propia. No sirve el PIN del terminal.
        @endif
    </p>
    @if($errors->any())
        <p class="alert">{{ $errors->first() }}</p>
    @endif
    <form method="POST" action="{{ route('portal.password.update') }}">
        @csrf
        <label for="current_password">Contraseña actual</label>
        <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
        <label for="password">Contraseña nueva</label>
        <input id="password" name="password" type="password" autocomplete="new-password" required>
        <label for="password_confirmation">Repite la contraseña nueva</label>
        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
        <button class="btn" type="submit">Guardar</button>
    </form>
    <form method="POST" action="{{ route('portal.logout') }}">
        @csrf
        <button class="btn secondary" type="submit">Cerrar sesión</button>
    </form>
@endsection

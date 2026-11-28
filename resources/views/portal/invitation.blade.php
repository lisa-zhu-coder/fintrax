@extends('portal.guest')

@section('title', 'Nueva contraseña · Fintrax Workforce')

@section('content')
    <section class="panel">
        <h1>{{ $purpose === 'recovery' ? 'Nueva contraseña' : 'Activa tu cuenta' }}</h1>
        <p class="lede">El enlace es de un solo uso. Elige una contraseña de al menos 8 caracteres. No uses el PIN de fichaje.</p>
        @if($errors->any())
            <p class="alert">{{ $errors->first() }}</p>
        @endif
        <form method="POST" action="{{ request()->fullUrl() }}">
            @csrf
            <label for="password">Contraseña</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required>
            <label for="password_confirmation">Repite la contraseña</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
            <button class="btn" type="submit">Guardar y entrar</button>
        </form>
    </section>
@endsection

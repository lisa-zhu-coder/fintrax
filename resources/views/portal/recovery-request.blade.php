@extends('portal.guest')

@section('title', 'Recuperar acceso · Fintrax Workforce')

@section('content')
    <section class="panel">
        <h1>Recuperar acceso</h1>
        <p class="lede">Si tu ficha tiene correo, te enviaremos un enlace de un solo uso.</p>
        @if(session('status'))
            <p class="status">{{ session('status') }}</p>
        @endif
        @if($errors->any())
            <p class="alert">{{ $errors->first() }}</p>
        @endif
        <form method="POST" action="{{ route('portal.recovery.store') }}">
            @csrf
            <label for="email">Correo</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required>
            <button class="btn" type="submit">Enviar enlace</button>
        </form>
        <div class="links">
            <a href="{{ route('portal.login') }}">Volver a entrar</a>
        </div>
    </section>
@endsection

@extends('portal.guest')

@section('title', 'Entrar · Fintrax Workforce')

@section('content')
    <section class="panel">
        <h1>Tu jornada</h1>
        <p class="lede">Entra con tu usuario de Fintrax. El PIN del terminal de fichaje no sirve aquí.</p>
        @if(session('error'))
            <p class="alert">{{ session('error') }}</p>
        @endif
        @if($errors->any())
            <p class="alert">{{ $errors->first() }}</p>
        @endif
        <form method="POST" action="{{ route('portal.login.store') }}">
            @csrf
            <label for="username">Usuario</label>
            <input id="username" name="username" value="{{ old('username') }}" autocomplete="username" required>
            <label for="password">Contraseña</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
            <button class="btn" type="submit">Entrar</button>
        </form>
        <div class="links">
            <a href="{{ route('portal.recovery.create') }}">He olvidado la contraseña</a>
        </div>
    </section>
@endsection

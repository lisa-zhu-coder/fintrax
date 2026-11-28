@extends('portal.layout')

@section('title', 'Mi perfil · Fintrax Workforce')

@section('content')
    <h1>Mi perfil</h1>
    <section class="list">
        <article>
            <h2>{{ $employee->full_name }}</h2>
            <p>{{ $portalCompanyName ?: 'Empresa' }}</p>
        </article>
        <article>
            <h2>Establecimientos</h2>
            <p>{{ $stores->isEmpty() ? 'Ninguno asignado ahora mismo.' : $stores->pluck('name')->join(', ') }}</p>
        </article>
    </section>
    <a class="btn" href="{{ route('portal.password.edit') }}">Cambiar contraseña</a>
    <form method="POST" action="{{ route('portal.logout') }}">
        @csrf
        <button class="btn secondary" type="submit">Cerrar sesión</button>
    </form>
    <div class="theme" style="margin-top: 18px;" aria-label="Tema">
        <button type="button" data-theme="light">Claro</button>
        <button type="button" data-theme="dark">Oscuro</button>
        <button type="button" data-theme="system">Sistema</button>
    </div>
    <script>
        document.querySelectorAll('[data-theme]').forEach((button) => {
            button.addEventListener('click', () => {
                localStorage.setItem('theme', button.dataset.theme);
                const dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                const mode = button.dataset.theme;
                document.documentElement.classList.toggle('dark', mode === 'dark' || (mode === 'system' && dark));
            });
        });
    </script>
@endsection

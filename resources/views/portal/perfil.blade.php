@extends('portal.layout')

@section('title', 'Mi perfil · Fintrax Workforce')

@section('content')
<div class="profile">
    <h1>Mi perfil</h1>
    @if($canReviewChanges)
        <a class="review-entry" href="{{ route('portal.approvals.index') }}">
            <span class="menu-copy">
                <strong>Solicitudes por aprobar</strong>
                <small>Revisa las solicitudes de tu equipo</small>
            </span>
            <span class="review-count">{{ $pendingReviews }}</span>
        </a>
    @endif
    <section class="list">
        <article>
            <h2>{{ $name }}</h2>
            <p>{{ $company ?: 'Empresa' }}</p>
            @if(!empty($portalCanSwitchCompany))
                <a class="company-switch" href="{{ route('portal.company') }}">Cambiar de empresa</a>
            @endif
        </article>
    </section>
    <nav class="menu" aria-label="Apartados del perfil">
        <a href="{{ route('portal.perfil.personal') }}">
            <svg class="menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="8" r="3"/><path d="M5 19c1.5-3 3.8-4.5 7-4.5S17.5 16 19 19"/></svg>
            <span class="menu-copy"><strong>Datos personales</strong><small>Nombre, contacto y Seguridad Social</small></span>
            <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
        <a href="{{ route('portal.perfil.laboral') }}">
            <svg class="menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
            <span class="menu-copy"><strong>Datos laborales</strong><small>Empresa, establecimiento y puesto</small></span>
            <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
        <a href="{{ route('portal.perfil.banco') }}">
            <svg class="menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="2" y="6" width="20" height="12" rx="2"/><path d="M2 10h20"/></svg>
            <span class="menu-copy"><strong>Datos bancarios</strong><small>Tu IBAN</small></span>
            <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
        <a href="{{ route('portal.perfil.documentos') }}">
            <svg class="menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M7 3h7l5 5v13a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/><path d="M14 3v6h6"/></svg>
            <span class="menu-copy"><strong>Mis documentos</strong><small>Nóminas y documentos</small></span>
            <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
        <a href="{{ route('portal.perfil.uniforme') }}">
            <svg class="menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8 4l4 3 4-3 4 3v3l-3 2v8H7v-8L4 10V7l4-3z"/></svg>
            <span class="menu-copy"><strong>Uniforme</strong><small>Tallas de la ficha</small></span>
            <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
        <a href="{{ route('portal.perfil.seguridad') }}">
            <svg class="menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
            <span class="menu-copy"><strong>Seguridad y acceso</strong><small>Usuario y contraseña</small></span>
            <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
        <a href="{{ route('portal.perfil.solicitudes') }}">
            <svg class="menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8 6h12M8 12h12M8 18h12"/><path d="M4 6h.01M4 12h.01M4 18h.01"/></svg>
            <span class="menu-copy"><strong>Mis solicitudes</strong><small>Cambios de la ficha</small></span>
            <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
    </nav>
    <section class="appearance">
        <h2>Apariencia</h2>
        <div class="theme-switch" role="group" aria-label="Apariencia">
            <button type="button" data-theme="light" aria-label="Modo claro" aria-pressed="false">
                <svg class="theme-icon sun" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                    <circle class="theme-sun-rays" cx="12" cy="12" r="4" stroke="currentColor" stroke-width="2"/>
                    <path class="theme-sun-rays" d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
            </button>
            <button type="button" data-theme="dark" aria-label="Modo oscuro" aria-pressed="false">
                <svg class="theme-icon moon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                    <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </button>
            <button type="button" data-theme="system" aria-label="Seguir el sistema" aria-pressed="false">
                <svg class="theme-icon monitor" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                    <rect x="2" y="3" width="20" height="14" rx="2" stroke="currentColor" stroke-width="2"/>
                    <path d="M8 21h8M12 17v4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                    <circle cx="12" cy="10" r="2.5" stroke="currentColor" stroke-width="1.5"/>
                </svg>
            </button>
        </div>
    </section>
    <form method="POST" action="{{ route('portal.logout') }}">
        @csrf
        <button class="btn secondary" type="submit">Cerrar sesión</button>
    </form>
    <script>
        (function () {
            const key = 'theme';
            const root = document.documentElement;
            const buttons = document.querySelectorAll('.theme-switch [data-theme]');
            const media = window.matchMedia('(prefers-color-scheme: dark)');
            const stored = () => localStorage.getItem(key) || 'system';
            const apply = (theme) => {
                const dark = theme === 'dark' || (theme === 'system' && media.matches);
                root.classList.toggle('dark', dark);
                buttons.forEach((button) => {
                    button.setAttribute('aria-pressed', button.dataset.theme === theme ? 'true' : 'false');
                });
            };
            apply(stored());
            buttons.forEach((button) => {
                button.addEventListener('click', () => {
                    localStorage.setItem(key, button.dataset.theme);
                    apply(button.dataset.theme);
                });
            });
            media.addEventListener('change', () => {
                if (stored() === 'system') apply('system');
            });
        })();
    </script>
</div>
@endsection

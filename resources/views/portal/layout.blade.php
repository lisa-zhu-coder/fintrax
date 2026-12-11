<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#224D5F">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Workforce">
    <title>@yield('title', 'Fintrax Workforce')</title>
    <link rel="manifest" href="/mi/manifest.webmanifest" crossorigin="use-credentials">
    <link rel="icon" type="image/png" sizes="32x32" href="/mi/icons/favicon-32.png">
    <link rel="icon" type="image/png" sizes="192x192" href="/mi/icons/icon-192.png">
    <link rel="apple-touch-icon" href="/mi/icons/apple-touch-icon.png" sizes="180x180">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/mi/css/portal.css?v=28">
    <script>
        (function () {
            const stored = () => localStorage.getItem('theme') || 'system';
            const apply = () => {
                const mode = stored();
                const dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                const isDark = mode === 'dark' || (mode === 'system' && dark);
                document.documentElement.classList.toggle('dark', isDark);
                const meta = document.querySelector('meta[name="theme-color"]');
                if (meta) meta.setAttribute('content', isDark ? '#10181d' : '#f4f6f8');
            };
            apply();
            window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
                if (stored() === 'system') apply();
            });
        })();
    </script>
</head>
<body>
    <div class="shell">
        @if(session('status'))
            <p class="status">{{ session('status') }}</p>
        @endif
        @yield('content')
    </div>
    @if(empty($forced))
        <nav class="nav" aria-label="Secciones">
            <a href="{{ route('portal.horarios') }}" @if(request()->routeIs('portal.horarios')) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>
                Horarios
            </a>
            <a href="{{ route('portal.horas') }}" @if(request()->routeIs('portal.horas', 'portal.horas.show')) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="8"/><path d="M12 8v5l3 2"/></svg>
                Mis horas
            </a>
            <a href="{{ route('portal.perfil') }}" @if(request()->routeIs('portal.perfil', 'portal.perfil.*', 'portal.password.edit')) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="8" r="3"/><path d="M5 19c1.5-3 3.8-4.5 7-4.5S17.5 16 19 19"/></svg>
                Mi perfil
            </a>
        </nav>
    @endif
    <script>
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/mi/sw.js', { scope: '/mi/' });
        }
        document.addEventListener('click', (event) => {
            const button = event.target.closest('.peek');
            if (!button) return;
            const input = button.parentElement.querySelector('input');
            if (!input) return;
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            button.setAttribute('aria-pressed', show ? 'true' : 'false');
            button.setAttribute('aria-label', show ? 'Ocultar contraseña' : 'Mostrar contraseña');
        });
    </script>
</body>
</html>

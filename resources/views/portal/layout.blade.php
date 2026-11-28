<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#224D5F">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Workforce">
    <title>@yield('title', 'Fintrax Workforce')</title>
    <link rel="manifest" href="/mi/manifest.webmanifest">
    <link rel="icon" href="/mi/icons/icon-192.svg">
    <link rel="apple-touch-icon" href="/mi/icons/icon-192.svg">
    <link rel="stylesheet" href="/mi/css/portal.css">
    <script>
        (function () {
            const stored = localStorage.getItem('theme') || 'system';
            const dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            document.documentElement.classList.toggle('dark', stored === 'dark' || (stored === 'system' && dark));
        })();
    </script>
</head>
<body>
    <div class="shell">
        <header class="topbar">
            <div class="brand">
                <img src="/mi/icons/icon-192.svg" alt="">
                <div>
                    <strong>Fintrax</strong>
                    <span>Workforce</span>
                </div>
            </div>
        </header>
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
            <a href="{{ route('portal.horas') }}" @if(request()->routeIs('portal.horas')) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="8"/><path d="M12 8v5l3 2"/></svg>
                Mis horas
            </a>
            <a href="{{ route('portal.perfil') }}" @if(request()->routeIs('portal.perfil', 'portal.password.edit')) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="8" r="3"/><path d="M5 19c1.5-3 3.8-4.5 7-4.5S17.5 16 19 19"/></svg>
                Mi perfil
            </a>
        </nav>
    @endif
    <script>
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/mi/sw.js', { scope: '/mi/' });
        }
    </script>
</body>
</html>

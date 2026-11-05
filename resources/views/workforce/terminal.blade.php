<!doctype html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Fintrax Workforce</title>
    <meta name="description" content="Terminal de fichaje Fintrax">
    <meta name="theme-color" content="#25AD9F">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Fintrax">
    <link rel="manifest" href="{{ asset('workforce/manifest.webmanifest') }}">
    <link rel="apple-touch-icon" href="{{ asset('workforce/icons/icon-192.svg') }}">
    <link rel="icon" href="{{ asset('workforce/icons/icon-192.svg') }}" type="image/svg+xml">
    <script>
        (function () {
            const t = localStorage.getItem('workforce_theme') || 'system';
            const dark = t === 'dark' || (t === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
            document.documentElement.classList.toggle('dark', dark);
        })();
    </script>
    <link rel="stylesheet" href="{{ asset('workforce/css/terminal.css') }}">
</head>
<body>
    <div id="wf-root" aria-live="polite">
        <div class="wf-card max-w-lg mx-auto">
            <div class="wf-brand">Fintrax</div>
            <p class="wf-sub">Cargando terminal…</p>
        </div>
    </div>

    <script>
        window.WORKFORCE_CONFIG = {
            apiBase: @json(url('/api/workforce')),
            appUrl: @json(url('/workforce/terminal')),
        };
    </script>
    <script src="{{ asset('workforce/js/db.js') }}"></script>
    <script src="{{ asset('workforce/js/sync.js') }}"></script>
    <script src="{{ asset('workforce/js/terminal-app.js') }}"></script>
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () {
                navigator.serviceWorker.register(@json(asset('workforce/sw.js')), { scope: '/workforce/' })
                    .catch(function () { /* SW opcional */ });
            });
        }
    </script>
</body>
</html>

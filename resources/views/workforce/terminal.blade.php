<!doctype html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Fintrax Terminal</title>
    <meta name="description" content="Terminal de fichaje Fintrax">
    <meta name="theme-color" content="#25AD9F">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Fintrax Terminal">
    <link rel="manifest" href="{{ asset('workforce/manifest.webmanifest') }}">
    <link rel="apple-touch-icon" href="{{ asset('workforce/apple-touch-icon.png') }}" sizes="180x180">
    <link rel="icon" href="{{ asset('workforce/icons/icon-192.svg') }}" type="image/svg+xml">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('workforce/icons/icon-192.png') }}">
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
    <div id="wf-root" class="wf-centered" aria-live="polite">
        <div class="wf-card wf-access-card">
            <div class="wf-access-brand">
                <img class="wf-access-logo" src="{{ asset('workforce/icons/icon-192.svg') }}" alt="" width="80" height="80">
                <h1>Fintrax</h1>
                <p>Terminal</p>
            </div>
            <p class="wf-access-note">Cargando terminal…</p>
        </div>
    </div>

    <script>
        window.WORKFORCE_CONFIG = {
            apiBase: @json(url('/api/workforce')),
            appUrl: @json(url('/workforce/terminal')),
            logoUrl: @json(asset('workforce/icons/fintrax-logo.svg')),
            iconUrl: @json(asset('workforce/icons/icon-192.svg')),
        };
    </script>
    <script src="{{ asset('workforce/js/db.js') }}"></script>
    <script src="{{ asset('workforce/js/sync.js') }}?v={{ @filemtime(public_path('workforce/js/sync.js')) ?: '1' }}"></script>
    <script src="{{ asset('workforce/js/terminal-app.js') }}?v={{ @filemtime(public_path('workforce/js/terminal-app.js')) ?: '1' }}"></script>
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

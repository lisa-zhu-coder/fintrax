<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#224D5F">
    <title>@yield('title', 'Fintrax Workforce')</title>
    <link rel="manifest" href="/mi/manifest.webmanifest">
    <link rel="icon" href="/mi/icons/icon-192.svg">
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
    <main class="guest">
        <div class="brand" style="margin-bottom: 18px;">
            <img src="/mi/icons/icon-192.svg" alt="">
            <div>
                <strong>Fintrax</strong>
                <span>Workforce</span>
            </div>
        </div>
        @yield('content')
    </main>
</body>
</html>

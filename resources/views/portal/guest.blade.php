<!doctype html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f8fafc">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Workforce">
    <title>@yield('title', 'Fintrax Workforce')</title>
    <link rel="manifest" href="/mi/manifest.webmanifest" crossorigin="use-credentials">
    <link rel="icon" type="image/png" sizes="32x32" href="/mi/icons/favicon-32.png">
    <link rel="icon" type="image/png" sizes="192x192" href="/mi/icons/icon-192.png">
    <link rel="apple-touch-icon" href="/mi/icons/apple-touch-icon.png" sizes="180x180">
    <script>
        (function(){const s=localStorage.getItem('theme')||'system';const d=window.matchMedia('(prefers-color-scheme: dark)').matches;document.documentElement.classList.toggle('dark',s==='dark'||(s==='system'&&d));})();
    </script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = { darkMode: 'class', theme: {
            extend: {
                colors: {
                    brand: {
                        50: "#eef8f7",
                        100: "#d6f0ed",
                        200: "#b0e4de",
                        300: "#7dd4ca",
                        400: "#45beb2",
                        500: "#25AD9F",
                        600: "#25AD9F",
                        700: "#1e9a8e",
                        800: "#224D5F",
                        900: "#1a3d4a",
                    },
                },
                boxShadow: {
                    soft: "0 1px 2px rgba(16,24,40,.06), 0 6px 16px rgba(16,24,40,.08)",
                },
            },
        } };
    </script>
</head>
<body class="bg-slate-50 text-slate-900 dark:bg-slate-900 dark:text-slate-100">
    <div class="fixed right-4 top-4 z-10 flex gap-1 rounded-xl bg-white/90 p-1.5 shadow-lg ring-1 ring-slate-200/80 backdrop-blur-sm dark:bg-slate-800/90 dark:ring-slate-700/80" id="authThemeSwitcher" role="group" aria-label="Tema" style="top: max(1rem, env(safe-area-inset-top));">
        <button type="button" data-theme="light" class="auth-theme-btn rounded-lg p-2 transition-colors hover:bg-slate-100 dark:hover:bg-slate-700" title="Claro" aria-label="Modo claro">
            <svg class="h-5 w-5 text-amber-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
        </button>
        <button type="button" data-theme="dark" class="auth-theme-btn rounded-lg p-2 transition-colors hover:bg-slate-100 dark:hover:bg-slate-700" title="Oscuro" aria-label="Modo oscuro">
            <svg class="h-5 w-5 text-indigo-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
        </button>
        <button type="button" data-theme="system" class="auth-theme-btn rounded-lg p-2 transition-colors hover:bg-slate-100 dark:hover:bg-slate-700" title="Sistema" aria-label="Seguir el sistema">
            <svg class="h-5 w-5 text-slate-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/><circle cx="12" cy="10" r="2.5"/></svg>
        </button>
    </div>
    <div class="flex min-h-dvh items-center justify-center bg-slate-50 p-4 dark:bg-slate-900">
        <div class="w-full max-w-md rounded-2xl bg-white p-8 shadow-soft ring-1 ring-slate-100 transition-colors dark:bg-slate-800 dark:ring-slate-700">
            <div class="mb-6 text-center">
                <div class="mx-auto mb-4 h-20 w-20 overflow-hidden rounded-2xl bg-white shadow-soft ring-1 ring-slate-100 dark:ring-slate-600">
                    <img src="/mi/icons/icon-192.png" alt="" width="80" height="80" class="h-full w-full">
                </div>
                <h1 class="text-2xl font-bold text-[#224D5F]">Fintrax</h1>
                <p class="text-sm font-medium text-[#25AD9F]">Workforce</p>
            </div>
            @yield('content')
        </div>
    </div>
    <style>.auth-theme-btn.active{background:rgb(226 232 240);}.dark .auth-theme-btn.active{background:rgb(71 85 105);}</style>
    <script>
        (function(){const k='theme',h=document.documentElement;function g(){return localStorage.getItem(k)||'system';}function d(){return matchMedia('(prefers-color-scheme: dark)').matches;}function a(t){h.classList.toggle('dark',t==='dark'||(t==='system'&&d()));const meta=document.querySelector('meta[name="theme-color"]');if(meta)meta.setAttribute('content',h.classList.contains('dark')?'#0f172a':'#f8fafc');}function u(t){document.querySelectorAll('.auth-theme-btn').forEach(b=>{const on=b.dataset.theme===t;b.classList.toggle('active',on);b.setAttribute('aria-pressed',on?'true':'false');});}document.getElementById('authThemeSwitcher')?.querySelectorAll('button').forEach(b=>{b.addEventListener('click',()=>{const t=b.dataset.theme;localStorage.setItem(k,t);a(t);u(t);});});a(g());u(g());matchMedia('(prefers-color-scheme: dark)').addEventListener('change',()=>{if(g()==='system'){a('system');u('system');}});})();
        document.querySelectorAll('.js-toggle-password').forEach((button) => {
            button.addEventListener('click', () => {
                const input = button.parentElement.querySelector('input');
                if (!input) return;
                const show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                button.querySelector('.icon-eye')?.classList.toggle('hidden', show);
                button.querySelector('.icon-eye-off')?.classList.toggle('hidden', !show);
                const label = show ? 'Ocultar contraseña' : 'Mostrar contraseña';
                button.setAttribute('title', label);
                button.setAttribute('aria-label', label);
            });
        });
        document.querySelectorAll('form[data-loading]').forEach((form) => {
            form.addEventListener('submit', () => {
                const button = form.querySelector('[type="submit"]');
                if (!button || button.disabled) return;
                button.disabled = true;
                button.textContent = form.dataset.loading;
            });
        });
    </script>
</body>
</html>

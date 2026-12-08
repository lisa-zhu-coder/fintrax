@extends('portal.layout')

@section('title', 'Mis horas · Fintrax Workforce')

@section('content')
    <header class="screen-head">
        <h1>Mis horas</h1>
    </header>

    <style>
        .period-open { display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%; margin: 0 0 14px; padding: 0; border: 0; background: transparent; color: var(--ink, #224d5f); font: inherit; font-size: 1.05rem; font-weight: 700; text-transform: capitalize; }
        .period-open svg { width: 18px; height: 18px; display: block; }
        body.period-open-lock { overflow: hidden; width: 100%; }
        #period-sheet:not([open]) { display: none !important; }
        #period-sheet[open] { position: fixed; inset: auto 0 0 0; z-index: 80; width: min(480px, 100%); max-width: none; height: fit-content; max-height: calc(100dvh - 12px); margin: 0 auto; padding: 0; border: 0; background: transparent; overflow: visible; }
        #period-sheet::backdrop { background: rgba(16, 24, 29, 0.46); }
        #period-sheet .period-card { width: 100%; padding: 16px 16px calc(12px + env(safe-area-inset-bottom)); border-radius: 20px 20px 0 0; background: var(--card, #fff); box-shadow: 0 -8px 30px rgba(16, 24, 29, 0.18); color: var(--text, #1c2830); }
        #period-sheet h2 { margin: 0 0 8px; color: var(--ink, #224d5f); font-size: 1rem; text-align: center; }
        #period-sheet .wheels { position: relative; display: grid; grid-template-columns: 1fr 1fr; column-gap: 0; height: 180px; overflow: hidden; border: 0; }
        #period-sheet .wheel, #period-sheet .wheel:focus, #period-sheet .wheel:focus-visible { position: relative; z-index: 1; height: 180px; overflow-x: hidden; overflow-y: auto; scroll-snap-type: y mandatory; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; touch-action: pan-y; scrollbar-width: none; background: transparent; border: 0 !important; outline: none !important; box-shadow: none !important; -webkit-tap-highlight-color: transparent; accent-color: transparent; }
        #period-sheet .wheel::-webkit-scrollbar { display: none; width: 0; height: 0; background: transparent; }
        #period-sheet .wheel-pad { height: 72px; }
        #period-sheet .wheel [role="option"] { display: grid; place-items: center; width: 100%; height: 36px; margin: 0; padding: 0; border: 0; outline: none; background: transparent; color: var(--muted, #8b97a3); font: inherit; font-size: 1.05rem; font-weight: 600; scroll-snap-align: center; text-transform: capitalize; -webkit-appearance: none; appearance: none; -webkit-tap-highlight-color: transparent; }
        #period-sheet .wheel [role="option"][aria-selected="true"] { color: var(--ink, #224d5f); font-weight: 800; }
        #period-sheet .wheel-band { position: absolute; z-index: 0; left: 8px; right: 8px; top: 72px; height: 36px; border-radius: 12px; background: var(--pill, #d9f3ef); pointer-events: none; }
        #period-sheet .period-today { display: block; margin: 8px 0 12px; color: var(--accent-dark, #15786e); font-size: 0.84rem; font-weight: 700; text-align: center; text-decoration: none; }
        #period-sheet .period-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        #period-sheet .period-actions button { min-height: 44px; border: 0; border-radius: 12px; font: inherit; font-weight: 700; }
        #period-sheet [data-period-cancel] { background: transparent; color: var(--ink-soft, #5d6b76); }
        #period-sheet [data-period-accept] { background: var(--accent, #25ad9f); color: #fff; }
    </style>

    <button type="button" class="period-open" data-month="{{ $month->month }}" data-year="{{ $month->year }}" aria-haspopup="dialog" aria-expanded="false" aria-controls="period-sheet">
        <span>{{ $monthLabel }}</span>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M8 3v4M16 3v4"/></svg>
    </button>

    <dialog class="period-sheet" id="period-sheet" aria-labelledby="period-title">
        <div class="period-card">
            <h2 id="period-title">Seleccionar período</h2>
            <div class="wheels">
                <div class="wheel-band" aria-hidden="true"></div>
                <div class="wheel" data-wheel="month" tabindex="0" role="listbox" aria-label="Mes">
                    <div class="wheel-pad" aria-hidden="true"></div>
                    @for($number = 1; $number <= 12; $number++)
                        <button type="button" tabindex="-1" role="option" data-value="{{ $number }}" @if($number === $month->month) aria-selected="true" @endif>{{ \Carbon\CarbonImmutable::create($month->year, $number, 1, 0, 0, 0, 'Europe/Madrid')->locale('es')->isoFormat('MMMM') }}</button>
                    @endfor
                    <div class="wheel-pad" aria-hidden="true"></div>
                </div>
                <div class="wheel" data-wheel="year" tabindex="0" role="listbox" aria-label="Año">
                    <div class="wheel-pad" aria-hidden="true"></div>
                    @for($year = $month->year - 20; $year <= $month->year + 20; $year++)
                        <button type="button" tabindex="-1" role="option" data-value="{{ $year }}" @if($year === $month->year) aria-selected="true" @endif>{{ $year }}</button>
                    @endfor
                    <div class="wheel-pad" aria-hidden="true"></div>
                </div>
            </div>
            <a class="period-today" href="{{ route('portal.horas') }}">Este mes</a>
            <div class="period-actions">
                <button type="button" data-period-cancel>Cancelar</button>
                <button type="button" data-period-accept>Aceptar</button>
            </div>
        </div>
    </dialog>

    <section class="metrics" aria-label="Resumen del mes">
        <article class="card">
            <p class="metric-kicker">Horas trabajadas</p>
            @if($worked['known'])
                <p class="metric-value">{{ $worked['label'] }}</p>
                <p class="metric-note">
                    Tiempo computable.
                    @if($worked['definitive'])
                        Cierre definitivo.
                    @else
                        {{ $worked['status_label'] }}. No es un cierre definitivo.
                    @endif
                </p>
                <p class="metric-note">Validadas {{ $worked['validated'] }}</p>
            @else
                <p class="metric-value">Sin cálculo</p>
                <p class="metric-note">Este mes todavía no tiene un balance de horas.</p>
            @endif
        </article>
        <article class="card">
            <p class="metric-kicker">Horas planificadas</p>
            @if($planned['known'])
                <p class="metric-value">{{ $planned['label'] }}</p>
                <p class="metric-note">
                    Turnos publicados.
                    @if($planned['stale'])
                        El balance del mes está desactualizado.
                    @endif
                </p>
            @else
                <p class="metric-value">Sin turnos</p>
                <p class="metric-note">
                    No hay turnos publicados en este mes.
                    @if($planned['stale'])
                        El balance guardado está desactualizado.
                    @endif
                </p>
            @endif
        </article>
    </section>

    <section class="bank" aria-label="Bolsa de horas">
        <h2>Bolsa de horas</h2>
        @if($bank['exists'])
            <dl>
                <div><dt>Disponible</dt><dd>{{ $bank['available'] }}</dd></div>
                <div><dt>Reconocidas</dt><dd>{{ $bank['recognized'] }}</dd></div>
                <div><dt>Compensadas</dt><dd>{{ $bank['compensated'] }}</dd></div>
                <div><dt>Pagadas</dt><dd>{{ $bank['paid'] }}</dd></div>
                <div><dt>Reservadas</dt><dd>{{ $bank['reserved'] }}</dd></div>
            </dl>
        @else
            <p>Todavía no hay una bolsa de horas.</p>
        @endif
    </section>

    @if($days === [])
        <section class="empty">
            <strong>Sin jornadas este mes</strong>
            <p>No hay fichajes registrados en este período.</p>
        </section>
    @else
        <div class="days">
            @foreach($days as $day)
                <section class="day">
                    <header><span>{{ $day['label'] }}</span></header>
                    @foreach($day['items'] as $item)
                        @include('portal._hour', ['item' => $item, 'linked' => true])
                    @endforeach
                </section>
            @endforeach
        </div>
    @endif

    <script>
        (() => {
            const opener = document.querySelector('.period-open');
            const sheet = document.getElementById('period-sheet');
            if (!opener || !sheet) return;
            const monthWheel = sheet.querySelector('[data-wheel="month"]');
            const yearWheel = sheet.querySelector('[data-wheel="year"]');
            const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

            const options = (wheel) => [...wheel.querySelectorAll('[role="option"]')];
            const selected = (wheel) => options(wheel).find((option) => option.getAttribute('aria-selected') === 'true') || options(wheel)[0];
            const center = (wheel, option, smooth) => {
                const top = option.offsetTop - (wheel.clientHeight - option.offsetHeight) / 2;
                wheel.scrollTo({ top: Math.max(0, top), behavior: smooth && !reduced ? 'smooth' : 'auto' });
            };
            const nearest = (wheel) => {
                const middle = wheel.scrollTop + wheel.clientHeight / 2;
                return options(wheel).reduce((best, option) => {
                    const point = option.offsetTop + option.offsetHeight / 2;
                    return Math.abs(point - middle) < Math.abs(best.point - middle) ? { option, point } : best;
                }, { option: options(wheel)[0], point: 0 }).option;
            };
            const mark = (wheel, option) => {
                options(wheel).forEach((item) => item.setAttribute('aria-selected', item === option ? 'true' : 'false'));
            };
            const choose = (wheel, value) => {
                const option = options(wheel).find((item) => item.dataset.value === String(value));
                if (option) mark(wheel, option);
            };

            const aligned = (wheel, option) => {
                const target = Math.max(0, option.offsetTop - (wheel.clientHeight - option.offsetHeight) / 2);
                return Math.abs(wheel.scrollTop - target) <= 1;
            };
            const finish = (wheel) => {
                const option = nearest(wheel);
                mark(wheel, option);
                if (!aligned(wheel, option)) center(wheel, option, false);
            };
            [monthWheel, yearWheel].forEach((wheel) => {
                let originY = null;
                let dragged = false;
                wheel.addEventListener('scroll', () => {
                    const option = nearest(wheel);
                    if (selected(wheel) !== option) mark(wheel, option);
                }, { passive: true });
                if ('onscrollend' in wheel) {
                    wheel.addEventListener('scrollend', () => finish(wheel));
                } else {
                    let timer = 0;
                    wheel.addEventListener('scroll', () => {
                        window.clearTimeout(timer);
                        timer = window.setTimeout(() => finish(wheel), 90);
                    }, { passive: true });
                }
                wheel.addEventListener('pointerdown', (event) => {
                    originY = event.clientY;
                    dragged = false;
                });
                wheel.addEventListener('pointermove', (event) => {
                    if (originY !== null && Math.abs(event.clientY - originY) > 8) dragged = true;
                });
                wheel.addEventListener('pointerup', () => { originY = null; });
                wheel.addEventListener('pointercancel', () => { originY = null; dragged = false; });
                wheel.addEventListener('click', (event) => {
                    const option = event.target.closest('[role="option"]');
                    if (!option || dragged) {
                        dragged = false;
                        return;
                    }
                    mark(wheel, option);
                    center(wheel, option, true);
                });
                wheel.addEventListener('keydown', (event) => {
                    const items = options(wheel);
                    const index = items.indexOf(selected(wheel));
                    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                        event.preventDefault();
                        const next = items[index + (event.key === 'ArrowDown' ? 1 : -1)];
                        if (!next) return;
                        mark(wheel, next);
                        center(wheel, next, true);
                    }
                    if (event.key === 'Home' || event.key === 'End') {
                        event.preventDefault();
                        const next = event.key === 'Home' ? items[0] : items[items.length - 1];
                        mark(wheel, next);
                        center(wheel, next, true);
                    }
                });
            });

            const align = () => {
                center(monthWheel, selected(monthWheel), false);
                center(yearWheel, selected(yearWheel), false);
            };
            let returnFocus = true;
            let lockedScroll = 0;
            const lockPage = () => {
                lockedScroll = window.scrollY;
                document.body.classList.add('period-open-lock');
                document.body.style.position = 'fixed';
                document.body.style.top = `-${lockedScroll}px`;
                document.body.style.left = '0';
                document.body.style.right = '0';
                document.body.style.width = '100%';
            };
            const unlockPage = () => {
                document.body.classList.remove('period-open-lock');
                document.body.style.position = '';
                document.body.style.top = '';
                document.body.style.left = '';
                document.body.style.right = '';
                document.body.style.width = '';
                window.scrollTo(0, lockedScroll);
            };
            const open = () => {
                choose(monthWheel, opener.dataset.month);
                choose(yearWheel, opener.dataset.year);
                if (!sheet.open) {
                    if (typeof sheet.showModal === 'function') sheet.showModal();
                    else sheet.setAttribute('open', '');
                }
                opener.setAttribute('aria-expanded', 'true');
                lockPage();
                requestAnimationFrame(align);
                monthWheel.focus({ preventScroll: true });
            };
            const close = () => {
                if (sheet.open && typeof sheet.close === 'function') sheet.close();
                else sheet.removeAttribute('open');
            };
            sheet.addEventListener('close', () => {
                opener.setAttribute('aria-expanded', 'false');
                if (returnFocus) opener.focus({ preventScroll: true });
                unlockPage();
            });
            opener.addEventListener('click', open);
            sheet.querySelector('[data-period-cancel]').addEventListener('click', close);
            sheet.addEventListener('click', (event) => {
                if (event.target === sheet) close();
            });
            document.addEventListener('keydown', (event) => {
                if (!sheet.open || event.key !== 'Escape') return;
                event.preventDefault();
                close();
            });
            sheet.querySelector('[data-period-accept]').addEventListener('click', () => {
                returnFocus = false;
                const month = String(selected(monthWheel).dataset.value).padStart(2, '0');
                const year = selected(yearWheel).dataset.value;
                const url = new URL(window.location.href);
                url.searchParams.set('mes', year + '-' + month);
                url.searchParams.delete('m');
                url.searchParams.delete('y');
                window.location.assign(url.toString());
            });
        })();
    </script>
@endsection

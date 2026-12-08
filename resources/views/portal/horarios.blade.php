@extends('portal.layout')

@section('title', 'Horarios · Fintrax Workforce')

@php
    $months = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
    $dayHead = [1 => 'Lun.', 2 => 'Mar.', 3 => 'Mié.', 4 => 'Jue.', 5 => 'Vie.', 6 => 'Sáb.', 7 => 'Dom.'];
    $dayChip = [1 => 'lun.', 2 => 'mar.', 3 => 'mié.', 4 => 'jue.', 5 => 'vie.', 6 => 'sáb.', 7 => 'dom.'];
    $stamp = function ($date, bool $withYear = false) use ($months) {
        return $date->day.' '.$months[$date->month].($withYear ? ' '.$date->year : '');
    };
    $weekRange = function ($start) use ($stamp) {
        $end = $start->addDays(6);
        $crossesYear = $start->year !== $end->year;

        return $stamp($start, $crossesYear).' – '.$stamp($end, $crossesYear);
    };
    $shift = $focusDay->dayOfWeekIso - 1;
    $dateUrl = function ($day, string $vista) use ($selectedStore) {
        $day = $day->startOfDay();
        $params = [
            'vista' => $vista,
            'semana' => $day->startOfWeek(\Carbon\CarbonImmutable::MONDAY)->toDateString(),
            'dia' => $day->toDateString(),
        ];
        if ($selectedStore) {
            $params['establecimiento'] = $selectedStore->id;
        }

        return route('portal.horarios', $params);
    };
    $prevUrl = $vista === 'mios'
        ? $dateUrl($weekStart->subWeek()->addDays($shift), 'mios')
        : $dateUrl($selectedDay->subDay(), 'equipo');
    $nextUrl = $vista === 'mios'
        ? $dateUrl($weekStart->addWeek()->addDays($shift), 'mios')
        : $dateUrl($selectedDay->addDay(), 'equipo');
    $miosUrl = $dateUrl($focusDay, 'mios');
    $equipoUrl = $dateUrl($focusDay, 'equipo');
    $prevLabel = $vista === 'mios' ? 'Semana anterior' : 'Día anterior';
    $nextLabel = $vista === 'mios' ? 'Semana siguiente' : 'Día siguiente';
@endphp

@section('content')
    <div class="screen-head">
        <h1>
            @if($vista === 'equipo' && $selectedStore)
                {{ $selectedStore->name }}
            @else
                Horarios
            @endif
        </h1>
        <div class="cal" data-cal data-selected="{{ $focusDay->toDateString() }}" data-today="{{ $today->toDateString() }}">
            <button type="button" class="cal-open" aria-label="Elegir fecha" aria-expanded="false" aria-controls="cal-panel">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>
            </button>
            <div class="cal-pop" id="cal-panel" hidden role="dialog" aria-label="Calendario">
                <div class="cal-bar">
                    <button type="button" data-cal-month="-1" aria-label="Mes anterior">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
                    </button>
                    <p data-cal-title></p>
                    <button type="button" data-cal-month="1" aria-label="Mes siguiente">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                    </button>
                </div>
                <div class="cal-week" aria-hidden="true"><span>L</span><span>M</span><span>X</span><span>J</span><span>V</span><span>S</span><span>D</span></div>
                <div class="cal-grid" data-cal-grid></div>
                <a class="cal-today" data-cal-today href="{{ $dateUrl($today->startOfDay(), $vista) }}">Hoy</a>
            </div>
        </div>
    </div>

    <nav class="tabs" aria-label="Tipo de horario">
        <a href="{{ $miosUrl }}" @if($vista === 'mios') aria-current="page" @endif>Mis turnos</a>
        <a href="{{ $equipoUrl }}" @if($vista === 'equipo') aria-current="page" @endif>Turnos del equipo</a>
    </nav>

    @if($vista === 'equipo')
        @if($stores->count() > 1)
            <div class="store-switch" aria-label="Establecimiento">
                @foreach($stores as $store)
                    <a href="{{ route('portal.horarios', ['vista' => 'equipo', 'dia' => $selectedDay->toDateString(), 'semana' => $selectedDay->startOfWeek(\Carbon\CarbonImmutable::MONDAY)->toDateString(), 'establecimiento' => $store->id]) }}" @if($selectedStore && (int) $selectedStore->id === (int) $store->id) aria-current="true" @endif>{{ $store->name }}</a>
                @endforeach
            </div>
        @elseif(! $selectedStore)
            <p class="meta">Sin establecimiento asignado ahora mismo.</p>
        @endif
    @endif

    <div @class(['range', 'is-days' => $vista === 'equipo'])>
        @if($vista === 'mios')
            <a class="step" href="{{ $prevUrl }}" aria-label="{{ $prevLabel }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
            </a>
        @endif
        @if($vista === 'mios')
            <nav class="weeks" data-scroll-current aria-label="Semanas">
                @foreach($weeks as $week)
                    <a href="{{ $dateUrl($week['start']->addDays($shift), 'mios') }}" @class(['is-current' => $week['current']]) @if($week['selected']) aria-current="date" @endif @if($week['current']) aria-label="Semana en curso, {{ $weekRange($week['start']) }}" @endif>{{ $weekRange($week['start']) }}</a>
                @endforeach
            </nav>
        @else
            <nav class="daystrip" data-scroll-current aria-label="Días">
                @foreach($teamDays as $day)
                    <a href="{{ $dateUrl($day, 'equipo') }}" @class(['is-today' => $day->isSameDay($today)]) @if($day->isSameDay($selectedDay)) aria-current="date" @endif>{{ $dayChip[$day->dayOfWeekIso] }} {{ $stamp($day) }}</a>
                @endforeach
            </nav>
        @endif
        @if($vista === 'mios')
            <a class="step" href="{{ $nextUrl }}" aria-label="{{ $nextLabel }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
            </a>
        @endif
    </div>

    <div class="schedule" data-nav data-prev="{{ $prevUrl }}" data-next="{{ $nextUrl }}">
        <div @class(['days', 'team-days' => $vista === 'equipo'])>
            @if($vista === 'mios')
                @foreach($days as $day)
                    <section class="day @if($day['date']->isSameDay($today)) is-today @endif">
                        <header><span>{{ $dayHead[$day['date']->dayOfWeekIso] }} {{ $stamp($day['date']) }}</span></header>
                        @forelse($day['items'] as $item)
                            @include('portal._shift', ['item' => $item, 'team' => false])
                        @empty
                            <p class="quiet">Sin turno</p>
                        @endforelse
                    </section>
                @endforeach
            @else
                @forelse($teamItems as $item)
                    @include('portal._shift', ['item' => $item, 'team' => true])
                @empty
                    <p class="quiet">Sin turno</p>
                @endforelse
            @endif
        </div>
    </div>
    <script>
        const centerCurrent = (scroller) => {
            const current = scroller.querySelector('[aria-current="date"]');
            if (!current) return;
            const scrollerBox = scroller.getBoundingClientRect();
            const currentBox = current.getBoundingClientRect();
            const delta = currentBox.left - scrollerBox.left;
            const target = scroller.scrollLeft + delta - (scroller.clientWidth - currentBox.width) / 2;
            scroller.scrollLeft = Math.max(0, target);
        };
        document.querySelectorAll('[data-scroll-current]').forEach((scroller) => {
            centerCurrent(scroller);
            requestAnimationFrame(() => centerCurrent(scroller));
        });
        document.fonts?.ready?.then(() => {
            document.querySelectorAll('[data-scroll-current]').forEach(centerCurrent);
        });

        const cal = document.querySelector('[data-cal]');
        if (cal) {
            const opener = cal.querySelector('.cal-open');
            const panel = cal.querySelector('.cal-pop');
            const title = cal.querySelector('[data-cal-title]');
            const grid = cal.querySelector('[data-cal-grid]');
            const todayLink = cal.querySelector('[data-cal-today]');
            const monthNames = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
            const selected = cal.dataset.selected;
            const today = cal.dataset.today;
            let shown = selected || today;

            const utc = (iso) => {
                const [year, month, day] = iso.split('-').map(Number);
                return new Date(Date.UTC(year, month - 1, day));
            };
            const iso = (date) => {
                const month = String(date.getUTCMonth() + 1).padStart(2, '0');
                const day = String(date.getUTCDate()).padStart(2, '0');
                return date.getUTCFullYear() + '-' + month + '-' + day;
            };
            const urlFor = (day) => {
                const url = new URL(todayLink.href);
                url.searchParams.set('dia', day);
                url.searchParams.set('semana', day);
                return url.toString();
            };
            const render = () => {
                const cursor = utc(shown.slice(0, 7) + '-01');
                title.textContent = monthNames[cursor.getUTCMonth()] + ' ' + cursor.getUTCFullYear();
                const first = (cursor.getUTCDay() + 6) % 7;
                const days = new Date(Date.UTC(cursor.getUTCFullYear(), cursor.getUTCMonth() + 1, 0)).getUTCDate();
                grid.replaceChildren();
                for (let blank = 0; blank < first; blank += 1) {
                    const hole = document.createElement('span');
                    grid.appendChild(hole);
                }
                for (let day = 1; day <= days; day += 1) {
                    const date = new Date(Date.UTC(cursor.getUTCFullYear(), cursor.getUTCMonth(), day));
                    const value = iso(date);
                    const link = document.createElement('a');
                    link.href = urlFor(value);
                    link.textContent = String(day);
                    if (value === selected) link.setAttribute('aria-current', 'date');
                    if (value === today) link.classList.add('is-today');
                    grid.appendChild(link);
                }
            };
            const setOpen = (open) => {
                panel.hidden = !open;
                opener.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open) render();
            };

            opener.addEventListener('click', () => setOpen(panel.hidden));
            cal.querySelectorAll('[data-cal-month]').forEach((button) => {
                button.addEventListener('click', () => {
                    const cursor = utc(shown.slice(0, 7) + '-01');
                    cursor.setUTCMonth(cursor.getUTCMonth() + Number(button.dataset.calMonth));
                    shown = iso(cursor);
                    render();
                });
            });
            document.addEventListener('click', (event) => {
                if (!cal.contains(event.target)) setOpen(false);
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') setOpen(false);
            });
        }

        const schedule = document.querySelector('[data-nav]');
        if (schedule) {
            const prev = schedule.getAttribute('data-prev');
            const next = schedule.getAttribute('data-next');
            let tracking = false;
            let gone = false;
            let locked = '';
            let startX = 0;
            let startY = 0;

            const blocked = (target) => target.closest('a, button, input, select, textarea, label, .weeks, .daystrip, .tabs, .store-switch, .cal, .step');

            const go = (url, direction) => {
                if (!url || gone) return;
                gone = true;
                const days = schedule.querySelector('.days');
                const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                if (!reduce && days) {
                    days.classList.add(direction === 'next' ? 'is-out-next' : 'is-out-prev');
                    window.setTimeout(() => window.location.assign(url), 150);
                    return;
                }
                window.location.assign(url);
            };

            schedule.addEventListener('touchstart', (event) => {
                if (gone || event.touches.length !== 1 || blocked(event.target)) return;
                const x = event.touches[0].clientX;
                if (x < 28 || x > window.innerWidth - 28) return;
                tracking = true;
                locked = '';
                startX = x;
                startY = event.touches[0].clientY;
            }, { passive: true });

            schedule.addEventListener('touchmove', (event) => {
                if (!tracking || event.touches.length !== 1) return;
                const dx = event.touches[0].clientX - startX;
                const dy = event.touches[0].clientY - startY;
                if (!locked) {
                    if (Math.abs(dx) < 12 && Math.abs(dy) < 12) return;
                    locked = Math.abs(dx) > Math.abs(dy) * 1.25 ? 'h' : 'v';
                }
                if (locked === 'h' && event.cancelable) event.preventDefault();
            }, { passive: false });

            schedule.addEventListener('touchend', (event) => {
                if (!tracking) return;
                tracking = false;
                if (locked !== 'h') return;
                const dx = event.changedTouches[0].clientX - startX;
                if (Math.abs(dx) < 56) return;
                go(dx < 0 ? next : prev, dx < 0 ? 'next' : 'prev');
            }, { passive: true });

            schedule.addEventListener('touchcancel', () => {
                tracking = false;
                locked = '';
            });
        }
    </script>
@endsection

@extends('layouts.app')

@section('title', 'Ajustes · Horario y día operativo')

@section('content')
@php
    $canEdit = auth()->user()->hasPermission('settings.workforce_time_control.edit');
@endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        @include('partials.settings-section-tabs', ['group' => 'hr'])
        <div class="mt-3 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Horario y día operativo</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    Define el horario habitual y el inicio del día operativo de cada establecimiento.
                    Ayuda a interpretar turnos nocturnos; no modifica fichajes ni rechaza horas realmente trabajadas.
                </p>
            </div>
            <form method="GET" class="flex items-end gap-2">
                <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Establecimiento
                    <select name="store_id" class="mt-1 block rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" onchange="this.form.submit()">
                        @forelse($stores as $store)
                            <option value="{{ $store->id }}" @selected((int) $selectedStoreId === (int) $store->id)>{{ $store->name }}</option>
                        @empty
                            <option value="">Sin establecimientos</option>
                        @endforelse
                    </select>
                </label>
            </form>
        </div>
        @if($resolved['configured'])
            <p class="mt-2 text-xs text-slate-500">
                Configuración activa · versión {{ $resolved['version'] }} · zona {{ $resolved['timezone'] }}
            </p>
        @else
            <p class="mt-2 text-xs text-amber-700 dark:text-amber-300">
                Este establecimiento aún no tiene horario operativo propio. Los turnos nocturnos se interpretan con la regla estándar (+1 día si fin ≤ inicio).
            </p>
        @endif
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
            <ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    @if($selectedStoreId)
        <form method="POST" action="{{ route('settings.workforce.store-operating-hours.update') }}" class="rounded-2xl bg-white dark:bg-slate-800 p-5 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-5">
            @csrf
            <input type="hidden" name="store_id" value="{{ $selectedStoreId }}">

            <div>
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Horario habitual del establecimiento</h2>
                <p class="text-xs text-slate-500 mt-1">Dato de funcionamiento. No bloquea fichajes fuera de este rango.</p>
                <div class="mt-3 grid grid-cols-1 md:grid-cols-3 gap-3">
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                        Apertura
                        <input type="time" name="opening_time" id="oph_opening_time" value="{{ old('opening_time', $resolved['opening_time']) }}"
                               class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" @disabled(! $canEdit)>
                    </label>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                        Cierre
                        <div class="mt-1 flex items-center gap-2">
                            <input type="time" name="closing_time" id="oph_closing_time" value="{{ old('closing_time', $resolved['closing_time']) }}"
                                   class="w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" @disabled(! $canEdit)>
                            <span id="oph_plus_one_badge" class="hidden shrink-0 rounded-full bg-slate-100 dark:bg-slate-700 px-2 py-1 text-[11px] font-semibold text-slate-700 dark:text-slate-200">+1 día</span>
                        </div>
                    </label>
                    <label class="flex items-end gap-2 text-xs font-semibold text-slate-700 dark:text-slate-300 pb-2">
                        <input type="checkbox" name="closes_next_day" id="oph_closes_next_day" value="1" class="rounded border-slate-300"
                               @checked(old('closes_next_day', $resolved['closes_next_day'])) @disabled(! $canEdit)>
                        <span>Cierra después de medianoche <span id="oph_closes_hint" class="font-normal text-slate-500"></span></span>
                    </label>
                </div>
                <div id="oph_equal_hours_box" class="mt-3 hidden rounded-xl border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 px-3 py-3 space-y-2">
                    <p class="text-xs font-semibold text-amber-900 dark:text-amber-100">Apertura y cierre son iguales. Elige una opción:</p>
                    <label class="flex items-center gap-2 text-xs text-amber-900 dark:text-amber-100">
                        <input type="radio" name="equal_hours_intent" value="full_day" class="oph-equal-intent"
                               @checked(old('equal_hours_intent') === 'full_day') @disabled(! $canEdit)>
                        24 horas (cierra al día siguiente, +1 día)
                    </label>
                    <label class="flex items-center gap-2 text-xs text-amber-900 dark:text-amber-100">
                        <input type="radio" name="equal_hours_intent" value="clear" class="oph-equal-intent"
                               @checked(old('equal_hours_intent') === 'clear') @disabled(! $canEdit)>
                        Horario vacío (sin apertura/cierre definidos)
                    </label>
                </div>
                <p class="mt-2 text-[11px] text-slate-500">
                    Vista previa: <span id="oph_preview" class="font-semibold text-slate-700 dark:text-slate-200">—</span>
                    · Ejemplos: tienda 10:00–22:00 · restaurante 11:00–01:00 (+1 día).
                </p>
            </div>

            <div>
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Día operativo</h2>
                <p class="text-xs text-slate-500 mt-1">
                    Referencia visual para organizar la planificación y asociar turnos nocturnos.
                    No redefine timestamps ni períodos mensuales cerrados.
                </p>
                <div class="mt-3 grid grid-cols-1 md:grid-cols-2 gap-3">
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                        Hora de inicio del día operativo
                        <input type="time" name="operational_day_start" value="{{ old('operational_day_start', $resolved['operational_day_start'] ?? '04:00') }}"
                               class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" @disabled(! $canEdit)>
                    </label>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                        Zona horaria
                        <select name="timezone" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" @disabled(! $canEdit)>
                            @foreach($timezones as $tz)
                                <option value="{{ $tz }}" @selected(old('timezone', $resolved['timezone']) === $tz)>{{ $tz }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <p class="mt-2 text-[11px] text-slate-500">Ejemplo: día operativo 04:00 → 04:00 del día siguiente.</p>
            </div>

            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300">
                Nota del cambio (auditoría)
                <input type="text" name="change_notes" value="{{ old('change_notes') }}" maxlength="500"
                       class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" @disabled(! $canEdit)
                       placeholder="Opcional">
            </label>

            @if($canEdit)
                <div class="flex justify-end">
                    <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white">Guardar versión</button>
                </div>
            @endif
        </form>

        @if($history->isNotEmpty())
            <section class="rounded-2xl bg-white dark:bg-slate-800 p-5 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Historial de vigencia</h2>
                <p class="text-xs text-slate-500 mt-1">Cambiar hoy no reinterpreta silenciosamente meses anteriores.</p>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-left text-xs">
                        <thead class="text-slate-500">
                            <tr>
                                <th class="py-2 pr-3">Versión</th>
                                <th class="py-2 pr-3">Vigencia</th>
                                <th class="py-2 pr-3">Apertura</th>
                                <th class="py-2 pr-3">Cierre</th>
                                <th class="py-2 pr-3">Día operativo</th>
                                <th class="py-2">Nota</th>
                            </tr>
                        </thead>
                        <tbody class="text-slate-800 dark:text-slate-100">
                            @foreach($history as $row)
                                <tr class="border-t border-slate-100 dark:border-slate-700">
                                    <td class="py-2 pr-3 font-semibold">v{{ $row->version }}@if($row->is_active) · activa @endif</td>
                                    <td class="py-2 pr-3">
                                        {{ optional($row->effective_from)->timezone('Europe/Madrid')->format('d/m/Y H:i') }}
                                        →
                                        {{ $row->effective_to ? $row->effective_to->timezone('Europe/Madrid')->format('d/m/Y H:i') : 'vigente' }}
                                    </td>
                                    <td class="py-2 pr-3">{{ $row->openingTimeHm() ?: '—' }}</td>
                                    <td class="py-2 pr-3">{{ $row->closingTimeHm() ?: '—' }}{{ $row->closes_next_day ? ' +1d' : '' }}</td>
                                    <td class="py-2 pr-3">{{ $row->operationalDayStartHm() ?: '—' }}</td>
                                    <td class="py-2">{{ $row->change_notes ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endif
</div>
@if($selectedStoreId && $canEdit)
@push('scripts')
<script>
(function () {
  const opening = document.getElementById('oph_opening_time');
  const closing = document.getElementById('oph_closing_time');
  const closesCb = document.getElementById('oph_closes_next_day');
  const badge = document.getElementById('oph_plus_one_badge');
  const hint = document.getElementById('oph_closes_hint');
  const equalBox = document.getElementById('oph_equal_hours_box');
  const preview = document.getElementById('oph_preview');
  if (!opening || !closing || !closesCb) return;

  function toMins(v) {
    if (!v || v.indexOf(':') < 0) return null;
    const [h, m] = v.split(':').map(Number);
    return h * 60 + m;
  }

  function sync() {
    const o = toMins(opening.value);
    const c = toMins(closing.value);
    const intents = document.querySelectorAll('.oph-equal-intent');

    if (o === null || c === null) {
      equalBox?.classList.add('hidden');
      badge?.classList.add('hidden');
      closesCb.checked = false;
      closesCb.disabled = false;
      if (hint) hint.textContent = '';
      if (preview) preview.textContent = '—';
      intents.forEach((el) => { el.checked = false; el.disabled = true; });
      return;
    }

    if (c < o) {
      // Cierre al día siguiente automático.
      equalBox?.classList.add('hidden');
      closesCb.checked = true;
      closesCb.disabled = true;
      badge?.classList.remove('hidden');
      if (hint) hint.textContent = '(detectado automáticamente)';
      intents.forEach((el) => { el.checked = false; el.disabled = true; });
      if (preview) preview.textContent = opening.value + '–' + closing.value + ' (+1 día)';
      return;
    }

    if (c === o) {
      closesCb.disabled = true;
      closesCb.checked = Array.from(intents).some((el) => el.value === 'full_day' && el.checked);
      badge?.classList.toggle('hidden', !closesCb.checked);
      equalBox?.classList.remove('hidden');
      intents.forEach((el) => { el.disabled = false; });
      if (hint) hint.textContent = '(elige abajo)';
      const full = Array.from(intents).find((el) => el.value === 'full_day' && el.checked);
      const clear = Array.from(intents).find((el) => el.value === 'clear' && el.checked);
      if (preview) {
        if (full) preview.textContent = opening.value + '–' + closing.value + ' (+1 día, 24 h)';
        else if (clear) preview.textContent = 'sin horario definido';
        else preview.textContent = opening.value + '–' + closing.value + ' · pendiente de elección';
      }
      return;
    }

    // Mismo día civil.
    equalBox?.classList.add('hidden');
    closesCb.checked = false;
    closesCb.disabled = true;
    badge?.classList.add('hidden');
    if (hint) hint.textContent = '(mismo día)';
    intents.forEach((el) => { el.checked = false; el.disabled = true; });
    if (preview) preview.textContent = opening.value + '–' + closing.value;
  }

  ['change', 'input'].forEach((ev) => {
    opening.addEventListener(ev, sync);
    closing.addEventListener(ev, sync);
  });
  document.querySelectorAll('.oph-equal-intent').forEach((el) => el.addEventListener('change', sync));

  // Checkbox deshabilitado no se envía: hidden mirror cuando está forzado a true.
  const form = opening.closest('form');
  if (form) {
    form.addEventListener('submit', function () {
      sync();
      let mirror = form.querySelector('input[name="closes_next_day"][data-oph-mirror]');
      if (closesCb.disabled && closesCb.checked) {
        if (!mirror) {
          mirror = document.createElement('input');
          mirror.type = 'hidden';
          mirror.name = 'closes_next_day';
          mirror.value = '1';
          mirror.setAttribute('data-oph-mirror', '1');
          form.appendChild(mirror);
        }
      } else if (mirror) {
        mirror.remove();
      }
    });
  }

  sync();
})();
</script>
@endpush
@endif
@endsection

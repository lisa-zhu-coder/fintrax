@php
    $bg = $shift->role?->color ?: '#64748B';
    $hex = ltrim($bg, '#');
    if (strlen($hex) === 6) {
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        $yiq = (($r * 299) + ($g * 587) + ($b * 114)) / 1000;
        $fg = $yiq >= 160 ? '#0f172a' : '#ffffff';
    } else {
        $fg = '#ffffff';
    }
    $label = $shift->role?->name ?: 'Turno';
    // Los slots se guardan en hora de pared Europe/Madrid; no reinterpretar como UTC.
    $startAt = \Carbon\CarbonImmutable::parse($slot->getRawOriginal('starts_at'), 'Europe/Madrid');
    $endAt = \Carbon\CarbonImmutable::parse($slot->getRawOriginal('ends_at'), 'Europe/Madrid');
    $start = $startAt->format('H:i');
    $end = $endAt->format('H:i');
    $crossesMidnight = $startAt->toDateString() !== $endAt->toDateString();
    $endLabel = $end.($crossesMidnight ? ' +1d' : '');
    $slotList = $shift->slots->map(function ($s) {
        $st = $s->startsInstant();
        $en = $s->endsInstant();
        $next = $st->toDateString() !== $en->toDateString();
        $startOff = $s->starts_utc_offset_minutes;
        $endOff = $s->ends_utc_offset_minutes;
        $oph = app(\App\Services\Workforce\StoreOperatingHoursService::class);

        return [
            'starts_at' => \Carbon\CarbonImmutable::parse($s->getRawOriginal('starts_at'), 'Europe/Madrid')->format('Y-m-d H:i:s'),
            'ends_at' => \Carbon\CarbonImmutable::parse($s->getRawOriginal('ends_at'), 'Europe/Madrid')->format('Y-m-d H:i:s'),
            'start_time' => $st->format('H:i'),
            'end_time' => $en->format('H:i'),
            'crosses_midnight' => $next,
            'starts_utc_offset_minutes' => $startOff,
            'ends_utc_offset_minutes' => $endOff,
            'start_offset' => $startOff !== null ? $oph->minutesToOffset((int) $startOff) : null,
            'end_offset' => $endOff !== null ? $oph->minutesToOffset((int) $endOff) : null,
            'duration_minutes' => $s->durationMinutes(),
        ];
    })->values();
@endphp
<div class="schedule-shift mb-1.5 rounded-lg px-2 py-1.5 text-[11px] font-semibold shadow-sm cursor-pointer select-none ring-1 ring-black/5"
     style="background-color: {{ $bg }}; color: {{ $fg }};"
     draggable="{{ ($canEdit ?? false) ? 'true' : 'false' }}"
     data-kind="shift"
     data-shift-id="{{ $shift->id }}"
     data-employee-id="{{ $shift->employee_id }}"
     data-role-id="{{ $shift->schedule_role_id }}"
     data-break="{{ $shift->planned_break_minutes }}"
     data-notes="{{ e($shift->notes) }}"
     data-starts-at="{{ $slot->starts_at->toIso8601String() }}"
     data-ends-at="{{ $slot->ends_at->toIso8601String() }}"
     data-slots='@json($slotList)'
     title="{{ $label }} {{ $start }}–{{ $endLabel }}">
    <div class="flex items-center justify-between gap-1">
        <span class="tabular-nums">{{ $start }}–{{ $end }}@if($crossesMidnight)<span class="opacity-90"> +1d</span>@endif</span>
        @if(($canDelete ?? false) && $shift->slots->count() <= 1)
            <button type="button" class="schedule-shift-delete opacity-70 hover:opacity-100" data-shift-id="{{ $shift->id }}" title="Eliminar">×</button>
        @endif
    </div>
    <div class="truncate opacity-95">{{ $label }}</div>
</div>

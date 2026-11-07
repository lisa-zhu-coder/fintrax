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
    $slotList = $shift->slots->map(function ($s) {
        $st = \Carbon\CarbonImmutable::parse($s->getRawOriginal('starts_at'), 'Europe/Madrid');
        $en = \Carbon\CarbonImmutable::parse($s->getRawOriginal('ends_at'), 'Europe/Madrid');

        return [
            'starts_at' => $st->format('Y-m-d H:i:s'),
            'ends_at' => $en->format('Y-m-d H:i:s'),
            'start_time' => $st->format('H:i'),
            'end_time' => $en->format('H:i'),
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
     title="{{ $label }} {{ $start }}–{{ $end }}">
    <div class="flex items-center justify-between gap-1">
        <span class="tabular-nums">{{ $start }}–{{ $end }}</span>
        @if(($canEdit ?? false) && $shift->slots->count() <= 1)
            <button type="button" class="schedule-shift-delete opacity-70 hover:opacity-100" data-shift-id="{{ $shift->id }}" title="Eliminar">×</button>
        @endif
    </div>
    <div class="truncate opacity-95">{{ $label }}</div>
</div>

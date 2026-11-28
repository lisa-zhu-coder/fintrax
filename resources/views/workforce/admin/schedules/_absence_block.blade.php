<div class="schedule-absence mb-1.5 rounded-lg bg-slate-300 dark:bg-slate-600 px-2 py-1.5 text-[11px] font-semibold text-slate-800 dark:text-slate-100 cursor-pointer select-none ring-1 ring-slate-400/40"
     data-kind="absence"
     data-absence-id="{{ $absence->id }}"
     data-employee-id="{{ $absence->employee_id }}"
     data-absence-type-id="{{ $absence->absence_type_id }}"
     data-starts-on="{{ \Carbon\CarbonImmutable::parse($absence->getRawOriginal('starts_on'), 'Europe/Madrid')->toDateString() }}"
     data-ends-on="{{ \Carbon\CarbonImmutable::parse($absence->getRawOriginal('ends_on'), 'Europe/Madrid')->toDateString() }}"
     data-coverage-mode="{{ $absence->coverage_mode }}"
     data-covered-minutes="{{ $absence->covered_minutes }}"
     data-notes="{{ e($absence->notes) }}"
     title="Ausencia (siempre en gris)">
    <div class="flex items-center justify-between gap-1">
        <span class="truncate">{{ $absence->type?->name ?? 'Ausencia' }}</span>
        @if($canDelete ?? false)
            <button type="button" class="schedule-absence-delete opacity-70 hover:opacity-100 text-rose-700 dark:text-rose-300" data-absence-id="{{ $absence->id }}" title="Eliminar">×</button>
        @endif
    </div>
    <div class="text-[10px] font-medium opacity-80">
        @if($absence->coverage_mode === 'half') Medio día
        @elseif($absence->coverage_mode === 'custom') Personalizado
        @else Todo el día
        @endif
    </div>
</div>

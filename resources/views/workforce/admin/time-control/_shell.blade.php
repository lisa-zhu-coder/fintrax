{{-- Barra superior compacta tipo Skello (identidad Fintrax). --}}
@php
    use App\Support\Workforce\TimeControlNav;
    $shellTab = $shellTab ?? TimeControlNav::TAB_JORNADA;
    $shellContext = $shellContext ?? [];
    $shellWeekLabel = $shellWeekLabel ?? '';
    $shellWeekNumber = $shellWeekNumber ?? null;
    $shellPrev = $shellPrev ?? '#';
    $shellNext = $shellNext ?? '#';
    $shellConfirmId = $shellConfirmId ?? null;
    $shellConfirmLabel = $shellConfirmLabel ?? 'Confirmar jornada';
    $shellStoreForm = $shellStoreForm ?? null; // HTML form extras opcional
@endphp
<div class="tc-shell rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-visible relative z-20">
    <div class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-slate-100 dark:border-slate-700">
        <div class="flex items-center gap-1 shrink-0">
            <a href="{{ $shellPrev }}" class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700" title="Semana anterior">←</a>
            <div class="text-sm font-semibold text-[#224D5F] dark:text-slate-100 tabular-nums whitespace-nowrap">{{ $shellWeekLabel }}</div>
            <a href="{{ $shellNext }}" class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700" title="Semana siguiente">→</a>
            @if($shellWeekNumber)
                <span class="ml-1 rounded-md bg-slate-100 dark:bg-slate-700 px-2 py-1 text-[11px] font-bold text-[#224D5F] dark:text-brand-200">Semana {{ $shellWeekNumber }}</span>
            @endif
        </div>

        <div class="flex-1 flex justify-center min-w-[12rem]">
            @include('workforce.admin.time-control._tabs', [
                'activeTab' => $shellTab,
                'tabContext' => $shellContext,
                'centered' => true,
            ])
        </div>

        <div class="flex items-center gap-1.5 shrink-0 ml-auto">
            @if(!empty($canExport))
                <button type="button" data-open-export class="inline-flex h-8 items-center gap-1 rounded-lg px-2.5 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700" title="Descargar fichajes">
                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 3a1 1 0 011 1v7.586l2.293-2.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4A1 1 0 116.707 9.293L9 11.586V4a1 1 0 011-1z"/><path d="M4 15a1 1 0 011-1h10a1 1 0 110 2H5a1 1 0 01-1-1z"/></svg>
                    <span class="hidden sm:inline">Descargar</span>
                </button>
            @endif
            @if($shellConfirmId && !empty($canReconcile))
                <button type="button" id="{{ $shellConfirmId }}" class="inline-flex h-8 items-center rounded-lg bg-[#25AD9F] px-3 text-xs font-bold text-white hover:opacity-90 shadow-sm">
                    {{ $shellConfirmLabel }}
                </button>
            @endif
        </div>
    </div>

    @if(!empty($shellFilters))
        <div class="px-3 py-2 border-b border-slate-100 dark:border-slate-700">
            {!! $shellFilters !!}
        </div>
    @endif
</div>

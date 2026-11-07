@php
    use App\Support\Workforce\TimeControlNav;
    $user = auth()->user();
    $tabs = TimeControlNav::mainTabsFor($user);
    $active = $activeTab ?? TimeControlNav::activeTabFromRequest(request());
    $context = $tabContext ?? TimeControlNav::sharedContext(request(), $tabContextExtra ?? []);
    $pendingIncidents = $pendingIncidentsBadge ?? null;
@endphp
@if(count($tabs) > 0)
<nav class="flex flex-wrap gap-1 border-b border-slate-200 dark:border-slate-700" aria-label="Control horario">
    @foreach($tabs as $tab)
        @php
            $isActive = $active === $tab['key'];
            $href = TimeControlNav::urlForTab($tab['key'], $context);
        @endphp
        <a
            href="{{ $href }}"
            @class([
                'inline-flex items-center gap-2 px-4 py-2.5 text-sm font-semibold border-b-2 -mb-px transition-colors',
                'border-[#25AD9F] text-[#224D5F] dark:text-brand-300' => $isActive,
                'border-transparent text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200' => ! $isActive,
            ])
            @if($isActive) aria-current="page" @endif
        >
            {{ $tab['label'] }}
            @if($tab['key'] === TimeControlNav::TAB_INCIDENTS && $pendingIncidents !== null && (int) $pendingIncidents > 0)
                <span class="rounded-full bg-orange-600 px-2 py-0.5 text-[10px] font-bold text-white">{{ $pendingIncidents }}</span>
            @endif
        </a>
    @endforeach
</nav>
@endif

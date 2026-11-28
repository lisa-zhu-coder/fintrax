@php
    use App\Support\Workforce\TimeControlNav;
    $user = auth()->user();
    $tabs = TimeControlNav::mainTabsFor($user);
    $active = $activeTab ?? TimeControlNav::activeTabFromRequest(request());
    $context = $tabContext ?? TimeControlNav::sharedContext(request(), $tabContextExtra ?? []);
    $centered = $centered ?? false;
@endphp
@if(count($tabs) > 0)
<nav @class([
        'flex gap-0',
        'justify-center' => $centered,
        'flex-wrap border-b border-slate-200 dark:border-slate-700' => ! $centered,
    ]) aria-label="Control horario">
    @foreach($tabs as $tab)
        @php
            $isActive = $active === $tab['key'];
            $href = TimeControlNav::urlForTab($tab['key'], $context);
        @endphp
        <a
            href="{{ $href }}"
            @class([
                'inline-flex items-center px-4 py-2 text-sm font-semibold border-b-2 -mb-px transition-colors',
                'border-[#25AD9F] text-[#224D5F] dark:text-brand-200' => $isActive,
                'border-transparent text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200' => ! $isActive,
            ])
            @if($isActive) aria-current="page" @endif
        >
            {{ $tab['label'] }}
        </a>
    @endforeach
</nav>
@endif

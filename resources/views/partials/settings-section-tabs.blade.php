@php
    use App\Support\SettingsNavigation;
    $groupKey = $group ?? '';
@endphp

@if($groupKey === 'hr')
    @php $hrNav = SettingsNavigation::hrNavigation(); @endphp
    @if(count($hrNav['categories']) > 0)
        <nav class="space-y-2" aria-label="Ajustes RR. HH.">
            <div class="flex gap-1 overflow-x-auto pb-px scrollbar-thin" style="scrollbar-width: thin;" role="tablist" aria-label="Categorías">
                @foreach($hrNav['categories'] as $category)
                    <a href="{{ $category['href'] }}"
                       role="tab"
                       aria-selected="{{ $category['active'] ? 'true' : 'false' }}"
                       class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-3 py-1.5 text-xs sm:text-sm font-semibold ring-1 transition
                       {{ $category['active']
                            ? 'bg-[#25AD9F] text-white ring-[#25AD9F]'
                            : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 ring-slate-200 dark:ring-slate-600 hover:bg-slate-50 dark:hover:bg-slate-700' }}">
                        {{ $category['label'] }}
                    </a>
                @endforeach
            </div>

            @if(count($hrNav['subtabs']) > 1)
                <div class="flex gap-1 overflow-x-auto border-b border-slate-200 dark:border-slate-600 pb-px scrollbar-thin" style="scrollbar-width: thin;" role="tablist" aria-label="Apartados">
                    @foreach($hrNav['subtabs'] as $tab)
                        <a href="{{ $tab['href'] }}"
                           role="tab"
                           aria-selected="{{ $tab['active'] ? 'true' : 'false' }}"
                           class="inline-flex shrink-0 items-center whitespace-nowrap border-b-2 px-3 py-1.5 text-sm font-medium transition-colors -mb-px
                           {{ $tab['active']
                                ? 'border-[#25AD9F] text-[#224D5F] dark:text-teal-300'
                                : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700 dark:text-slate-400 dark:hover:border-slate-500 dark:hover:text-slate-200' }}">
                            {{ $tab['label'] }}
                        </a>
                    @endforeach
                </div>
            @elseif(count($hrNav['subtabs']) === 1)
                <p class="text-xs text-slate-500 dark:text-slate-400 px-0.5">
                    {{ $hrNav['subtabs'][0]['label'] }}
                </p>
            @endif
        </nav>
    @endif
@else
    @php $tabs = SettingsNavigation::tabsFor($groupKey); @endphp
    @if($tabs->count() > 1)
        <nav class="mb-1 -mx-1 border-b border-slate-200 dark:border-slate-600" aria-label="Ajustes del módulo">
            <div class="flex gap-1 overflow-x-auto px-1 pb-px scrollbar-thin" style="scrollbar-width: thin;">
                @foreach($tabs as $tab)
                    <a href="{{ $tab['href'] }}"
                       class="inline-flex shrink-0 items-center whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium transition-colors -mb-px {{ $tab['active'] ? 'border-[#25AD9F] text-[#224D5F] dark:text-teal-300' : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700 dark:text-slate-400 dark:hover:border-slate-500 dark:hover:text-slate-200' }}">
                        {{ $tab['label'] }}
                    </a>
                @endforeach
            </div>
        </nav>
    @endif
@endif

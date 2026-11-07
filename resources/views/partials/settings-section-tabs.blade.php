@php
    use App\Support\SettingsNavigation;
    $tabs = SettingsNavigation::tabsFor($group ?? '');
@endphp

@if($tabs->count() > 1)
<nav class="mb-4 -mx-1 border-b border-slate-200 dark:border-slate-600" aria-label="Ajustes del módulo">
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

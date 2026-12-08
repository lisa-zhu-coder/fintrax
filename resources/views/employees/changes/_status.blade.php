@php
    $tone = match ($status ?? '') {
        'approved' => 'bg-emerald-50 text-emerald-800 ring-emerald-100 dark:bg-emerald-900/30 dark:text-emerald-200 dark:ring-emerald-800/40',
        'rejected' => 'bg-rose-50 text-rose-800 ring-rose-100 dark:bg-rose-900/30 dark:text-rose-200 dark:ring-rose-800/40',
        'cancelled' => 'bg-slate-100 text-slate-600 ring-slate-200 dark:bg-slate-700 dark:text-slate-300 dark:ring-slate-600',
        default => 'bg-amber-50 text-amber-800 ring-amber-100 dark:bg-amber-900/30 dark:text-amber-200 dark:ring-amber-800/40',
    };
@endphp
<span class="inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide ring-1 {{ $tone }}">{{ $label }}</span>

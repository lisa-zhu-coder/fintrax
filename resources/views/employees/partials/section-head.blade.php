@php
    $tag = in_array($tag ?? 'h2', ['h2', 'h3', 'p'], true) ? ($tag ?? 'h2') : 'h2';
    $icon = $icon ?? null;
@endphp
<div class="ef-section-head">
    @if($icon)
    <span class="ef-section-mark" aria-hidden="true">
        @switch($icon)
            @case('user')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="3.1"/><path d="M5.5 19.2c.8-3 3.2-4.7 6.5-4.7s5.7 1.7 6.5 4.7"/></svg>
                @break
            @case('briefcase')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="7.5" width="17" height="12" rx="2"/><path d="M8.5 7.5V6.2A1.7 1.7 0 0 1 10.2 4.5h3.6A1.7 1.7 0 0 1 15.5 6.2v1.3M3.5 12.5h17"/></svg>
                @break
            @case('building')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 20.5h15"/><rect x="6" y="3.5" width="12" height="17" rx="1.2"/><path d="M9 7.5h1.5M13.5 7.5H15M9 11h1.5M13.5 11H15M9 14.5h1.5M13.5 14.5H15"/></svg>
                @break
            @case('pin')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21s6-5.1 6-10a6 6 0 1 0-12 0c0 4.9 6 10 6 10Z"/><circle cx="12" cy="11" r="1.8"/></svg>
                @break
            @case('clock')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="8"/><path d="M12 8v4.2l2.6 1.6"/></svg>
                @break
            @case('wallet')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="6.5" width="17" height="12" rx="2"/><path d="M3.5 10.5h17"/><circle cx="16.2" cy="14.2" r="0.9" fill="currentColor" stroke="none"/></svg>
                @break
            @case('shirt')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8.2 5.2 6 6.4 3.8 10.2l2.4 1.4 1.1-1.6V19h9.4V10l1.1 1.6 2.4-1.4L18 6.4l-2.2-1.2a4.2 4.2 0 0 1-7.6 0Z"/></svg>
                @break
            @case('key')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="12" r="3.2"/><path d="M11 12h9.2M17.2 12v2.4M14.6 12v1.8"/></svg>
                @break
            @case('file')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7 3.8h6.2L19 9.6V20a1.2 1.2 0 0 1-1.2 1.2H7A1.2 1.2 0 0 1 5.8 20V5A1.2 1.2 0 0 1 7 3.8Z"/><path d="M13 3.8V9.6h6"/></svg>
                @break
            @case('bank')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 9.5h16M6 9.5V18M10 9.5V18M14 9.5V18M18 9.5V18M4.5 18h15M12 4.2 4.2 8h15.6L12 4.2Z"/></svg>
                @break
            @case('id')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="5.5" width="17" height="13" rx="2"/><circle cx="9" cy="12" r="1.8"/><path d="M13 10.2h4.2M13 13.6h4.2"/></svg>
                @break
        @endswitch
    </span>
    @endif
    <{{ $tag }} class="ef-section-title">{{ $title }}</{{ $tag }}>
</div>

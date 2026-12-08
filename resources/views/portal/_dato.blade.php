@php
    $key = $field['key'] ?? null;
    $pendingId = $key ? ($pending[$key] ?? null) : null;
@endphp
@if($key)
    <a @class(['field', 'field-change', 'is-wrap' => $field['wrap']]) href="{{ $pendingId ? route('portal.changes.show', $pendingId) : route('portal.changes.create', $key) }}" aria-label="{{ $pendingId ? 'Ver solicitud de '.$field['label'] : 'Solicitar cambio de '.$field['label'] }}">
        <span class="field-copy">
            <span class="field-label">{{ $field['label'] }}</span>
            <span @class(['field-value', 'is-empty' => $field['value'] === null])>{{ $field['value'] ?? 'Sin dato' }}</span>
            @if($pendingId)<span class="request-status is-pending">En revisión</span>@endif
        </span>
        <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
    </a>
@else
    <div @class(['field', 'is-wrap' => $field['wrap']])>
        <span class="field-label">{{ $field['label'] }}</span>
        <span @class(['field-value', 'is-empty' => $field['value'] === null])>{{ $field['value'] ?? 'Sin dato' }}</span>
    </div>
@endif

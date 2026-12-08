@php
    $isAi = ($source ?? null) === 'ai';
    $done = (bool) ($done ?? false);
    $title = $done
        ? ($isAi ? 'Leído con IA' : 'Leído con reglas')
        : ($isAi ? 'Lectura con IA' : 'Lectura con reglas');
    $hint = $done
        ? ($isAi ? 'Esta factura la ha leído el modelo de inteligencia artificial.' : 'Esta factura la ha leído el lector automático anterior.')
        : ($isAi ? 'Las facturas que subas las lee este modelo.' : 'No hay una conexión de IA activa. Se usa el lector automático anterior.');
@endphp
<span class="inline-flex max-w-full items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $isAi ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-amber-50 text-amber-900 ring-amber-200' }}" title="{{ $hint }}">
    @if($isAi)
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path d="M12 2.5 13.8 8.2 19.5 10 13.8 11.8 12 17.5 10.2 11.8 4.5 10 10.2 8.2 12 2.5Z" fill="currentColor"/>
            <path d="M18.5 14.5 19.3 16.7 21.5 17.5 19.3 18.3 18.5 20.5 17.7 18.3 15.5 17.5 17.7 16.7 18.5 14.5Z" fill="currentColor"/>
        </svg>
    @else
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path d="M7 3.5h7.2L19 8.3V20.5H7V3.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
            <path d="M14 3.8V8.2H18.4M9.2 12.2h6.2M9.2 15.6h6.2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
        </svg>
    @endif
    <span>{{ $title }}</span>
    @if($isAi && ! empty($label))
        <span class="truncate font-medium text-emerald-700">{{ $label }}</span>
    @endif
</span>

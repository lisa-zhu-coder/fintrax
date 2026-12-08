@extends('portal.layout')

@section('title', 'Datos bancarios · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ route('portal.perfil') }}">Mi perfil</a>
    <h1>Datos bancarios</h1>
    <section class="block">
        <dl class="facts">
            <div class="is-wide">
                <dt>IBAN</dt>
                <dd id="iban-value" @class(['is-empty' => $masked === null])>{{ $masked ?? 'Sin IBAN en la ficha' }}</dd>
            </div>
        </dl>
        @if($masked)
            <button type="button" class="text-action" id="iban-toggle" data-mask="{{ $masked }}" data-url="{{ route('portal.perfil.iban') }}">Ver IBAN</button>
        @endif
        <a class="pin-more" href="{{ $pendingId ? route('portal.changes.show', $pendingId) : route('portal.changes.create', 'iban') }}">
            <span>{{ $pendingId ? 'IBAN en revisión' : 'Solicitar cambio de IBAN' }}</span>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
    </section>
    @if($masked)
        <script>
            document.getElementById('iban-toggle').addEventListener('click', async function () {
                const button = this;
                const value = document.getElementById('iban-value');
                if (button.dataset.shown === '1') {
                    value.textContent = button.dataset.mask;
                    button.dataset.shown = '0';
                    button.textContent = 'Ver IBAN';
                    return;
                }
                const response = await fetch(button.dataset.url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin'
                });
                if (!response.ok) return;
                const data = await response.json();
                if (typeof data.iban === 'string' && data.iban !== '') {
                    value.textContent = data.iban;
                    button.dataset.shown = '1';
                    button.textContent = 'Ocultar IBAN';
                }
            });
        </script>
    @endif
</div>
@endsection

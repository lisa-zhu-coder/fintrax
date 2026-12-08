@extends('portal.layout')

@section('title', $label.' · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ route('portal.perfil.solicitudes') }}">Mis solicitudes</a>
    <h1>{{ $label }}</h1>
    @if($errors->any())
        <p class="alert">{{ $errors->first() }}</p>
    @endif
    <section class="block request-detail">
        <header class="request-head">
            <span class="request-status is-{{ $row->status }}">{{ $status }}</span>
        </header>
        <dl class="facts">
            <div>
                <dt>Fecha de solicitud</dt>
                <dd>{{ $requestedOn }}</dd>
            </div>
            <div class="is-wide">
                <dt>Valor al solicitar</dt>
                <dd>{{ $baseline }}</dd>
            </div>
            <div class="is-wide">
                <dt>Valor solicitado</dt>
                <dd>{{ $proposed }}</dd>
            </div>
            <div class="is-wide">
                <dt>Valor oficial actual</dt>
                <dd>{{ $current }}</dd>
            </div>
            @if($decidedOn)
                <div>
                    <dt>Fecha de resolución</dt>
                    <dd>{{ $decidedOn }}</dd>
                </div>
            @endif
        </dl>
        @if($reason)
            <p>{{ $reason }}</p>
        @endif
        @if($row->status === 'pending')
            <button class="pin-more" id="cancel-open" type="button">
                <span>Cancelar solicitud</span>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
            </button>
        @endif
    </section>
    @if($row->status === 'pending')
        <dialog class="sheet-dialog" id="cancel-dialog">
            <h2>Cancelar solicitud</h2>
            <p>Si la cancelas, el dato de la ficha no cambiará.</p>
            <form method="POST" action="{{ route('portal.changes.cancel', $row) }}">
                @csrf
                <div class="dialog-actions">
                    <button class="btn secondary" type="button" data-close-dialog>Volver</button>
                    <button class="btn danger" type="submit">Cancelar solicitud</button>
                </div>
            </form>
        </dialog>
        <script>
            (function () {
                const dialog = document.getElementById('cancel-dialog');
                document.getElementById('cancel-open')?.addEventListener('click', () => dialog.showModal());
                dialog.querySelector('[data-close-dialog]')?.addEventListener('click', () => dialog.close());
            })();
        </script>
    @endif
</div>
@endsection

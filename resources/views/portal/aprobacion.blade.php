@extends('portal.layout')

@section('title', $label.' · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ route('portal.approvals.index') }}">Solicitudes por aprobar</a>
    <h1>{{ $label }}</h1>
    @if($errors->any())
        <p class="alert">{{ $errors->first() }}</p>
    @endif
    <section class="block request-detail">
        <header class="request-head">
            <span class="request-status is-{{ $change->status }}">{{ $status }}</span>
        </header>
        <dl class="facts">
            <div>
                <dt>Empleado</dt>
                <dd>{{ $employee }}</dd>
            </div>
            <div>
                <dt>Fecha</dt>
                <dd>{{ $date }}</dd>
            </div>
            <div class="is-wide">
                <dt>Valor al solicitar</dt>
                <dd id="baseline-value">{{ $baseline }}</dd>
            </div>
            <div class="is-wide">
                <dt>Valor solicitado</dt>
                <dd id="proposed-value">{{ $proposed }}</dd>
            </div>
            <div class="is-wide">
                <dt>Valor oficial actual</dt>
                <dd id="current-value">{{ $current }}</dd>
            </div>
        </dl>
        @if($sensitive)
            <button class="reveal" id="reveal-values" type="button">Mostrar valores protegidos</button>
        @endif
        @if($conflict)
            <p class="alert">Los datos oficiales han cambiado desde que se envió la solicitud.</p>
        @endif
    </section>
    @if($pending && ! $conflict)
        <button class="btn" id="approve-open" type="button">Aprobar</button>
        <dialog class="sheet-dialog" id="approve-dialog">
            <h2>Aprobar solicitud</h2>
            <p>¿Quieres aprobar este cambio de {{ $label }} para {{ $employee }}?</p>
            <form method="POST" action="{{ route('portal.approvals.approve', $change) }}">
                @csrf
                <div class="dialog-actions">
                    <button class="btn secondary" type="button" data-close-dialog>Cancelar</button>
                    <button class="btn" type="submit">Aprobar</button>
                </div>
            </form>
        </dialog>
    @endif
    @if($pending)
        <button class="btn secondary" id="reject-open" type="button">Rechazar</button>
        <dialog class="sheet-dialog" id="reject-dialog">
            <h2>Rechazar solicitud</h2>
            <p>El motivo es obligatorio y no debe incluir el dato solicitado.</p>
            <form method="POST" action="{{ route('portal.approvals.reject', $change) }}">
                @csrf
                <label class="reason-field">
                    <span>Motivo</span>
                    <textarea name="reason" required maxlength="280" rows="3">{{ old('reason') }}</textarea>
                </label>
                <div class="dialog-actions">
                    <button class="btn secondary" type="button" data-close-dialog>Volver</button>
                    <button class="btn danger" type="submit">Confirmar</button>
                </div>
            </form>
        </dialog>
    @endif
    <script>
        (function () {
            const bind = (openId, dialogId) => {
                const dialog = document.getElementById(dialogId);
                if (!dialog) return;
                document.getElementById(openId)?.addEventListener('click', () => dialog.showModal());
                dialog.querySelector('[data-close-dialog]')?.addEventListener('click', () => dialog.close());
            };
            bind('approve-open', 'approve-dialog');
            bind('reject-open', 'reject-dialog');
            document.getElementById('reveal-values')?.addEventListener('click', async () => {
                const response = await fetch(@json(route('portal.approvals.reveal', $change)), {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                    }
                });
                if (!response.ok) return;
                const data = await response.json();
                document.getElementById('baseline-value').textContent = data.baseline;
                document.getElementById('current-value').textContent = data.current;
                document.getElementById('proposed-value').textContent = data.proposed;
            });
        })();
    </script>
</div>
@endsection

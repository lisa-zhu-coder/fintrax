@extends('portal.layout')

@section('title', $title.' · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ route('portal.perfil') }}">Mi perfil</a>
    <h1>{{ $title }}</h1>
    @foreach($groups ?? [] as $group)
        <section @class(['block', 'account-card' => !empty($pin)])>
            <h2>{{ $group['title'] }}</h2>
            <dl class="facts">
                @foreach($group['rows'] as $row)
                    @php
                        $wide = $row['value'] !== null && (
                            in_array($row['label'], ['Correo electrónico', 'Dirección'], true)
                            || mb_strlen($row['value']) > 24
                        );
                    @endphp
                    <div @class(['is-wide' => $wide])>
                        <dt>{{ $row['label'] }}</dt>
                        <dd @class(['is-empty' => $row['value'] === null])>{{ $row['value'] ?? 'Sin dato' }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>
    @endforeach
    @if(!empty($pin))
        @php
            $pinNote = match ($pin['state'] ?? '') {
                'legacy' => 'El PIN actual no se puede consultar.',
                'divergent' => 'Hay PIN distintos según el establecimiento.',
                'unavailable' => 'No se puede consultar ahora.',
                'none' => 'Todavía no tienes un PIN.',
                default => '',
            };
        @endphp
        <section class="block pin-card" id="punch-pin">
            <h2>{{ $pin['title'] }}</h2>
            <p class="pin-kicker">Para registrar entradas y salidas</p>
            <div class="pin-row">
                <p class="pin-code" id="punch-pin-value">••••</p>
                @if(!empty($pin['can_reveal']))
                    <button class="pin-show" id="pin-show-open" type="button">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                        <span>Mostrar</span>
                    </button>
                @endif
            </div>
            <p class="pin-note" id="punch-pin-note">{{ $pinNote }}</p>
            @if(!empty($pin['can_regenerate']))
                <button class="pin-more" id="pin-regenerate-open" type="button">
                    <span>Generar un PIN nuevo</span>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </button>
            @endif
        </section>
        @if(!empty($pin['can_reveal']))
            <dialog class="sheet-dialog" id="pin-verify">
                <form id="punch-pin-reveal" method="POST" action="{{ route('portal.pin.reveal') }}">
                    @csrf
                    <h2>Verificar identidad</h2>
                    <p>Introduce tu contraseña para consultar el PIN.</p>
                    <p class="alert" id="pin-verify-error" data-dialog-error hidden></p>
                    <label for="pin_current_password">Contraseña</label>
                    <input id="pin_current_password" name="current_password" type="password" autocomplete="current-password" required>
                    <div class="dialog-actions">
                        <button class="btn secondary" type="button" data-close-dialog>Cancelar</button>
                        <button class="btn" type="submit">Mostrar PIN</button>
                    </div>
                </form>
            </dialog>
        @endif
        @if(!empty($pin['can_regenerate']))
            <dialog class="sheet-dialog" id="pin-regenerate-dialog">
                <form id="punch-pin-regenerate" method="POST" action="{{ route('portal.pin.regenerate') }}">
                    @csrf
                    <input type="hidden" name="confirm" value="1">
                    <h2>Generar un PIN nuevo</h2>
                    <p>Si generas un PIN nuevo, el anterior dejará de funcionar en todos tus establecimientos.</p>
                    <p class="alert" id="pin-regenerate-error" data-dialog-error hidden></p>
                    <label for="pin_regenerate_password">Contraseña actual</label>
                    <input id="pin_regenerate_password" name="current_password" type="password" autocomplete="current-password" required>
                    <div class="dialog-actions">
                        <button class="btn secondary" type="button" data-close-dialog>Cancelar</button>
                        <button class="btn danger" type="submit">Generar PIN</button>
                    </div>
                </form>
            </dialog>
        @endif
        @if(!empty($pin['can_reveal']) || !empty($pin['can_regenerate']))
        <script>
            (function () {
                const value = document.getElementById('punch-pin-value');
                const showButton = document.getElementById('pin-show-open');
                const verify = document.getElementById('pin-verify');
                const revealForm = document.getElementById('punch-pin-reveal');
                const verifyError = document.getElementById('pin-verify-error');
                const regenerateDialog = document.getElementById('pin-regenerate-dialog');
                const regenerateForm = document.getElementById('punch-pin-regenerate');
                const regenerateError = document.getElementById('pin-regenerate-error');
                let timer = 0;
                let revealed = '';

                const hide = () => {
                    revealed = '';
                    if (timer) window.clearTimeout(timer);
                    timer = 0;
                    if (value) value.textContent = '••••';
                    const label = showButton?.querySelector('span');
                    if (label) label.textContent = 'Mostrar';
                };

                const clearDialog = (dialog) => {
                    const form = dialog?.querySelector('form');
                    const error = dialog?.querySelector('[data-dialog-error]');
                    form?.reset();
                    if (error) {
                        error.hidden = true;
                        error.textContent = '';
                    }
                };

                const closeDialog = (dialog) => {
                    clearDialog(dialog);
                    if (dialog?.open) dialog.close();
                };

                const messageFrom = (payload) => payload.errors
                    ? Object.values(payload.errors).flat()[0]
                    : (payload.message || 'No se ha podido completar la acción.');

                document.addEventListener('visibilitychange', () => {
                    if (document.visibilityState !== 'visible') hide();
                });
                window.addEventListener('pagehide', hide);

                [verify, regenerateDialog].forEach((dialog) => {
                    dialog?.addEventListener('close', () => clearDialog(dialog));
                    dialog?.addEventListener('click', (event) => {
                        if (event.target === dialog) closeDialog(dialog);
                    });
                });

                document.querySelectorAll('[data-close-dialog]').forEach((button) => {
                    button.addEventListener('click', () => closeDialog(button.closest('dialog')));
                });

                showButton?.addEventListener('click', () => {
                    if (revealed) {
                        hide();
                        return;
                    }
                    clearDialog(verify);
                    verify?.showModal();
                    revealForm?.querySelector('input[name="current_password"]')?.focus();
                });

                revealForm?.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    const response = await fetch(revealForm.action, {
                        method: 'POST',
                        body: new FormData(revealForm),
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin',
                        cache: 'no-store'
                    });
                    const payload = await response.json().catch(() => ({}));
                    if (!response.ok || typeof payload.pin !== 'string') {
                        if (verifyError) {
                            verifyError.hidden = false;
                            verifyError.textContent = messageFrom(payload);
                        }
                        const field = revealForm.querySelector('input[name="current_password"]');
                        if (field) field.value = '';
                        return;
                    }
                    closeDialog(verify);
                    revealed = payload.pin;
                    value.textContent = revealed;
                    const label = showButton.querySelector('span');
                    if (label) label.textContent = 'Ocultar';
                    timer = window.setTimeout(hide, 15000);
                });

                document.getElementById('pin-regenerate-open')?.addEventListener('click', () => {
                    clearDialog(regenerateDialog);
                    regenerateDialog?.showModal();
                    regenerateForm?.querySelector('input[name="current_password"]')?.focus();
                });

                regenerateForm?.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    const response = await fetch(regenerateForm.action, {
                        method: 'POST',
                        body: new FormData(regenerateForm),
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin',
                        cache: 'no-store'
                    });
                    const payload = await response.json().catch(() => ({}));
                    if (!response.ok) {
                        if (regenerateError) {
                            regenerateError.hidden = false;
                            regenerateError.textContent = messageFrom(payload);
                        }
                        const field = regenerateForm.querySelector('input[name="current_password"]');
                        if (field) field.value = '';
                        return;
                    }
                    closeDialog(regenerateDialog);
                    hide();
                    window.location.reload();
                });
            })();
        </script>
        @endif
    @endif
    @if(!empty($note))
        <p class="note">{{ $note }}</p>
    @endif
    @if(!empty($actionUrl) && !empty($pin))
        <a class="setting" href="{{ $actionUrl }}">
            <svg class="menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
            <span>Cambiar contraseña</span>
            <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
        </a>
    @elseif(!empty($actionUrl))
        <a class="btn" href="{{ $actionUrl }}">{{ $actionLabel }}</a>
    @endif
</div>
@endsection

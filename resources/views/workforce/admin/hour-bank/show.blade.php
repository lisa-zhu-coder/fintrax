@extends('layouts.app')

@section('title', 'Bolsa de horas · detalle')

@section('content')
@php
    use App\Workforce\AdditionalHourClassification;
    use App\Workforce\HourBankReservationStatus;

    $fmtHours = function (?int $seconds): string {
        if ($seconds === null) {
            return '—';
        }
        $sign = $seconds < 0 ? '-' : '';
        $abs = abs($seconds);
        $h = intdiv($abs, 3600);
        $m = intdiv($abs % 3600, 60);

        return sprintf('%s%d:%02d', $sign, $h, $m);
    };
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <a href="{{ route('workforce.hour-bank.index') }}" class="hover:underline">Bolsa de horas</a>
            <span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">{{ $employee->full_name }}</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ $employee->full_name }}</h1>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    {{ $employee->stores->pluck('name')->implode(', ') ?: 'Sin establecimientos' }}
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200">
                    {{ $account->statusLabel() }}
                </span>
                @if(($canSettle ?? false) && count($payableLines ?? []) > 0)
                    <button type="button" onclick="document.getElementById('pay-hours').showModal()"
                            class="rounded-xl bg-[#25AD9F] px-3 py-2 text-sm font-semibold text-white">
                        Pagar horas
                    </button>
                @endif
            </div>
        </div>

        <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-3">
                <div class="text-xs text-slate-500 dark:text-slate-400">Acumuladas</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ $fmtHours($balance['credited_seconds']) }}</div>
            </div>
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-3">
                <div class="text-xs text-slate-500 dark:text-slate-400">Disponibles</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ $fmtHours($balance['available_seconds']) }}</div>
            </div>
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-3">
                <div class="text-xs text-slate-500 dark:text-slate-400">Reservadas</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ $fmtHours($balance['reserved_seconds']) }}</div>
            </div>
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-3">
                <div class="text-xs text-slate-500 dark:text-slate-400">Compensadas</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ $fmtHours($balance['consumed_seconds']) }}</div>
            </div>
        </div>
    </header>

    @if(($canSettle ?? false) && count($payableLines ?? []) > 0)
        <dialog id="pay-hours" class="w-[min(36rem,calc(100%-2rem))] rounded-2xl bg-white dark:bg-slate-800 p-0 text-slate-900 dark:text-slate-100 shadow-xl ring-1 ring-slate-200 dark:ring-slate-700">
            <form method="POST" action="{{ route('workforce.hour-bank.pay', $employee) }}" class="space-y-4 p-4" id="pay-hours-form" data-wallet-balances='@json($cashWalletBalances ?? [])'>
                @csrf
                <input type="hidden" name="lock_version" value="{{ $account->lock_version }}">
                <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold">Pagar horas</h2>
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">El importe es el desembolso de esta liquidación. No cambia la tarifa habitual.</p>
                    </div>
                    <button type="button" onclick="document.getElementById('pay-hours').close()" class="text-sm text-slate-500">Cerrar</button>
                </div>

                <div class="space-y-2">
                    @foreach($payableLines as $line)
                        @php
                            $maxMinutes = intdiv((int) $line['seconds'], 60);
                            $originLabel = $line['origin'] === 'bank_available' ? 'Bolsa' : 'Pendiente de liquidación';
                        @endphp
                        <label class="flex items-center justify-between gap-3 rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm">
                            <span>
                                <span class="font-medium">{{ $originLabel }}</span>
                                <span class="text-slate-500 dark:text-slate-400">· {{ \App\Workforce\AdditionalHourClassification::label($line['classification']) }}</span>
                                @if($line['period_key'])
                                    <span class="text-slate-500 dark:text-slate-400">· {{ $line['period_key'] }}</span>
                                @endif
                                <span class="block text-xs text-slate-500 dark:text-slate-400">Hasta {{ $fmtHours((int) $line['seconds']) }}</span>
                            </span>
                            <input type="hidden" name="lines[{{ $line['decision_id'] }}][decision_id]" value="{{ $line['decision_id'] }}">
                            <input type="number" min="0" max="{{ $maxMinutes }}" step="1" inputmode="numeric"
                                   name="lines[{{ $line['decision_id'] }}][minutes]"
                                   value="{{ old('lines.'.$line['decision_id'].'.minutes') }}"
                                   data-pay-minutes data-pay-origin="{{ $line['origin'] }}"
                                   placeholder="Min"
                                   class="w-24 rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600"
                                   aria-label="Minutos a pagar">
                        </label>
                    @endforeach
                    <p class="text-xs text-slate-500 dark:text-slate-400">Disponibles en bolsa para pago: {{ $fmtHours((int) ($bankAvailableSeconds ?? 0)) }}. Las reservadas no se incluyen.</p>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block text-sm">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Precio por hora (€)</span>
                        <input type="number" name="hourly_rate" required min="0.01" step="0.01" inputmode="decimal"
                               value="{{ old('hourly_rate', $employee->additional_hour_rate) }}"
                               data-pay-rate
                               class="mt-1 w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                    </label>
                    <div class="text-sm">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Importe total</span>
                        <div class="mt-1 rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm font-semibold tabular-nums" data-pay-total>0,00 €</div>
                    </div>
                    <label class="block text-sm">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Método</span>
                        <select name="payment_method" required data-pay-method class="mt-1 w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                            <option value="bank" @selected(old('payment_method', 'bank') === 'bank')>Banco</option>
                            <option value="cash" @selected(old('payment_method') === 'cash')>Efectivo</option>
                        </select>
                    </label>
                    <label class="block text-sm" data-pay-bank>
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Cuenta bancaria</span>
                        <select name="bank_account_id" class="mt-1 w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                            <option value="">Cuenta</option>
                            @foreach($bankAccounts as $accountRow)
                                <option value="{{ $accountRow->id }}" @selected((string) old('bank_account_id') === (string) $accountRow->id)>{{ $accountRow->bank_name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="hidden block text-sm" data-pay-cash>
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Cartera</span>
                        <select name="cash_wallet_id" class="mt-1 w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                            <option value="">Cartera</option>
                            @foreach($cashWallets as $wallet)
                                <option value="{{ $wallet->id }}" @selected((string) old('cash_wallet_id') === (string) $wallet->id)>{{ $wallet->name }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 hidden text-xs text-amber-700 dark:text-amber-300" data-pay-cash-warning>El saldo de la cartera no cubre este importe. Si guardas el pago, el saldo quedará en negativo.</p>
                    </label>
                    <label class="block text-sm">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Fecha</span>
                        <input type="date" name="paid_on" required value="{{ old('paid_on', now()->toDateString()) }}"
                               class="mt-1 w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                    </label>
                    @if($employee->stores->count() > 1)
                        <label class="block text-sm sm:col-span-2">
                            <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Establecimiento</span>
                            <select name="store_id" required class="mt-1 w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                                <option value="">Establecimiento</option>
                                @foreach($employee->stores as $store)
                                    <option value="{{ $store->id }}" @selected((string) old('store_id') === (string) $store->id)>{{ $store->name }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label class="block text-sm sm:col-span-2">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Observaciones</span>
                        <input type="text" name="notes" value="{{ old('notes') }}" maxlength="1000"
                               class="mt-1 w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                    </label>
                </div>

                <button class="rounded-xl bg-[#25AD9F] px-3 py-2 text-sm font-semibold text-white">Guardar pago</button>
            </form>
        </dialog>
        <script>
            (function () {
                const form = document.getElementById('pay-hours-form');
                if (!form) return;
                const total = form.querySelector('[data-pay-total]');
                const method = form.querySelector('[data-pay-method]');
                const bank = form.querySelector('[data-pay-bank]');
                const cash = form.querySelector('[data-pay-cash]');
                const warning = form.querySelector('[data-pay-cash-warning]');
                const bankAvailableMinutes = {{ intdiv((int) ($bankAvailableSeconds ?? 0), 60) }};
                let walletBalances = {};
                try {
                    walletBalances = JSON.parse(form.getAttribute('data-wallet-balances') || '{}');
                } catch (error) {
                    walletBalances = {};
                }

                function centsFromRate(value) {
                    const match = String(value || '').trim().match(/^(\d{1,6})(?:\.(\d{1,2}))?$/);
                    if (!match) return 0;
                    return (parseInt(match[1], 10) * 100) + parseInt((match[2] || '0').padEnd(2, '0'), 10);
                }

                function refresh() {
                    const rateCents = centsFromRate(form.querySelector('[data-pay-rate]').value);
                    let minutes = 0;
                    form.querySelectorAll('[data-pay-minutes]').forEach(function (input) {
                        const value = parseInt(input.value || '0', 10);
                        if (value > 0) minutes += value;
                    });
                    const amountCents = rateCents > 0 && minutes > 0
                        ? Math.floor((minutes * rateCents + 30) / 60)
                        : 0;
                    const euros = Math.floor(amountCents / 100);
                    const cents = String(amountCents % 100).padStart(2, '0');
                    total.textContent = euros.toLocaleString('es-ES') + ',' + cents + ' €';
                    const isCash = method.value === 'cash';
                    bank.classList.toggle('hidden', isCash);
                    cash.classList.toggle('hidden', !isCash);
                    bank.querySelector('select').required = !isCash;
                    cash.querySelector('select').required = isCash;
                    const walletId = cash.querySelector('select').value;
                    const knownBalance = walletId !== '' && Object.prototype.hasOwnProperty.call(walletBalances, walletId);
                    const short = isCash && knownBalance && amountCents > Number(walletBalances[walletId]);
                    if (warning) warning.classList.toggle('hidden', !short);
                }

                form.addEventListener('input', refresh);
                form.addEventListener('change', refresh);
                form.addEventListener('submit', function (event) {
                    let bankMinutes = 0;
                    form.querySelectorAll('[data-pay-minutes]').forEach(function (input) {
                        const value = parseInt(input.value || '0', 10);
                        if (value > 0 && input.getAttribute('data-pay-origin') === 'bank_available') {
                            bankMinutes += value;
                        }
                    });
                    if (bankMinutes > bankAvailableMinutes) {
                        event.preventDefault();
                        total.textContent = 'Supera las horas disponibles de la bolsa';
                    }
                });
                refresh();
            })();
        </script>
    @endif

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">
            {{ session('status') }}
        </div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200 ring-1 ring-rose-100 dark:ring-rose-800">
            <ul class="list-disc pl-4 space-y-1">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if(($pendingCases ?? collect())->isNotEmpty())
        <section class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
            <div>
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Reconocer horas</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Horas ya validadas. Elige la clasificación: no se deduce solo por superar el contrato. Entran en la bolsa solo si el contrato y la política vigente lo permiten.</p>
            </div>
            @foreach($pendingCases as $case)
                <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span class="font-medium text-slate-900 dark:text-slate-100">{{ $case->period_key }}</span>
                        <span class="tabular-nums text-slate-700 dark:text-slate-200">{{ $fmtHours((int) $case->candidate_seconds) }} confirmadas</span>
                    </div>
                    @if($canAuthorize)
                        <form method="POST" action="{{ route('workforce.hour-bank.recognize', $case) }}" class="grid gap-2 sm:grid-cols-4">
                            @csrf
                            <input type="hidden" name="lock_version" value="{{ $case->lock_version }}">
                            <select name="classification" required class="rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                                <option value="" selected>Clasificación</option>
                                @foreach(($classificationOptions ?? []) as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <input type="number" step="0.01" min="0.01" name="authorized_minutes"
                                   value="{{ number_format(((int) $case->candidate_seconds) / 60, 2, '.', '') }}"
                                   class="rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600"
                                   aria-label="Minutos a reconocer">
                            <input type="text" name="reason" required placeholder="Motivo"
                                   class="rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                            <button class="rounded-xl bg-[#25AD9F] px-3 py-2 text-sm font-semibold text-white">Reconocer horas</button>
                        </form>
                        <form method="POST" action="{{ route('workforce.hour-bank.reject', $case) }}" class="flex flex-wrap gap-2">
                            @csrf
                            <input type="hidden" name="lock_version" value="{{ $case->lock_version }}">
                            <input type="text" name="reason" required placeholder="Motivo del rechazo"
                                   class="min-w-[12rem] flex-1 rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                            <button class="rounded-xl px-3 py-2 text-sm font-semibold text-rose-700 dark:text-rose-300 ring-1 ring-rose-200 dark:ring-rose-800">Rechazar</button>
                        </form>
                    @else
                        <p class="text-xs text-slate-500 dark:text-slate-400">Hace falta autorización para reconocer o rechazar estas horas.</p>
                    @endif
                </div>
            @endforeach
        </section>
    @endif

    @if(($nonCompensableDecisions ?? collect())->isNotEmpty())
        <section class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-3">
            <div>
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Fuera de la bolsa</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Reconocidas y no disponibles para compensar con descanso. Si siguen pendientes, se pueden pagar desde Pagar horas.</p>
            </div>
            @foreach($nonCompensableDecisions as $decision)
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-sm">
                    <div>
                        <span class="font-medium text-slate-900 dark:text-slate-100">{{ \App\Workforce\AdditionalHourClassification::label((string) $decision->classification) }}</span>
                        @if((string) $decision->classification === \App\Workforce\AdditionalHourClassification::OVERTIME)
                            <span class="text-slate-500 dark:text-slate-400">· pendientes de liquidación</span>
                        @endif
                        <div class="text-xs text-slate-500 dark:text-slate-400">{{ $decision->classification_reason }}</div>
                    </div>
                    <span class="tabular-nums text-slate-700 dark:text-slate-200">{{ $fmtHours((int) $decision->authorized_seconds) }}</span>
                </div>
            @endforeach
        </section>
    @endif

    @if($canCredit && $creditableDecisions->isNotEmpty())
        <section class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
            <div>
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Crédito pendiente</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Decisiones ya tomadas que todavía no están acreditadas.</p>
            </div>
            @foreach($creditableDecisions as $row)
                @php $decision = $row['decision']; @endphp
                <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <div>
                            <span class="font-medium text-slate-900 dark:text-slate-100">{{ $decision->decisionLabel() }}</span>
                            <span class="text-slate-500 dark:text-slate-400">· {{ optional($decision->decided_at)->timezone('Europe/Madrid')->format('d/m/Y H:i') }}</span>
                        </div>
                        <div class="tabular-nums text-slate-700 dark:text-slate-200">
                            Autorizado {{ $fmtHours($decision->authorized_seconds) }}
                            · Restante {{ $fmtHours($row['remaining_seconds']) }}
                        </div>
                    </div>

                    @if($row['needs_classification'])
                        <form method="POST" action="{{ route('workforce.hour-bank.classify', $decision) }}" class="grid gap-2 sm:grid-cols-4">
                            @csrf
                            <select name="classification" required class="rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                                <option value="" selected>Clasificación</option>
                                @foreach(($classificationOptions ?? []) as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <select name="compensation_eligible" required class="rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                                <option value="1">Apta para compensación</option>
                                <option value="0">No apta</option>
                            </select>
                            <input type="text" name="reason" required placeholder="Motivo de clasificación"
                                   class="sm:col-span-1 rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                            <button class="rounded-xl bg-slate-900 dark:bg-slate-100 px-3 py-2 text-sm font-semibold text-white dark:text-slate-900">Clasificar</button>
                        </form>
                    @elseif($decision->compensation_eligible && $row['remaining_seconds'] > 0)
                        <form method="POST" action="{{ route('workforce.hour-bank.credit', $decision) }}" class="grid gap-2 sm:grid-cols-4">
                            @csrf
                            <input type="hidden" name="lock_version" value="{{ $account->lock_version }}">
                            <input type="hidden" name="idempotency_key" value="credit-{{ $decision->id }}-{{ $account->lock_version }}">
                            <input type="number" step="0.01" min="0.01" name="authorized_minutes"
                                   value="{{ round($row['remaining_seconds'] / 60, 2) }}"
                                   class="rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                            <input type="text" name="reason" required placeholder="Motivo de acreditación"
                                   class="sm:col-span-2 rounded-xl border-0 bg-white dark:bg-slate-800 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                            <button class="rounded-xl bg-[#25AD9F] px-3 py-2 text-sm font-semibold text-white">Acreditar</button>
                        </form>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Clasificación: {{ AdditionalHourClassification::label((string) $decision->classification) }}
                        </p>
                    @else
                        <p class="text-xs text-amber-700 dark:text-amber-300">
                            Clasificada como no apta o sin minutos restantes.
                        </p>
                    @endif
                </div>
            @endforeach
        </section>
    @endif

    <p class="text-xs text-slate-500 dark:text-slate-400">
        La compensación habitual se acepta al publicar el horario. Aquí solo se confirma el disfrute o se libera una reserva cuando la validación no basta.
    </p>

    <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-100 dark:border-slate-700">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Reservas</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Origen</th>
                        <th class="px-4 py-3 font-medium">Semana / fecha</th>
                        <th class="px-4 py-3 font-medium">Minutos</th>
                        <th class="px-4 py-3 font-medium">Estado</th>
                        <th class="px-4 py-3 font-medium">Responsable</th>
                        <th class="px-4 py-3 font-medium">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($reservations as $reservation)
                        <tr class="text-slate-800 dark:text-slate-100">
                            <td class="px-4 py-3 text-xs">
                                {{ ($reservation->source ?? 'manual') === 'schedule_publish' ? 'Horarios' : 'Manual' }}
                            </td>
                            <td class="px-4 py-3">
                                @if($reservation->week_start)
                                    Semana {{ $reservation->week_start->format('d/m/Y') }}
                                @else
                                    {{ optional($reservation->planned_on)->format('d/m/Y') ?? '—' }}
                                @endif
                            </td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($reservation->seconds) }}</td>
                            <td class="px-4 py-3">{{ $reservation->statusLabel() }}</td>
                            <td class="px-4 py-3">{{ $reservation->createdByUser?->name ?? '—' }}</td>
                            <td class="px-4 py-3">
                                @if($reservation->status === HourBankReservationStatus::RESERVED)
                                    @php
                                        $enjoyment = collect($openReservations ?? [])->first(fn ($row) => (int) $row['reservation']->id === (int) $reservation->id);
                                        $enjoymentReason = $enjoyment['enjoyment'] ?? 'manual';
                                    @endphp
                                    <div class="space-y-2">
                                        @if($enjoymentReason === 'worked_more_than_planned')
                                            <p class="text-xs text-amber-700 dark:text-amber-300">Se trabajó por encima de lo planificado. Libere la reserva si el descanso ya no aplica.</p>
                                        @elseif($enjoymentReason === 'no_reconciled_days')
                                            <p class="text-xs text-slate-500">Pendiente de validar las jornadas de esa semana.</p>
                                        @elseif(in_array($enjoymentReason, ['needs_human_confirmation', 'ready'], true) && $canConsume)
                                            <form method="POST" action="{{ route('workforce.hour-bank.confirm-enjoyment', $reservation) }}">
                                                @csrf
                                                <button class="text-xs font-medium text-[#25AD9F] hover:underline">Confirmar disfrute</button>
                                            </form>
                                        @endif
                                        @if($canReserve)
                                            <form method="POST" action="{{ route('workforce.hour-bank.release', $reservation) }}" class="flex flex-wrap items-center gap-1">
                                                @csrf
                                                <input type="hidden" name="lock_version" value="{{ $reservation->lock_version }}">
                                                <input type="text" name="reason" required placeholder="Motivo para liberar" class="rounded-lg border-0 bg-slate-50 dark:bg-slate-900/50 px-2 py-1 text-xs ring-1 ring-slate-200 dark:ring-slate-600">
                                                <button class="text-xs font-medium text-sky-700 dark:text-sky-300 hover:underline">Liberar</button>
                                            </form>
                                        @endif
                                    </div>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-6 text-center text-slate-500 dark:text-slate-400">Sin reservas.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-100 dark:border-slate-700">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Liquidaciones</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Fecha</th>
                        <th class="px-4 py-3 font-medium">Horas</th>
                        <th class="px-4 py-3 font-medium">Importe</th>
                        <th class="px-4 py-3 font-medium">Método</th>
                        <th class="px-4 py-3 font-medium">Gasto</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($settlementHistory as $settlement)
                        <tr>
                            <td class="px-4 py-3">{{ optional($settlement->paid_on)->format('d/m/Y') }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours((int) $settlement->seconds) }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ number_format((float) $settlement->amount, 2, ',', '.') }} €</td>
                            <td class="px-4 py-3">{{ $settlement->paymentMethodLabel() }}</td>
                            <td class="px-4 py-3">
                                @if($settlement->financial_entry_id)
                                    <a href="{{ route('financial.show', $settlement->financial_entry_id) }}" class="text-[#25AD9F] hover:underline">Sueldos #{{ $settlement->financial_entry_id }}</a>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-6 text-center text-slate-500 dark:text-slate-400">Sin liquidaciones.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-100 dark:border-slate-700">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Historial de operaciones</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Fecha</th>
                        <th class="px-4 py-3 font-medium">Tipo</th>
                        <th class="px-4 py-3 font-medium">Minutos</th>
                        <th class="px-4 py-3 font-medium">Disponible Δ</th>
                        <th class="px-4 py-3 font-medium">Reservado Δ</th>
                        <th class="px-4 py-3 font-medium">Responsable</th>
                        <th class="px-4 py-3 font-medium">Motivo</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($movements as $movement)
                        <tr class="text-slate-800 dark:text-slate-100">
                            <td class="px-4 py-3">{{ optional($movement->recorded_at)->timezone('Europe/Madrid')->format('d/m/Y H:i') }}</td>
                            <td class="px-4 py-3">{{ $movement->typeLabel() }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($movement->seconds) }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($movement->available_delta_seconds) }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($movement->reserved_delta_seconds) }}</td>
                            <td class="px-4 py-3">{{ $movement->actor?->name ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $movement->reason }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-6 text-center text-slate-500 dark:text-slate-400">Todavía no hay movimientos.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if($canAdjust)
        <section class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Ajuste excepcional</h2>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">No modifica movimientos previos. Queda auditado en el historial.</p>
            <form method="POST" action="{{ route('workforce.hour-bank.adjust', $employee) }}" class="mt-3 grid gap-2 sm:grid-cols-3">
                @csrf
                <input type="hidden" name="lock_version" value="{{ $account->lock_version }}">
                <input type="number" step="0.01" name="minutes_delta" required placeholder="Minutos (+/-)"
                       class="rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                <input type="text" name="reason" required placeholder="Motivo"
                       class="rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                <button class="rounded-xl bg-amber-600 px-3 py-2 text-sm font-semibold text-white">Registrar ajuste</button>
            </form>
        </section>
    @endif
</div>
@endsection

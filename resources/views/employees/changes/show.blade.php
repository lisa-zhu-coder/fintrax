@extends('layouts.app')

@section('title', 'Cambio de '.$label)

@section('content')
<div class="mx-auto max-w-3xl space-y-4">
    <a href="{{ route('employees.changes.index') }}" class="text-sm font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]">Volver a solicitudes</a>
    @if(session('status'))
        @php($approvedNotice = session('status') === 'Solicitud aprobada correctamente')
        <div role="status" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm ring-1 {{ $approvedNotice ? 'bg-emerald-50 text-emerald-800 ring-emerald-100 dark:bg-emerald-950/40 dark:text-emerald-200 dark:ring-emerald-900' : 'bg-rose-50 text-rose-800 ring-rose-100 dark:bg-rose-950/40 dark:text-rose-200 dark:ring-rose-900' }}">
            @if($approvedNotice)
                <svg class="h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
            @else
                <svg class="h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/></svg>
            @endif
            <p>{{ session('status') }}</p>
        </div>
    @endif
    @if($errors->any() && ! $errors->has('reason'))
        <div role="alert" class="flex items-center gap-2 rounded-xl bg-rose-50 px-3 py-2 text-sm text-rose-800 ring-1 ring-rose-100 dark:bg-rose-950/40 dark:text-rose-200 dark:ring-rose-900">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/></svg>
            <p>{{ $errors->first() }}</p>
        </div>
    @endif

    <header class="rounded-2xl bg-white px-4 py-3 shadow-soft ring-1 ring-slate-200/80 dark:bg-slate-800 dark:ring-slate-700">
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-xl font-semibold tracking-tight text-[#224D5F] dark:text-slate-100">Cambio de {{ $label }}</h1>
            @include('employees.changes._status', ['status' => $statusKey, 'label' => $status])
        </div>
        <p class="mt-1 text-sm text-slate-700 dark:text-slate-200">{{ $employee }}</p>
        <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">{{ $date }}</p>
    </header>

    <section class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-200/80 dark:bg-slate-800 dark:ring-slate-700">
        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <dt class="text-xs font-semibold text-slate-500">Valor al solicitar</dt>
                <dd class="mt-1 text-sm text-slate-900 dark:text-slate-100" id="baseline-value">{{ $baseline }}</dd>
            </div>
            <div>
                <dt class="text-xs font-semibold text-slate-500">Valor oficial actual</dt>
                <dd class="mt-1 text-sm text-slate-900 dark:text-slate-100" id="current-value">{{ $current }}</dd>
            </div>
            <div class="border-l-2 border-[#25AD9F] pl-3 sm:col-span-2">
                <dt class="text-xs font-semibold text-[#1F8F84] dark:text-[#7ddecf]">Valor solicitado</dt>
                <dd class="mt-1 text-sm font-semibold text-slate-900 dark:text-slate-100" id="proposed-value">{{ $proposed }}</dd>
            </div>
        </dl>
        @if($sensitive)
            <button type="button" id="reveal-values" class="mt-4 text-sm font-semibold text-[#1F8F84] underline dark:text-[#7ddecf]">Mostrar valores protegidos</button>
        @endif
        @if($conflict)
            <p class="mt-4 text-sm text-amber-800 dark:text-amber-200">Los datos oficiales han cambiado desde que se envió la solicitud.</p>
        @endif
        @if($statusKey === 'rejected' && filled($reason))
            <div class="mt-4 border-t border-slate-200 pt-3 dark:border-slate-700">
                <p class="text-xs font-semibold text-slate-500">Motivo del rechazo</p>
                <p class="mt-1 text-sm text-slate-800 dark:text-slate-100">{{ $reason }}</p>
            </div>
        @endif
    </section>

    @if($pending)
        <div class="flex flex-wrap items-center justify-end gap-2">
            <button type="button" id="reject-open" class="rounded-xl border border-rose-200 bg-white px-3 py-1.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:border-rose-900/60 dark:bg-slate-800 dark:text-rose-300 dark:hover:bg-rose-950/40">Rechazar</button>
            @if($conflict)
                <button type="button" class="cursor-not-allowed rounded-xl bg-slate-200 px-3 py-1.5 text-sm font-semibold text-slate-500 dark:bg-slate-700 dark:text-slate-400" disabled>Aprobar</button>
            @else
                <a href="{{ route('employees.changes.confirm', $change) }}" id="approve-open" class="rounded-xl bg-[#25AD9F] px-3 py-1.5 text-sm font-semibold text-white hover:bg-[#1F8F84]">Aprobar</a>
            @endif
        </div>

        @unless($conflict)
        <dialog id="approve-dialog" class="w-[min(28rem,calc(100vw-2rem))] rounded-2xl bg-white p-5 text-slate-900 shadow-xl ring-1 ring-slate-200 backdrop:bg-slate-900/50 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-700">
            <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Aprobar solicitud</h2>
            <p id="approve-question" class="mt-2 text-sm text-slate-600 dark:text-slate-300" data-field="{{ $label }}" data-employee="{{ $employee }}">¿Quieres aprobar el cambio de {{ $label }} de {{ $employee }} a {{ $proposed }}?</p>
            <form method="POST" action="{{ route('employees.changes.approve', $change) }}" class="mt-5 flex justify-end gap-2">
                @csrf
                <button type="button" data-close-dialog class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-300 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700 dark:focus-visible:ring-slate-500">Cancelar</button>
                <button type="submit" class="rounded-xl bg-[#25AD9F] px-3 py-1.5 text-sm font-semibold text-white hover:bg-[#1F8F84]">Aprobar</button>
            </form>
        </dialog>
        @endunless

        <dialog id="reject-dialog" class="w-[min(28rem,calc(100vw-2rem))] rounded-2xl bg-white p-5 text-slate-900 shadow-xl ring-1 ring-slate-200 backdrop:bg-slate-900/50 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-700" @if($errors->has('reason')) data-open @endif>
            <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Rechazar solicitud</h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">{{ $employee }} · {{ $label }}</p>
            <form method="POST" action="{{ route('employees.changes.reject', $change) }}" class="mt-4 space-y-3">
                @csrf
                <label class="block">
                    <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Motivo del rechazo</span>
                    <textarea name="reason" required maxlength="280" rows="3" class="mt-1 block w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">{{ old('reason') }}</textarea>
                </label>
                @error('reason')
                    <p class="text-sm text-rose-700 dark:text-rose-300">{{ $message }}</p>
                @enderror
                <div class="flex justify-end gap-2">
                    <button type="button" data-close-dialog class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-300 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700 dark:focus-visible:ring-slate-500">Cancelar</button>
                    <button type="submit" class="rounded-xl border border-rose-200 px-3 py-1.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:border-rose-900/60 dark:text-rose-300 dark:hover:bg-rose-950/40">Confirmar rechazo</button>
                </div>
            </form>
        </dialog>
    @endif
</div>
<script>
(function () {
    var approve = document.getElementById('approve-open');
    var approveDialog = document.getElementById('approve-dialog');
    var reject = document.getElementById('reject-open');
    var rejectDialog = document.getElementById('reject-dialog');
    if (approve && approveDialog) {
        approve.addEventListener('click', function (event) {
            event.preventDefault();
            approveDialog.showModal();
        });
    }
    if (reject && rejectDialog) {
        reject.addEventListener('click', function () { rejectDialog.showModal(); });
    }
    document.querySelectorAll('dialog[data-open]').forEach(function (dialog) { dialog.showModal(); });
    document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
        button.addEventListener('click', function () {
            button.closest('dialog')?.close();
        });
    });
    var reveal = document.getElementById('reveal-values');
    if (!reveal) return;
    reveal.addEventListener('click', function () {
        var token = document.querySelector('meta[name="csrf-token"]');
        fetch(@json(route('employees.changes.reveal', $change)), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token ? token.content : ''
            }
        }).then(function (response) {
            if (!response.ok) return null;
            return response.json();
        }).then(function (data) {
            if (!data) return;
            document.getElementById('baseline-value').textContent = data.baseline;
            document.getElementById('current-value').textContent = data.current;
            document.getElementById('proposed-value').textContent = data.proposed;
            var question = document.getElementById('approve-question');
            if (question && typeof data.proposed === 'string') {
                question.textContent = '¿Quieres aprobar el cambio de ' + question.dataset.field + ' de ' + question.dataset.employee + ' a ' + data.proposed + '?';
            }
        });
    });
})();
</script>
@endsection

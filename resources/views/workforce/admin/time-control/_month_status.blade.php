@php
    use App\Workforce\LaborPeriodStatus;
    use App\Workforce\MonthlyLaborBalanceStatus;

    $monthStatus = $monthStatus ?? null;
    $period = $monthStatus['period'] ?? null;
    $balance = $monthStatus['balance'] ?? null;
    $incidents = $monthStatus['incidents'] ?? ['employees' => [], 'general' => [], 'title' => ''];
    $hasIncidents = !empty($incidents['employees']) || !empty($incidents['general']);
    $fmtSec = function (?int $seconds): string {
        $seconds = (int) $seconds;
        $sign = $seconds < 0 ? '-' : '';
        $abs = abs($seconds);

        return sprintf('%s%d:%02d', $sign, intdiv($abs, 3600), intdiv($abs % 3600, 60));
    };
    $summary = 'Este mes todavía no tiene un resultado consolidado.';
    if ($balance) {
        if (in_array($balance->status, [
            MonthlyLaborBalanceStatus::PROVISIONAL,
            MonthlyLaborBalanceStatus::NEEDS_REVIEW,
            MonthlyLaborBalanceStatus::OUTDATED,
        ], true) || (int) $balance->pending_days > 0 || (int) $balance->ambiguous_days > 0 || ! $balance->contractual_resolved) {
            $summary = ((int) $balance->pending_days > 0 || (int) $balance->ambiguous_days > 0 || $balance->status === MonthlyLaborBalanceStatus::PROVISIONAL || $balance->status === MonthlyLaborBalanceStatus::NEEDS_REVIEW)
                ? 'Hay días pendientes o ambiguos. El mes todavía no se puede interpretar.'
                : 'El resultado del mes está desactualizado.';
        } else {
            $summary = 'Validadas '.$fmtSec((int) $balance->computable_seconds).' · Contrato '.$fmtSec((int) $balance->contractual_seconds);
        }
    }
    $closeAttemptFailed = $errors->has('period');
@endphp
@if($period)
    <div class="rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 px-3 py-2 text-sm text-slate-700 dark:text-slate-200 space-y-2">
        @if(session('status'))
            <p class="text-emerald-700 dark:text-emerald-300">{{ session('status') }}</p>
        @endif
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p>
                <span class="font-medium text-slate-900 dark:text-slate-100">{{ $period->period_key }}</span>
                <span class="text-slate-500 dark:text-slate-400">· {{ $summary }}</span>
            </p>
            <div class="flex flex-wrap items-center gap-2">
                @if(($monthStatus['canClose'] ?? false) && $period->status !== LaborPeriodStatus::CLOSED && ! $hasIncidents)
                    <form method="POST" action="{{ route('workforce.monthly-balances.close', $period) }}">
                        @csrf
                        <button class="rounded-lg bg-slate-900 dark:bg-slate-100 px-3 py-1.5 text-xs font-semibold text-white dark:text-slate-900">Cerrar mes</button>
                    </form>
                @endif
                @if(($monthStatus['canReopen'] ?? false) && $period->status === LaborPeriodStatus::CLOSED)
                    <form method="POST" action="{{ route('workforce.monthly-balances.reopen', $period) }}" class="flex flex-wrap items-center gap-1">
                        @csrf
                        <input type="text" name="reopen_reason" required minlength="5" placeholder="Motivo de reapertura" class="rounded-lg border-0 bg-slate-50 dark:bg-slate-900/50 px-2 py-1 text-xs ring-1 ring-slate-200 dark:ring-slate-600">
                        <button class="rounded-lg px-3 py-1.5 text-xs font-semibold ring-1 ring-slate-300 dark:ring-slate-600">Reabrir mes</button>
                    </form>
                @endif
            </div>
        </div>
        @if($errors->any())
            <ul class="list-disc pl-4 text-rose-700 dark:text-rose-300">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        @if($hasIncidents && $period->status !== LaborPeriodStatus::CLOSED)
            <div @class([
                'rounded-lg px-3 py-2 text-xs ring-1',
                'bg-rose-50 dark:bg-rose-900/30 text-rose-900 dark:text-rose-100 ring-rose-100 dark:ring-rose-800' => $closeAttemptFailed,
                'bg-amber-50 dark:bg-amber-900/20 text-amber-900 dark:text-amber-100 ring-amber-100 dark:ring-amber-800' => ! $closeAttemptFailed,
            ])>
                <p class="font-semibold mb-1">{{ $incidents['title'] ?? 'Incidencias del período' }}</p>
                @foreach($incidents['employees'] as $emp)
                    <p class="font-medium">
                        @if(!empty($emp['url']))
                            <a href="{{ $emp['url'] }}" class="hover:underline">{{ $emp['name'] }}</a>
                        @else
                            {{ $emp['name'] }}
                        @endif
                    </p>
                    <ul class="list-disc pl-4 mb-1">
                        @foreach($emp['issues'] as $issue)
                            <li>{{ $issue }}</li>
                        @endforeach
                    </ul>
                @endforeach
                @foreach($incidents['general'] ?? [] as $general)
                    <p>{{ $general }}</p>
                @endforeach
            </div>
        @endif
    </div>
@endif

<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforceWorkday;
use App\Services\Workforce\EffectiveWorkdayService;
use App\Workforce\CorrectionStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkdayAdminController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly EffectiveWorkdayService $effective,
    ) {
        $this->middleware('permission:hr.workforce_punches.view');
    }

    public function index(Request $request): View
    {
        $storeId = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        $employeeId = $request->filled('employee_id') ? (int) $request->input('employee_id') : null;
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $status = $request->input('status');
        $review = $request->input('review');

        $query = WorkforceWorkday::query()
            ->with([
                'employee:id,full_name',
                'store:id,name',
                'punchEvents' => fn ($q) => $q->orderBy('origin_recorded_at')->orderBy('id'),
                'corrections',
            ])
            ->orderByDesc('opened_at')
            ->orderByDesc('id');

        $this->scopeStoreForCurrentUser($query, 'store_id', $storeId);

        if ($employeeId) {
            $query->where('employee_id', $employeeId);
        }

        if ($dateFrom) {
            $query->whereDate('opened_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('opened_at', '<=', $dateTo);
        }

        if ($status === 'incomplete') {
            $query->where(function ($q) {
                $q->whereIn('status', [WorkdayStatus::WORKING, WorkdayStatus::ON_BREAK]);
            });
        } elseif (in_array($status, [WorkdayStatus::WORKING, WorkdayStatus::ON_BREAK, WorkdayStatus::CLOSED], true)) {
            $query->where('status', $status);
        }

        if ($review === 'pending') {
            $query->whereHas('punchEvents', function ($q) {
                $q->where('sync_status', 'pending_review');
            });
        }

        $workdays = $query->paginate(30)->withQueryString();

        $rows = $workdays->getCollection()->map(function (WorkforceWorkday $workday) {
            $resolved = $this->effective->resolve($workday);
            $summary = $resolved['effective_summary'];

            return [
                'workday' => $workday,
                'summary' => $summary,
                'hours_consolidated' => $resolved['hours_consolidated'],
                'pending_corrections' => $resolved['pending_corrections']->count(),
            ];
        });

        $stores = $this->storesForCurrentUser()->sortBy('name')->values();
        $employees = Employee::query()
            ->orderBy('full_name')
            ->when($storeId, function ($q) use ($storeId) {
                $q->whereHas('stores', fn ($sq) => $sq->where('stores.id', $storeId));
            })
            ->limit(500)
            ->get(['id', 'full_name']);

        $pendingCorrectionsCount = $this->pendingCorrectionsCount($storeId);

        return view('workforce.admin.workdays.index', [
            'workdays' => $workdays,
            'rows' => $rows,
            'stores' => $stores,
            'employees' => $employees,
            'indicators' => $this->buildIndicators($storeId),
            'pendingCorrectionsCount' => $pendingCorrectionsCount,
            'canCorrect' => auth()->user()?->hasPermission('hr.workforce_punches.correct') ?? false,
            'filters' => [
                'store_id' => $storeId,
                'employee_id' => $employeeId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => $status,
                'review' => $review,
            ],
        ]);
    }

    public function show(int $workday): View
    {
        $model = WorkforceWorkday::query()
            ->with([
                'employee',
                'store',
                'device',
                'punchEvents' => fn ($q) => $q->orderBy('origin_recorded_at')->orderBy('id'),
                'corrections' => fn ($q) => $q->orderByDesc('id'),
                'corrections.requester:id,name',
                'corrections.reviewer:id,name',
            ])
            ->findOrFail($workday);

        $this->authorizeStoreAccess((int) $model->store_id);

        $resolved = $this->effective->resolve($model);

        return view('workforce.admin.workdays.show', [
            'workday' => $model,
            'summary' => $resolved['effective_summary'],
            'originalSummary' => $resolved['original_summary'],
            'resolved' => $resolved,
            'canCorrect' => auth()->user()?->hasPermission('hr.workforce_punches.correct') ?? false,
        ]);
    }

    private function pendingCorrectionsCount(?int $storeId): int
    {
        $query = WorkforcePunchCorrection::query()
            ->where('status', CorrectionStatus::PENDING);
        $this->scopeStoreForCurrentUser($query, 'store_id', $storeId);

        return $query->count();
    }

    /**
     * @return array{
     *   working_now: int,
     *   on_break: int,
     *   completed_today: int,
     *   pending_incidents: int,
     *   periods: array{working_now: string, on_break: string, completed_today: string, pending_incidents: string},
     *   today_label: string
     * }
     */
    private function buildIndicators(?int $storeId): array
    {
        $tz = 'Europe/Madrid';
        $today = CarbonImmutable::now($tz);
        $todayDate = $today->toDateString();
        $todayLabel = $today->format('d/m/Y');

        $base = WorkforceWorkday::query();
        $this->scopeStoreForCurrentUser($base, 'store_id', $storeId);

        $workingNow = (clone $base)->where('status', WorkdayStatus::WORKING)->count();
        $onBreak = (clone $base)->where('status', WorkdayStatus::ON_BREAK)->count();
        $completedToday = (clone $base)
            ->where('status', WorkdayStatus::CLOSED)
            ->whereDate('opened_at', $todayDate)
            ->count();
        $pendingIncidents = (clone $base)
            ->whereHas('punchEvents', function ($q) {
                $q->where(function ($inner) {
                    $inner->where('sync_status', PunchSyncStatus::PENDING_REVIEW)
                        ->orWhere('clock_anomaly', true);
                });
            })
            ->count();

        return [
            'working_now' => $workingNow,
            'on_break' => $onBreak,
            'completed_today' => $completedToday,
            'pending_incidents' => $pendingIncidents,
            'today_label' => $todayLabel,
            'periods' => [
                'working_now' => 'Estado actual · jornadas abiertas trabajando',
                'on_break' => 'Estado actual · jornadas en descanso',
                'completed_today' => 'Hoy ('.$todayLabel.') · jornadas cerradas abiertas hoy',
                'pending_incidents' => 'Backlog sin resolver · revisión o anomalía de reloj',
            ],
        ];
    }
}

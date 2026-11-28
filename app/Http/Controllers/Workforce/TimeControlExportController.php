<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Store;
use App\Services\Workforce\PunchExportService;
use App\Services\Workforce\SchedulePlanService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TimeControlExportController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly PunchExportService $exports,
        private readonly SchedulePlanService $plans,
    ) {
        $this->middleware('permission:hr.workforce_reports.export');
    }

    public function download(Request $request): Response|StreamedResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'format' => ['nullable', 'in:pdf,csv'],
        ]);

        $store = Store::query()->findOrFail((int) $data['store_id']);
        $user = $request->user();
        abort_unless($user && $user->canAccessStore((int) $store->id), 403);

        $allowedIds = Employee::query()
            ->where('company_id', $store->company_id)
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))
            ->whereIn('id', $data['employee_ids'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        abort_unless($allowedIds !== [], 422, 'Ningún empleado válido para exportar.');

        $from = CarbonImmutable::parse($data['date_from'], 'Europe/Madrid')->startOfDay();
        $to = CarbonImmutable::parse($data['date_to'], 'Europe/Madrid')->startOfDay();
        // Límite razonable: 3 meses
        abort_if($from->diffInDays($to) > 92, 422, 'El periodo máximo de exportación es de 92 días.');

        $format = $data['format'] ?? 'pdf';

        if ($format === 'csv') {
            $csv = $this->exports->buildCsv($store, $from, $to, $allowedIds);
            $name = 'fichajes_'.$store->id.'_'.$from->toDateString().'_'.$to->toDateString().'.csv';

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$name.'"',
            ]);
        }

        $bundle = $this->exports->buildPdfBundle($store, $from, $to, $allowedIds);
        $files = $bundle['files'];
        abort_unless($files !== [], 422, 'No hay datos exportables en el periodo.');

        if (count($files) === 1) {
            $file = $files[0];

            return response($file['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$file['name'].'"',
            ]);
        }

        $zip = $this->exports->zipFiles($files);
        $zipName = 'fichajes_'.$store->id.'_'.$from->toDateString().'_'.$to->toDateString()
            .($bundle['provisional'] ? '_PROVISIONAL' : '').'.zip';

        return response($zip, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$zipName.'"',
        ]);
    }
}

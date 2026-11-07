<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\WorkforceAbsenceType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkforceAbsenceTypesSettingsController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:settings.workforce_absence_types.view')->only(['index']);
        $this->middleware('permission:settings.workforce_absence_types.edit')->only(['update']);
    }

    public function index(): View
    {
        $companyId = (int) session('company_id');
        $types = WorkforceAbsenceType::query()
            ->forCompany($companyId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view('settings.workforce.absence-types', [
            'types' => $types,
        ]);
    }

    public function update(Request $request, WorkforceAbsenceType $type): RedirectResponse
    {
        $companyId = (int) session('company_id');
        abort_unless(
            $type->company_id === null || (int) $type->company_id === $companyId,
            404
        );

        $data = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'requires_approval' => ['nullable', 'boolean'],
            'requires_documentation' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        // Catálogo global: solo activar/ordenar a nivel de visualización; no mutar flags laborales base.
        if ($type->company_id === null) {
            $type->is_active = $request->boolean('is_active');
            if (array_key_exists('sort_order', $data)) {
                $type->sort_order = (int) $data['sort_order'];
            }
            $type->save();
        } else {
            $type->fill([
                'is_active' => $request->boolean('is_active'),
                'requires_approval' => $request->boolean('requires_approval'),
                'requires_documentation' => $request->boolean('requires_documentation'),
                'sort_order' => (int) ($data['sort_order'] ?? $type->sort_order),
            ])->save();
        }

        return redirect()
            ->route('settings.workforce.absence-types')
            ->with('status', 'Tipo de ausencia actualizado. Siguen mostrándose en gris en Horarios y turnos.');
    }
}

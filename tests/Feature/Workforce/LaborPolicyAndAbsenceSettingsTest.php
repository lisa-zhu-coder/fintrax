<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceEmployeeContractAssignment;
use App\Models\WorkforceLaborPolicy;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Services\Workforce\AbsenceTypeSettingsService;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\LaborPolicyService;
use App\Services\Workforce\ScheduleCoverageService;
use App\Support\SettingsNavigation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class LaborPolicyAndAbsenceSettingsTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $storeB;

    private Role $editor;

    private Role $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.timezone' => 'Europe/Madrid',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        date_default_timezone_set('Europe/Madrid');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();

        Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->editor = Role::create([
            'key' => 'hr_editor',
            'name' => 'HR Editor',
            'level' => 40,
            'permissions' => [
                'settings.workforce_labor_policies.view' => true,
                'settings.workforce_labor_policies.edit' => true,
                'settings.workforce_contract_profiles.view' => true,
                'settings.workforce_contract_profiles.edit' => true,
                'settings.workforce_absence_types.view' => true,
                'settings.workforce_absence_types.edit' => true,
                'settings.workforce_time_control.view' => true,
                'hr.employees.view_store' => true,
                'hr.employees.edit' => true,
                'hr.employees.configure' => true,
                'hr.employees.create' => true,
            ],
        ]);
        $this->viewer = Role::create([
            'key' => 'hr_viewer',
            'name' => 'HR Viewer',
            'level' => 10,
            'permissions' => [
                'settings.workforce_labor_policies.view' => true,
                'settings.workforce_contract_profiles.view' => true,
                'settings.workforce_absence_types.view' => true,
                'hr.employees.view_store' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'MiraMira', 'slug' => 'mm']);
        $this->storeB = Store::create(['company_id' => $this->companyB->id, 'name' => 'Kyoto', 'slug' => 'ky']);
    }

    public function test_labor_policy_resolves_company_store_and_profile_by_date(): void
    {
        $user = $this->user($this->editor, $this->company);
        $svc = app(LaborPolicyService::class);
        $profile = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '40h comercio',
            'schedule_type' => 'weekly_hours',
            'weekly_hours' => 40,
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $t0 = CarbonImmutable::parse('2026-01-01 10:00:00', 'UTC');
        $t1 = CarbonImmutable::parse('2026-02-01 10:00:00', 'UTC');
        $t2 = CarbonImmutable::parse('2026-03-01 10:00:00', 'UTC');
        $t3 = CarbonImmutable::parse('2026-04-01 10:00:00', 'UTC');

        $companyPolicy = $svc->publish($user, $this->company->id, null, null, [
            'tolerances' => ['early_arrival_minutes' => 3],
        ], 'empresa', $t0);
        $storePolicy = $svc->publish($user, $this->company->id, $this->store->id, null, [
            'tolerances' => ['early_arrival_minutes' => 7],
        ], 'store', $t1);
        $profilePolicy = $svc->publish($user, $this->company->id, null, $profile->id, [
            'tolerances' => ['early_arrival_minutes' => 11],
        ], 'perfil', $t1);

        $this->assertSame(3, $svc->resolvedRules($this->company->id, null, null, $t3)['rules']['tolerances']['early_arrival_minutes']);
        $this->assertSame(7, $svc->resolvedRules($this->company->id, $this->store->id, null, $t3)['rules']['tolerances']['early_arrival_minutes']);
        $this->assertSame(11, $svc->resolvedRules($this->company->id, null, $profile->id, $t3)['rules']['tolerances']['early_arrival_minutes']);
        $this->assertSame($companyPolicy->id, $svc->resolvedRules($this->company->id, null, null, $t3)['policy_id']);
        $this->assertSame($storePolicy->id, $svc->resolvedRules($this->company->id, $this->store->id, null, $t3)['policy_id']);
        $this->assertSame($profilePolicy->id, $svc->resolvedRules($this->company->id, null, $profile->id, $t3)['policy_id']);

        // Histórico: v2 no cambia la lectura en el pasado.
        $svc->publish($user, $this->company->id, null, null, [
            'tolerances' => ['early_arrival_minutes' => 99],
        ], 'v2', $t2);
        $this->assertSame(3, $svc->resolvedRules($this->company->id, null, null, $t0->addHour())['rules']['tolerances']['early_arrival_minutes']);
        $this->assertSame(99, $svc->resolvedRules($this->company->id, null, null, $t3)['rules']['tolerances']['early_arrival_minutes']);
    }

    public function test_contract_assignment_preserves_history_and_blocks_overlap(): void
    {
        $user = $this->user($this->editor, $this->company);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana',
            'hours' => 20,
            'start_date' => '2026-01-01',
        ]);
        $p20 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '20h',
            'weekly_hours' => 20,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
        $p30 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '30h',
            'weekly_hours' => 30,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $svc = app(ContractProfileService::class);
        $a1 = $svc->assignToEmployee($user, $employee, $p20, ['valid_from' => '2026-01-01']);
        $a2 = $svc->assignToEmployee($user, $employee, $p30, ['valid_from' => '2026-06-01']);

        $this->assertSame('2026-05-31', $a1->fresh()->valid_to->toDateString());
        $this->assertSame(20.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-03-01')));
        $this->assertSame(30.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-07-01')));
        $this->assertSame(20.0, (float) $employee->fresh()->hours); // assignToEmployee no reescribe employees.hours

        // Un cambio intermedio cierra el tramo anterior y sustituye vigencias futuras pendientes.
        $a3 = $svc->assignToEmployee($user, $employee, $p20, [
            'valid_from' => '2026-03-01',
            'valid_to' => '2026-03-15',
        ]);
        $this->assertSame('2026-02-28', $a1->fresh()->valid_to->toDateString());
        $this->assertNull(WorkforceEmployeeContractAssignment::query()->find($a2->id));
        $this->assertSame('2026-03-15', $a3->fresh()->valid_to->toDateString());
        $this->assertSame(20.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-03-10')));
        // Sin asignación vigente en abril: cae a employees.hours (compatibilidad).
        $this->assertSame(20.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-04-01')));
    }

    public function test_absence_counter_groups_and_coverage_compatibility(): void
    {
        $included = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'vac',
            'name' => 'Vacaciones',
            'counter_group' => 'included',
            'covers_scheduled_obligation' => true,
            'is_justified' => true,
            'is_absence_block' => true,
            'is_active' => true,
        ]);
        $excluded = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'unj',
            'name' => 'Injustificada',
            'counter_group' => 'excluded',
            'covers_scheduled_obligation' => false,
            'is_justified' => false,
            'is_absence_block' => true,
            'is_active' => true,
        ]);
        $neutral = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'adm',
            'name' => 'Administrativa',
            'counter_group' => 'neutral',
            'covers_scheduled_obligation' => false,
            'is_justified' => true,
            'is_absence_block' => true,
            'is_active' => true,
        ]);

        $this->assertTrue(AbsenceTypeSettingsService::syncCoversFlag('included'));
        $this->assertFalse(AbsenceTypeSettingsService::syncCoversFlag('neutral'));
        $this->assertFalse(AbsenceTypeSettingsService::syncCoversFlag('excluded'));

        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Luis',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $version = $this->publishedWeek();

        WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'employee_id' => $employee->id,
            'absence_type_id' => $included->id,
            'starts_on' => '2026-11-03',
            'ends_on' => '2026-11-03',
            'coverage_mode' => 'day',
            'approval_status' => 'approved',
        ]);
        WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'employee_id' => $employee->id,
            'absence_type_id' => $neutral->id,
            'starts_on' => '2026-11-04',
            'ends_on' => '2026-11-04',
            'coverage_mode' => 'day',
            'approval_status' => 'approved',
        ]);
        WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'employee_id' => $employee->id,
            'absence_type_id' => $excluded->id,
            'starts_on' => '2026-11-05',
            'ends_on' => '2026-11-05',
            'coverage_mode' => 'day',
            'approval_status' => 'approved',
        ]);

        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
            'planned_break_minutes' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shift->id,
            'starts_at' => '2026-11-02 09:00:00',
            'ends_at' => '2026-11-02 17:00:00',
            'sort_order' => 0,
        ]);

        $summary = app(ScheduleCoverageService::class)->summarizeEmployeeWeek(
            $employee,
            $version->fresh(['shifts.slots', 'absences.type']),
            CarbonImmutable::parse('2026-11-02'),
            CarbonImmutable::parse('2026-11-08'),
            480,
        );

        $this->assertSame(960, $summary['justified_absence_minutes']); // included + neutral (ambas justificadas)
        $this->assertSame(480, $summary['unjustified_minutes']); // excluded
        // Contador: turno 8h + included 8h; neutral no suma cobertura
        $this->assertSame(960, $summary['covered_obligation_minutes']);
    }

    public function test_settings_ui_permissions_and_multicompany(): void
    {
        WorkforceAbsenceType::create([
            'company_id' => null,
            'code' => 'vacation',
            'name' => 'Vacaciones',
            'counter_group' => 'included',
            'covers_scheduled_obligation' => true,
            'accrues_vacation_rights' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $editor = $this->user($this->editor, $this->company);
        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.absence-types'))
            ->assertOk()
            ->assertSee('Incluidas en el contador')
            ->assertSee('No incluidas en el contador')
            ->assertSee('Neutras en el contador')
            ->assertSee('Adquisición de vacaciones')
            ->assertSee('Puede solicitarlo el empleado')
            ->assertSee('dark:bg-slate-800', false)
            ->assertSee('Avanzado')
            ->assertSee('absence-advanced-drawer', false)
            ->assertDontSee('Editar tipo')
            ->assertDontSee('Catálogo base')
            ->assertDontSee('Cámbialo en configuración avanzada')
            ->assertDontSee('sick_leave')
            ->assertDontSee('Pendiente de revisión');

        $typeId = WorkforceAbsenceType::query()->where('code', 'vacation')->value('id');
        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.absence-types.advanced', $typeId))
            ->assertOk()
            ->assertSee('Vacaciones')
            ->assertSee('Excepción por ámbito y vigencia')
            ->assertSee('Historial')
            ->assertSee('data-advanced-type-id="'.$typeId.'"', false);

        $laborPage = $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.labor-policies'))
            ->assertOk()
            ->assertSee('Políticas laborales')
            ->assertSee('Descansos')
            ->assertSee('Tolerancias')
            ->assertSee('Cálculo de horas')
            ->assertSee('Noches y festivos')
            ->assertSee('Configuración avanzada')
            ->assertSee('¿Qué ocurre cuando un empleado tiene un descanso previsto')
            ->assertSee('Valores recomendados', false)
            ->assertSee('Avisos de puntualidad')
            ->assertSee('No confundir con Control horario')
            ->assertSee('id="lp-section-select"', false)
            ->assertSee('data-section-panel="hours"', false)
            ->assertSee('data-section-panel="advanced"', false)
            ->assertSee('beforeunload', false)
            ->assertSee('Horarios y fichajes')
            ->assertSee('Normativa y contratos')
            ->assertDontSee('>D1<', false)
            ->assertDontSee('Override')
            ->assertDontSee('data-section-btn=');

        // Todas las categorías viven en el mismo DOM (cambio sin recarga).
        $html = $laborPage->getContent();
        foreach (['breaks', 'tolerances', 'hours', 'bands', 'advanced'] as $section) {
            $this->assertStringContainsString('data-section-panel="'.$section.'"', $html);
        }

        foreach (['tolerances', 'hours', 'bands', 'advanced'] as $section) {
            $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
                ->get(route('settings.workforce.labor-policies', ['section' => $section]))
                ->assertOk();
        }

        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.labor-policies', ['section' => 'tolerances']))
            ->assertOk()
            ->assertSee('Entrada anticipada')
            ->assertSee('No eliminan minutos fichados')
            ->assertSee('Control horario')
            ->assertSee('conceptos distintos', false);

        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.time-control'))
            ->assertOk()
            ->assertSee('Tolerancias de propuesta Validado')
            ->assertSee('Políticas laborales');

        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.labor-policies.update'), [
                'rounding_mode' => 'display_only',
                'rounding_minutes' => 0,
                'tolerance_early_arrival_minutes' => 5,
                'tolerance_late_arrival_minutes' => 5,
                'tolerance_early_departure_minutes' => 5,
                'tolerance_late_departure_minutes' => 5,
                'contractual_balance_method' => 'period',
                'comparisons_vs_contractual' => 1,
                'comparisons_vs_planned' => 1,
                'breaks_auto_deduct_uncredited' => 1, // debe ignorarse / forzarse a false
                'section' => 'advanced',
                'change_notes' => 'test',
            ])->assertRedirect();

        $published = WorkforceLaborPolicy::query()->where('company_id', $this->company->id)->latest('id')->first();
        $this->assertFalse((bool) data_get($published?->rules, 'breaks.auto_deduct_uncredited'));

        $this->assertDatabaseHas('workforce_labor_policies', [
            'company_id' => $this->company->id,
            'version' => 1,
        ]);
        $this->assertDatabaseHas('workforce_audit_logs', [
            'action' => 'labor_policy.published',
            'company_id' => $this->company->id,
        ]);

        // Segundo guardado (otro ámbito) crea versión propia sin alterar la de empresa.
        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.labor-policies.update'), [
                'store_id' => $this->store->id,
                'rounding_mode' => 'display_only',
                'rounding_minutes' => 0,
                'tolerance_early_arrival_minutes' => 8,
                'tolerance_late_arrival_minutes' => 8,
                'tolerance_early_departure_minutes' => 8,
                'tolerance_late_departure_minutes' => 8,
                'contractual_balance_method' => 'period',
                'comparisons_vs_contractual' => 1,
                'comparisons_vs_planned' => 0,
                'section' => 'tolerances',
                'change_notes' => 'excepción tienda',
            ])->assertRedirect(route('settings.workforce.labor-policies', [
                'store_id' => $this->store->id,
                'section' => 'tolerances',
            ]));

        $storePolicy = WorkforceLaborPolicy::query()
            ->where('company_id', $this->company->id)
            ->where('store_id', $this->store->id)
            ->whereNull('contract_profile_id')
            ->latest('id')
            ->first();
        $this->assertNotNull($storePolicy);
        $this->assertSame(1, (int) $storePolicy->version);
        $this->assertSame(8, (int) data_get($storePolicy->rules, 'tolerances.early_arrival_minutes'));
        $this->assertFalse((bool) data_get($storePolicy->rules, 'comparisons.vs_planned'));
        $this->assertSame(1, WorkforceLaborPolicy::query()
            ->where('company_id', $this->company->id)
            ->whereNull('store_id')
            ->whereNull('contract_profile_id')
            ->count());

        $viewer = $this->user($this->viewer, $this->company);
        $this->actingAs($viewer)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.labor-policies.update'), [
                'rounding_mode' => 'display_only',
                'rounding_minutes' => 0,
                'tolerance_early_arrival_minutes' => 1,
                'tolerance_late_arrival_minutes' => 1,
                'tolerance_early_departure_minutes' => 1,
                'tolerance_late_departure_minutes' => 1,
                'contractual_balance_method' => 'period',
            ])->assertForbidden();

        $outsider = $this->user($this->editor, $this->companyB);
        $policy = WorkforceLaborPolicy::query()->where('company_id', $this->company->id)->first();
        $this->assertNotNull($policy);
        $this->assertNull(
            app(LaborPolicyService::class)->resolveActive($this->companyB->id)
        );

        $tabs = collect(SettingsNavigation::tabDefinitions()['hr'])->pluck('label');
        $this->assertTrue($tabs->contains('Políticas laborales'));
        $this->assertTrue($tabs->contains('Perfiles contractuales'));
        $this->assertTrue($tabs->contains('Tipos de ausencia'));
    }

    public function test_absence_compact_table_bulk_and_locked_flags(): void
    {
        $user = $this->user($this->editor, $this->company);
        $type = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'it',
            'name' => 'IT',
            'counter_group' => 'included',
            'covers_scheduled_obligation' => true,
            'is_justified' => true,
            'is_active' => true,
            'accrues_vacation_rights' => false,
            'employee_requestable' => false,
            'review_status' => 'needs_review',
            'locked_flags' => ['is_justified', 'accrues_vacation_rights'],
        ]);

        $this->assertSame('pending', $type->propertyDecision('accrues_vacation_rights', $this->company->id));
        $this->assertSame('Por configurar', $type->propertyDecisionLabel('employee_requestable', $this->company->id));

        $panelA = $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.absence-types.advanced', $type))
            ->assertOk()
            ->assertSee('IT')
            ->assertSee('Grupo del contador')
            ->assertSee('Historial')
            ->assertSee('confirm_publish', false)
            ->assertSee('data-advanced-type-id="'.$type->id.'"', false);

        $other = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'other',
            'name' => 'Otra ausencia',
            'counter_group' => 'neutral',
            'is_active' => true,
        ]);
        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.absence-types.advanced', $other))
            ->assertOk()
            ->assertSee('Otra ausencia')
            ->assertDontSee('data-advanced-type-id="'.$type->id.'"', false)
            ->assertSee('data-advanced-type-id="'.$other->id.'"', false);

        $viewer = $this->user($this->viewer, $this->company);
        $this->actingAs($viewer)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.absence-types.advanced', $type))
            ->assertOk()
            ->assertSee('Solo lectura');

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->put(route('settings.workforce.absence-types.update', $type), [
                'name' => 'IT',
                'is_active' => 1,
                'counter_group' => 'included',
                'is_justified' => 0, // locked
                'coverage_hours_method' => 'day',
                'remuneration_treatment' => 'unknown',
            ])->assertSessionHasErrors('is_justified');

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.absence-types.bulk'), [
                'rows' => [[
                    'id' => $type->id,
                    'is_active' => 1,
                    'counter_group' => 'excluded',
                    'accrues_vacation_rights' => 'yes', // locked → ignored
                    'employee_requestable' => 'yes',
                ]],
                'filter' => 'all',
            ])->assertRedirect();

        $type->refresh();
        $this->assertSame('excluded', $type->counter_group);
        $this->assertFalse((bool) $type->covers_scheduled_obligation);
        $this->assertFalse((bool) $type->accrues_vacation_rights); // locked
        $this->assertTrue((bool) $type->employee_requestable);
        $this->assertSame('ok', $type->review_status);

        $global = WorkforceAbsenceType::create([
            'company_id' => null,
            'code' => 'base_vac',
            'name' => 'Vacaciones base',
            'counter_group' => 'included',
            'covers_scheduled_obligation' => true,
            'is_active' => true,
            'accrues_vacation_rights' => true,
            'employee_requestable' => true,
            'review_status' => 'ok',
        ]);
        $this->assertSame('pending', $global->propertyDecision('accrues_vacation_rights', $this->company->id));

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.absence-types.rules', $global), [
                'counter_group' => 'included',
                'accrues_vacation_rights' => 1,
                'employee_requestable' => 0,
                'confirm_publish' => 1,
                'change_notes' => 'definición empresa',
            ])->assertRedirect();

        $global->refresh();
        $this->assertSame('yes', $global->propertyDecision('accrues_vacation_rights', $this->company->id));
        $this->assertSame('no', $global->propertyDecision('employee_requestable', $this->company->id));

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.absence-types.rules', $type), [
                'counter_group' => 'neutral',
                // sin confirm_publish
            ])->assertSessionHasErrors('confirm_publish');
    }

    public function test_contract_profiles_catalog_create_fixed_variable_and_deactivate(): void
    {
        $user = $this->user($this->editor, $this->company);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.contract-profiles.store'), [
                'name' => 'Parcial 20h',
                'distribution_mode' => 'variable',
                'weekly_hours' => 20,
                'is_active' => 1,
            ])->assertRedirect(route('settings.workforce.contract-profiles'));

        $variable = WorkforceContractProfile::query()->where('name', 'Parcial 20h')->first();
        $this->assertNotNull($variable);
        $this->assertSame('weekly_hours', $variable->schedule_type);
        $this->assertNotNull($variable->code);
        $this->assertSame(20.0, (float) $variable->weekly_hours);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.contract-profiles.store'), [
                'name' => 'Fija 32h',
                'distribution_mode' => 'fixed',
                'weekly_hours' => 32,
                'dist_mon' => 8,
                'dist_tue' => 8,
                'dist_wed' => 8,
                'dist_thu' => 8,
                'dist_fri' => 0,
                'is_active' => 1,
            ])->assertRedirect();

        $fixed = WorkforceContractProfile::query()->where('name', 'Fija 32h')->first();
        $this->assertSame('distributed', $fixed->schedule_type);
        $this->assertSame(32.0, $fixed->distributionTotalHours());

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.contract-profiles.store'), [
                'name' => 'Descuadrada',
                'distribution_mode' => 'fixed',
                'weekly_hours' => 40,
                'dist_mon' => 8,
                'dist_tue' => 8,
            ])->assertSessionHasErrors('weekly_hours');

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.contract-profiles'))
            ->assertOk()
            ->assertSee('Parcial 20h')
            ->assertSee('Fija 32h')
            ->assertSee('Nuevo perfil')
            ->assertSee('Empleados')
            ->assertDontSee('Override')
            ->assertDontSee('employees.hours')
            ->assertDontSee('Asignar perfil a empleado')
            ->assertSee('dark:bg-slate-800', false);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.contract-profiles.deactivate', $variable))
            ->assertRedirect();
        $this->assertFalse((bool) $variable->fresh()->is_active);
    }

    public function test_contract_assignment_from_employee_card(): void
    {
        $user = $this->user($this->editor, $this->company);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Carla Contrato',
            'position' => 'Dependiente',
            'hours' => 20,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->store->id);
        $p20 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '20h',
            'code' => 'H20',
            'weekly_hours' => 20,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
        $p30 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '30h',
            'code' => 'H30',
            'weekly_hours' => 30,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $edit = $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('Datos laborales')
            ->assertSee('Contrato y jornada')
            ->assertSee('Jornada habitual')
            ->assertSee('Cambiar jornada habitual')
            ->assertSee('Programar cambio temporal')
            ->assertSee('Sin historial registrado')
            ->assertSee('Introducir jornada manualmente')
            ->assertSee('Fecha de aplicación de esta jornada')
            ->assertSee('Este empleado tiene una jornada diferente a la del perfil')
            ->assertDontSee('Override')
            ->assertDontSee('weekly_hours_override')
            ->assertDontSee('Vigente desde');

        $job = JobPosition::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Dependiente',
            'sort_order' => 1,
        ]);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->put(route('employees.update', $employee), [
                'first_name' => 'Carla',
                'last_name' => 'Contrato',
                'dni' => '12345678A',
                'job_position_id' => $job->id,
                'hours' => 20,
                'start_date' => '2026-01-01',
                'store_ids' => [$this->store->id],
                'contract_profile_id' => $p20->id,
                'contract_valid_from' => '2026-01-01',
                'contract_touched' => 1,
            ])->assertRedirect(route('employees.show', $employee));

        // Perfil sin excepción: no sincroniza employees.hours en silencio.
        $this->assertSame(20.0, (float) $employee->fresh()->hours);
        $this->assertSame(1, WorkforceEmployeeContractAssignment::query()->where('employee_id', $employee->id)->count());

        // Edición de datos personales sin tocar la jornada: no crea asignaciones nuevas.
        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->put(route('employees.update', $employee), [
                'first_name' => 'Carla',
                'last_name' => 'Contrato Actualizada',
                'dni' => '12345678A',
                'job_position_id' => $job->id,
                'hours' => 20,
                'start_date' => '2026-01-01',
                'store_ids' => [$this->store->id],
                'contract_profile_id' => $p20->id,
                'contract_valid_from' => '2026-01-01',
                'contract_touched' => 0,
            ])->assertRedirect(route('employees.show', $employee));
        $this->assertSame('Carla Contrato Actualizada', $employee->fresh()->full_name);
        $this->assertSame(1, WorkforceEmployeeContractAssignment::query()->where('employee_id', $employee->id)->count());

        // Cambio 20 → 30 h con vigencia futura: no altera employees.hours.
        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->put(route('employees.update', $employee), [
                'first_name' => 'Carla',
                'last_name' => 'Contrato Actualizada',
                'dni' => '12345678A',
                'job_position_id' => $job->id,
                'hours' => 30,
                'start_date' => '2026-01-01',
                'store_ids' => [$this->store->id],
                'contract_profile_id' => $p30->id,
                'contract_valid_from' => '2099-01-01',
                'contract_touched' => 1,
            ])->assertRedirect(route('employees.show', $employee));

        $svc = app(ContractProfileService::class);
        $this->assertSame(20.0, $svc->weeklyHoursFor($employee->fresh()));
        $this->assertSame(20.0, (float) $employee->fresh()->hours);
        $this->assertSame(30.0, $svc->weeklyHoursFor($employee->fresh(), CarbonImmutable::parse('2099-01-01')));

        // Cambio vigente + excepción individual (sí escribe hours porque el usuario la introduce).
        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->put(route('employees.update', $employee), [
                'first_name' => 'Carla',
                'last_name' => 'Contrato Actualizada',
                'dni' => '12345678A',
                'job_position_id' => $job->id,
                'hours' => 28,
                'start_date' => '2026-01-01',
                'store_ids' => [$this->store->id],
                'contract_profile_id' => $p30->id,
                'contract_valid_from' => '2026-06-01',
                'use_custom_hours' => 1,
                'contract_touched' => 1,
            ])->assertRedirect(route('employees.show', $employee));

        $this->assertSame(20.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-03-01')));
        $this->assertSame(28.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-07-01')));
        $this->assertSame(28.0, (float) $employee->fresh()->hours);

        $page = $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('employees.show', $employee))
            ->assertOk()
            ->assertSee('Contrato y jornada')
            ->assertSee('Tipo de jornada')
            ->assertSee('30h')
            ->assertSee('Consultar cambios anteriores')
            ->assertSee('excepción');
        // show conserva el historial; la ficha de edición usa «Historial de jornada»

        $this->assertStringContainsString('28', $page->getContent());

        $viewer = $this->user($this->viewer, $this->company);
        $this->actingAs($viewer)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.contract-assignment', $employee), [
                'contract_profile_id' => $p20->id,
                'valid_from' => '2026-09-01',
            ])->assertForbidden();

        $outsider = $this->user($this->editor, $this->companyB);
        $this->actingAs($outsider)->withSession(['company_id' => $this->companyB->id])
            ->post(route('employees.contract-assignment', $employee), [
                'contract_profile_id' => $p30->id,
                'valid_from' => '2026-01-01',
            ])->assertNotFound();
    }

    public function test_employee_create_with_contract_profile_is_transactional(): void
    {
        $user = $this->user($this->editor, $this->company);
        $job = JobPosition::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Dependiente',
            'sort_order' => 1,
        ]);

        $profile = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => 'Completa 40',
            'code' => 'C40',
            'weekly_hours' => 40,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.store'), [
                'first_name' => 'Nueva',
                'last_name' => 'Empleada',
                'dni' => '87654321B',
                'job_position_id' => $job->id,
                'hours' => 40,
                'start_date' => '2026-02-01',
                'store_ids' => [$this->store->id],
                'contract_profile_id' => $profile->id,
                'contract_valid_from' => '2026-02-01',
                'contract_touched' => 1,
            ])->assertRedirect(route('employees.index'));

        $created = Employee::query()->where('full_name', 'Nueva Empleada')->first();
        $this->assertNotNull($created);
        $assignment = WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $created->id)
            ->first();
        $this->assertNotNull($assignment);
        $this->assertSame((int) $profile->id, (int) $assignment->contract_profile_id);
        $this->assertSame(40.0, app(ContractProfileService::class)->weeklyHoursFor($created));
    }

    private function user(Role $role, Company $company): User
    {
        return User::create([
            'company_id' => $company->id,
            'username' => 'u'.Str::random(6),
            'name' => 'User',
            'email' => Str::random(6).'@test.com',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $company->id === $this->company->id ? $this->store->id : $this->storeB->id,
            'is_active' => true,
        ]);
    }

    private function publishedWeek(): WorkforceSchedulePlanVersion
    {
        $plan = WorkforceSchedulePlan::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-02',
            'period_end' => '2026-11-08',
            'timezone' => 'Europe/Madrid',
        ]);

        return WorkforceSchedulePlanVersion::create([
            'uuid' => (string) Str::uuid(),
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
        ]);
    }
}

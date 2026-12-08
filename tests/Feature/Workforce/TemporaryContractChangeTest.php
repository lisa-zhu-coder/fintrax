<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceEmployeeContractAssignment;
use App\Services\Workforce\ContractProfileService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class TemporaryContractChangeTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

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
                'settings.workforce_contract_profiles.view' => true,
                'settings.workforce_contract_profiles.edit' => true,
                'hr.employees.view_store' => true,
                'hr.employees.edit' => true,
                'hr.employees.create' => true,
            ],
        ]);
        $this->viewer = Role::create([
            'key' => 'hr_viewer',
            'name' => 'HR Viewer',
            'level' => 10,
            'permissions' => [
                'settings.workforce_contract_profiles.view' => true,
                'hr.employees.view_store' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'MiraMira', 'slug' => 'mm']);
        Store::create(['company_id' => $this->companyB->id, 'name' => 'Kyoto', 'slug' => 'ky']);
    }

    public function test_temporary_36_to_40_to_36_resolves_by_date_without_cron(): void
    {
        [$user, $employee, $p36, $p40, $svc] = $this->seedHabitual36();

        $result = $svc->assignTemporaryChange($user, $employee, [
            'contract_profile_id' => $p40->id,
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
            'reason' => 'Campaña de Navidad',
        ]);

        $temporary = $result['temporary'];
        $return = $result['return'];

        $this->assertSame(WorkforceEmployeeContractAssignment::KIND_TEMPORARY, $temporary->assignment_kind);
        $this->assertSame(WorkforceEmployeeContractAssignment::KIND_RETURN, $return->assignment_kind);
        $this->assertSame($temporary->change_group, $return->change_group);
        $this->assertSame('2026-12-01', $temporary->valid_from->toDateString());
        $this->assertSame('2026-12-31', $temporary->valid_to->toDateString());
        $this->assertSame('2027-01-01', $return->valid_from->toDateString());
        $this->assertNull($return->valid_to);
        $this->assertSame((int) $p36->id, (int) $return->contract_profile_id);

        // Historial truncado + temporal + retorno.
        $habitual = WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_STANDARD)
            ->first();
        $this->assertSame('2026-11-30', $habitual->valid_to->toDateString());

        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-11-30')));
        $this->assertSame(40.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-12-01')));
        $this->assertSame(40.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-12-15')));
        $this->assertSame(40.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-12-31')));
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2027-01-01')));
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2027-06-01')));

        $this->assertSame('36', $svc->contractHoursLabelForRange(
            $employee,
            CarbonImmutable::parse('2026-11-23'),
            CarbonImmutable::parse('2026-11-29'),
        ));
        $this->assertSame('40', $svc->contractHoursLabelForRange(
            $employee,
            CarbonImmutable::parse('2026-12-07'),
            CarbonImmutable::parse('2026-12-13'),
        ));
        $this->assertSame('36', $svc->contractHoursLabelForRange(
            $employee,
            CarbonImmutable::parse('2027-01-04'),
            CarbonImmutable::parse('2027-01-10'),
        ));
        $this->assertSame('36 / 40', $svc->contractHoursLabelForRange(
            $employee,
            CarbonImmutable::parse('2026-11-30'),
            CarbonImmutable::parse('2026-12-06'),
        ));
        $this->assertSame('40 / 36', $svc->contractHoursLabelForRange(
            $employee,
            CarbonImmutable::parse('2026-12-28'),
            CarbonImmutable::parse('2027-01-03'),
        ));

        // employees.hours no se reescribe (compatibilidad / sin sync silenciosa).
        $this->assertSame(36.0, (float) $employee->fresh()->hours);

        // Perfil compartido no muta: otro empleado con el mismo perfil sigue en 36.
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Otro',
            'hours' => 36,
            'start_date' => '2026-01-01',
        ]);
        $svc->assignToEmployee($user, $other, $p36, ['valid_from' => '2026-01-01']);
        $this->assertSame(36.0, $svc->weeklyHoursFor($other, CarbonImmutable::parse('2026-12-15')));
        $this->assertSame(36.0, (float) $p36->fresh()->weekly_hours);

        $this->assertSame('Temporal programado', $svc->assignmentStatusLabel($temporary, CarbonImmutable::parse('2026-11-01')));
        $this->assertSame('Temporal vigente', $svc->assignmentStatusLabel($temporary, CarbonImmutable::parse('2026-12-10')));
        $this->assertSame('Temporal finalizado', $svc->assignmentStatusLabel($temporary, CarbonImmutable::parse('2027-01-02')));
        $this->assertSame('Retorno previsto', $svc->assignmentStatusLabel($return, CarbonImmutable::parse('2026-12-10')));
        $this->assertSame('Retorno vigente', $svc->assignmentStatusLabel($return, CarbonImmutable::parse('2027-01-02')));
    }

    public function test_temporary_manual_hours_without_new_catalog_profile(): void
    {
        [$user, $employee, $p36, , $svc] = $this->seedHabitual36();

        $result = $svc->assignTemporaryChange($user, $employee, [
            'weekly_hours' => 40,
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
            'reason' => 'Ampliación manual',
        ]);

        $this->assertSame((int) $p36->id, (int) $result['temporary']->contract_profile_id);
        $this->assertSame(40.0, (float) $result['temporary']->weekly_hours_override);
        $this->assertSame(40.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-12-20')));
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2027-01-01')));
        $this->assertSame(36.0, (float) $p36->fresh()->weekly_hours);
    }

    public function test_future_temporary_and_http_endpoints(): void
    {
        [$user, $employee, $p36, $p40] = $this->seedHabitual36();

        $this->actingAs($user)
            ->withSession(['company_id' => $this->company->id])
            ->post(route('employees.contract-temporary', $employee), [
                'temp_contract_profile_id' => $p40->id,
                'temp_valid_from' => '2099-03-01',
                'temp_valid_to' => '2099-03-31',
                'temp_reason' => 'Campaña futura',
            ])
            ->assertRedirect(route('employees.edit', $employee));

        $svc = app(ContractProfileService::class);
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2099-02-28')));
        $this->assertSame(40.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2099-03-15')));
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2099-04-01')));

        $temporary = WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_TEMPORARY)
            ->first();
        $this->assertNotNull($temporary);

        $this->actingAs($user)
            ->withSession(['company_id' => $this->company->id])
            ->post(route('employees.contract-temporary.reschedule', [$employee, $temporary]), [
                'temp_valid_from' => '2099-03-05',
                'temp_valid_to' => '2099-03-20',
            ])
            ->assertRedirect(route('employees.edit', $employee));

        $temporary->refresh();
        $this->assertSame('2099-03-05', $temporary->valid_from->toDateString());
        $this->assertSame('2099-03-20', $temporary->valid_to->toDateString());
        $return = WorkforceEmployeeContractAssignment::query()
            ->where('change_group', $temporary->change_group)
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_RETURN)
            ->first();
        $this->assertSame('2099-03-21', $return->valid_from->toDateString());
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2099-03-04')));
        $this->assertSame(40.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2099-03-10')));
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2099-03-21')));

        $this->assertTrue(
            WorkforceAuditLog::query()->where('action', 'contract_assignment.temporary_rescheduled')->exists()
        );

        $this->actingAs($user)
            ->withSession(['company_id' => $this->company->id])
            ->post(route('employees.contract-temporary.cancel', [$employee, $temporary]))
            ->assertRedirect(route('employees.edit', $employee));

        $this->assertNull(WorkforceEmployeeContractAssignment::query()->find($temporary->id));
        $this->assertNull(WorkforceEmployeeContractAssignment::query()->find($return->id));
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2099-03-10')));
        $habitual = WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_STANDARD)
            ->first();
        $this->assertNull($habitual->valid_to);
        $this->assertTrue(
            WorkforceAuditLog::query()->where('action', 'contract_assignment.temporary_cancelled')->exists()
        );
        $this->assertSame((int) $p36->id, (int) $habitual->contract_profile_id);
    }

    public function test_viewer_cannot_create_temporary_change(): void
    {
        [$editor, $employee, , $p40] = $this->seedHabitual36();
        $viewer = $this->user($this->viewer, $this->company);

        $this->actingAs($viewer)
            ->withSession(['company_id' => $this->company->id])
            ->post(route('employees.contract-temporary', $employee), [
                'temp_contract_profile_id' => $p40->id,
                'temp_valid_from' => '2026-12-01',
                'temp_valid_to' => '2026-12-31',
            ])
            ->assertForbidden();

        $this->assertSame(0, WorkforceEmployeeContractAssignment::query()
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_TEMPORARY)
            ->count());
        unset($editor);
    }

    public function test_company_isolation_blocks_foreign_employee(): void
    {
        [$user, $employee, , $p40] = $this->seedHabitual36();
        $otherCompanyUser = $this->user($this->editor, $this->companyB);

        $response = $this->actingAs($otherCompanyUser)
            ->withSession(['company_id' => $this->companyB->id])
            ->post(route('employees.contract-temporary', $employee), [
                'temp_contract_profile_id' => $p40->id,
                'temp_valid_from' => '2026-12-01',
                'temp_valid_to' => '2026-12-31',
            ]);

        $this->assertTrue(in_array($response->status(), [403, 404], true));
        $this->assertSame(0, WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_TEMPORARY)
            ->count());
    }

    public function test_editing_other_employee_fields_does_not_alter_jornada(): void
    {
        [$user, $employee, $p36, $p40, $svc] = $this->seedHabitual36();
        $svc->assignTemporaryChange($user, $employee, [
            'contract_profile_id' => $p40->id,
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
        ]);

        $job = JobPosition::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Dependiente',
            'sort_order' => 1,
        ]);

        $before = WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->orderBy('id')
            ->get(['id', 'assignment_kind', 'valid_from', 'valid_to', 'contract_profile_id', 'weekly_hours_override'])
            ->toArray();

        $this->actingAs($user)
            ->withSession(['company_id' => $this->company->id])
            ->put(route('employees.update', $employee), [
                'first_name' => 'Ana',
                'last_name' => 'Actualizada',
                'dni' => '12345678A',
                'job_position_id' => $job->id,
                'start_date' => '2026-01-01',
                'hours' => 36,
                'store_ids' => [$this->store->id],
                'contract_touched' => 0,
            ])
            ->assertRedirect();

        $after = WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->orderBy('id')
            ->get(['id', 'assignment_kind', 'valid_from', 'valid_to', 'contract_profile_id', 'weekly_hours_override'])
            ->toArray();

        $this->assertSame($before, $after);
        $this->assertSame('Ana Actualizada', $employee->fresh()->full_name);
        $this->assertSame(40.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-12-15')));
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2027-01-01')));
        $this->assertSame((int) $p36->id, (int) WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_RETURN)
            ->value('contract_profile_id'));
    }

    public function test_temporary_rejects_overlapping_scheduled_assignment(): void
    {
        [$user, $employee, , $p40, $svc] = $this->seedHabitual36();
        $p32 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '32h',
            'weekly_hours' => 32,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        // Cambio permanente ya programado dentro del periodo temporal solicitado.
        $svc->assignToEmployee($user, $employee, $p32, ['valid_from' => '2026-12-15']);

        try {
            $svc->assignTemporaryChange($user, $employee, [
                'contract_profile_id' => $p40->id,
                'valid_from' => '2026-12-01',
                'valid_to' => '2026-12-31',
            ]);
            $this->fail('Se esperaba ValidationException por solapamiento.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('temp_valid_from', $e->errors());
            $this->assertStringContainsString('Ya hay un cambio programado', $e->errors()['temp_valid_from'][0]);
        }

        $this->assertSame(0, WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_TEMPORARY)
            ->count());
        $this->assertSame(32.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-12-20')));
    }

    public function test_edit_page_shows_compact_contract_ui(): void
    {
        [$user, $employee, , $p40, $svc] = $this->seedHabitual36();

        $this->actingAs($user)
            ->withSession(['company_id' => $this->company->id])
            ->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('Jornada habitual')
            ->assertSee('Programar cambio temporal')
            ->assertSee('temp-change-modal', false)
            ->assertDontSee('Cambio temporal activo/programado');

        $svc->assignTemporaryChange($user, $employee, [
            'contract_profile_id' => $p40->id,
            'valid_from' => '2099-03-01',
            'valid_to' => '2099-03-31',
            'reason' => 'Campaña de Navidad',
        ]);

        $this->actingAs($user)
            ->withSession(['company_id' => $this->company->id])
            ->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('Campaña de Navidad')
            ->assertSee('Programado')
            ->assertSee('Ver cambio')
            ->assertSee('Historial de jornada')
            ->assertDontSee('+ Programar cambio temporal');
    }

    public function test_show_page_surfaces_scheduled_and_active_temporary_change(): void
    {
        [$user, $employee, , $p40, $svc] = $this->seedHabitual36();

        $svc->assignTemporaryChange($user, $employee, [
            'contract_profile_id' => $p40->id,
            'valid_from' => '2099-03-01',
            'valid_to' => '2099-03-31',
            'reason' => 'Campaña de Navidad',
        ]);

        $this->actingAs($user)
            ->withSession(['company_id' => $this->company->id])
            ->get(route('employees.show', $employee))
            ->assertOk()
            ->assertSee('Contrato y jornada')
            ->assertSee('Campaña de Navidad')
            ->assertSee('Programado')
            ->assertSee('01/03/2099')
            ->assertSee('31/03/2099')
            ->assertSee('Retorno a 36 h el 01/04/2099')
            ->assertSee('Ver o gestionar cambio')
            ->assertSee('Consultar cambios anteriores');

        $frozen = CarbonImmutable::parse('2099-03-15 12:00:00', 'Europe/Madrid');
        \Carbon\Carbon::setTestNow($frozen);
        CarbonImmutable::setTestNow($frozen);
        try {
            $this->actingAs($user)
                ->withSession(['company_id' => $this->company->id])
                ->get(route('employees.show', $employee))
                ->assertOk()
                ->assertSee('Jornada habitual')
                ->assertSee('Jornada vigente ahora:')
                ->assertSee('40 h/semana')
                ->assertSee('Vigente')
                ->assertSee('Retorno a 36 h el 01/04/2099');
        } finally {
            \Carbon\Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_temporary_requires_stable_baseline(): void
    {
        $user = $this->user($this->editor, $this->company);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Sin perfil',
            'hours' => 36,
            'start_date' => '2026-01-01',
        ]);
        $svc = app(ContractProfileService::class);

        $this->expectException(ValidationException::class);
        $svc->assignTemporaryChange($user, $employee, [
            'weekly_hours' => 40,
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
        ]);
    }

    public function test_temporary_preserves_later_scheduled_assignment(): void
    {
        [$user, $employee, $p36, $p40, $svc] = $this->seedHabitual36();
        $p32 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '32h',
            'weekly_hours' => 32,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        // Cambio permanente futuro ya programado.
        $svc->assignToEmployee($user, $employee, $p32, ['valid_from' => '2027-06-01']);

        $svc->assignTemporaryChange($user, $employee, [
            'contract_profile_id' => $p40->id,
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
        ]);

        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-11-15')));
        $this->assertSame(40.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2026-12-15')));
        $this->assertSame(36.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2027-01-15')));
        $this->assertSame(32.0, $svc->weeklyHoursFor($employee, CarbonImmutable::parse('2027-06-15')));

        $return = WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employee->id)
            ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_RETURN)
            ->first();
        $this->assertSame('2027-05-31', $return->valid_to->toDateString());
        $this->assertSame((int) $p36->id, (int) $return->contract_profile_id);
    }

    /**
     * @return array{0: User, 1: Employee, 2: WorkforceContractProfile, 3: WorkforceContractProfile, 4: ContractProfileService}
     */
    private function seedHabitual36(): array
    {
        $user = $this->user($this->editor, $this->company);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana',
            'hours' => 36,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->store->id);
        $p36 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '36h',
            'weekly_hours' => 36,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
        $p40 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '40h',
            'weekly_hours' => 40,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
        $svc = app(ContractProfileService::class);
        $svc->assignToEmployee($user, $employee, $p36, ['valid_from' => '2026-01-01']);

        return [$user, $employee, $p36, $p40, $svc];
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
            'store_id' => $company->id === $this->company->id ? $this->store->id : null,
            'is_active' => true,
        ]);
    }
}

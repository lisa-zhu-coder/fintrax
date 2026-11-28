<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\CompanyRolePermission;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkforcePermissionBoundaryTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $otherCompany;

    private Store $store;

    private Store $otherStore;

    private Employee $employee;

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

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->otherCompany = Company::create(['name' => 'Empresa B']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda A', 'slug' => 'tienda-a']);
        $this->otherStore = Store::create(['company_id' => $this->otherCompany->id, 'name' => 'Tienda B', 'slug' => 'tienda-b']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Empleada A',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employee->stores()->attach($this->store->id);
    }

    public function test_generic_edit_does_not_grant_workforce_and_admin_keeps_full_access(): void
    {
        $employee = $this->user('employee', [
            'view' => true,
            'edit' => true,
            'create' => true,
            'delete' => false,
            'export' => false,
        ], $this->store->id);
        $manager = $this->user('manager', [
            'view' => true,
            'edit' => true,
            'delete' => true,
            'export' => true,
            'settings' => false,
        ], $this->store->id);
        $admin = $this->user('admin', []);

        session(['company_id' => $this->company->id]);

        $this->assertTrue($employee->hasPermission('hr.employees.view_own'));
        $this->assertFalse($employee->hasPermission('hr.workforce_schedules.view'));
        $this->assertFalse($employee->hasPermission('hr.workforce_schedules.edit'));
        $this->assertFalse($employee->hasPermission('hr.workforce_punches.correct'));
        $this->assertFalse($employee->hasPermission('hr.workforce_additional_hours.authorize'));
        $this->assertFalse($employee->hasPermission('hr.workforce_hour_bank.settle'));
        $this->assertFalse($employee->hasPermission('settings.workforce_time_control.edit'));

        $this->assertFalse($manager->hasPermission('hr.workforce_schedules.edit'));
        $this->assertFalse($manager->hasPermission('hr.workforce_validations.reconcile'));
        $this->assertFalse($manager->hasPermission('hr.workforce_reports.export'));
        $this->assertFalse($manager->hasPermission('settings.workforce_labor_policies.edit'));

        $this->assertTrue($admin->hasPermission('hr.workforce_schedules.edit'));
        $this->assertTrue($admin->hasPermission('hr.workforce_hour_bank.settle'));
        $this->assertTrue($admin->hasPermission('settings.workforce_time_control.edit'));
    }

    public function test_company_override_does_not_inherit_generic_edit_into_workforce(): void
    {
        $role = Role::create([
            'key' => 'manager_override',
            'name' => 'Encargada con ficha propia',
            'level' => 40,
            'permissions' => [
                'hr.workforce_schedules.view' => true,
                'hr.workforce_schedules.edit' => true,
            ],
        ]);
        CompanyRolePermission::create([
            'company_id' => $this->company->id,
            'role_id' => $role->id,
            'permissions' => ['view' => true, 'edit' => true],
        ]);
        $user = $this->userWithRole($role, $this->store->id);
        session(['company_id' => $this->company->id]);

        $this->assertFalse($user->hasPermission('hr.workforce_schedules.view'));
        $this->assertFalse($user->hasPermission('hr.workforce_schedules.edit'));
    }

    public function test_employee_and_generic_manager_cannot_open_or_change_schedules(): void
    {
        $employee = $this->user('employee', ['view' => true, 'edit' => true], $this->store->id);
        $manager = $this->user('manager', ['view' => true, 'edit' => true, 'delete' => true, 'export' => true], $this->store->id);

        foreach ([$employee, $manager] as $user) {
            $this->actingAs($user)->withSession(['company_id' => $this->company->id])
                ->get(route('workforce.schedules.index', ['store_id' => $this->store->id]))
                ->assertForbidden();

            $this->actingAs($user)->withSession(['company_id' => $this->company->id])
                ->post(route('workforce.schedules.shifts.store'), [])
                ->assertForbidden();

            $this->actingAs($user)->withSession(['company_id' => $this->company->id])
                ->post(route('workforce.hour-bank.pay', $this->employee), [])
                ->assertForbidden();

            $this->actingAs($user)->withSession(['company_id' => $this->company->id])
                ->post(route('workforce.validations.confirm'), [])
                ->assertForbidden();

            $this->actingAs($user)->withSession(['company_id' => $this->company->id])
                ->get(route('settings.workforce.time-control'))
                ->assertForbidden();
        }
    }

    public function test_explicit_schedule_view_cannot_publish_or_edit(): void
    {
        $manager = $this->user('manager_view', [
            'hr.workforce_schedules.view' => true,
        ], $this->store->id);

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id]))
            ->assertOk();

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.schedules.shifts.store'), [])
            ->assertForbidden();
    }

    public function test_admin_can_open_schedules_and_other_company_cannot_see_the_store(): void
    {
        $admin = $this->user('admin', []);
        $outsider = $this->user('admin', [], null, $this->otherCompany->id);

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id]))
            ->assertOk();

        $this->actingAs($outsider)->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id]))
            ->assertForbidden();
    }

    private function user(string $key, array $permissions, ?int $storeId = null, ?int $companyId = null): User
    {
        if ($key === 'admin') {
            $existing = Role::where('key', 'admin')->first();
            if ($existing) {
                return $this->userWithRole($existing, $storeId, $companyId);
            }
        }

        $role = Role::create([
            'key' => $key === 'admin' ? 'admin' : $key.'_'.Str::random(4),
            'name' => $key,
            'level' => $key === 'admin' ? 1 : 40,
            'permissions' => $permissions,
        ]);

        return $this->userWithRole($role, $storeId, $companyId);
    }

    private function userWithRole(Role $role, ?int $storeId = null, ?int $companyId = null): User
    {
        $user = User::create([
            'company_id' => $companyId ?? $this->company->id,
            'username' => 'u_'.Str::random(8),
            'name' => 'User',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
        if ($storeId) {
            $user->stores()->attach($storeId);
        }

        return $user;
    }
}

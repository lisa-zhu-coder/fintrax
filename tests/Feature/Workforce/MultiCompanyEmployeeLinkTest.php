<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceEmployeeContractAssignment;
use App\Models\WorkforcePunchEvent;
use App\Portal\LinkedAccountGuard;
use App\Services\Workforce\DeviceAuthService;
use App\Services\Workforce\PinService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

/**
 * Una cuenta puede tener una ficha en cada empresa (caso real: usuario 5 con fichas 21 y 28).
 */
class MultiCompanyEmployeeLinkTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $companyA;

    private Company $companyB;

    private Store $storeA;

    private Store $storeB;

    private User $user;

    private Employee $fileA;

    private Employee $fileB;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'workforce.offline_events_require_review' => true,
            'workforce.offline_pin.enabled' => false,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();

        $this->companyA = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        $this->storeA = Store::create(['company_id' => $this->companyA->id, 'name' => 'Centro A', 'slug' => 'a-'.Str::random(4)]);
        $this->storeB = Store::create(['company_id' => $this->companyB->id, 'name' => 'Centro B', 'slug' => 'b-'.Str::random(4)]);

        $role = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->user = User::create([
            'company_id' => $this->companyA->id,
            'username' => 'dos.empresas',
            'name' => 'Dos Empresas',
            'password' => Hash::make('clave-segura-1'),
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        foreach ([$this->companyA, $this->companyB] as $company) {
            DB::table('company_user')->insert([
                'user_id' => $this->user->id,
                'company_id' => $company->id,
                'role_id' => $role->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->fileA = $this->file($this->companyA, $this->storeA, 'Ficha A');
        $this->fileB = $this->file($this->companyB, $this->storeB, 'Ficha B');
    }

    public function test_account_lists_both_files_and_resolves_the_one_of_the_selected_company(): void
    {
        session()->forget('company_id');
        $this->assertEqualsCanonicalizing(
            [$this->fileA->id, $this->fileB->id],
            $this->user->employees()->pluck('employees.id')->all()
        );
        $this->assertNull($this->user->employeeForCompany());

        session(['company_id' => $this->companyA->id]);
        $this->assertSame($this->fileA->id, $this->user->employeeForCompany()?->id);
        $this->assertNull(Employee::find($this->fileB->id));

        session(['company_id' => $this->companyB->id]);
        $this->assertSame($this->fileB->id, $this->user->employeeForCompany()?->id);
        $this->assertNull(Employee::find($this->fileA->id));

        $this->assertSame($this->fileA->id, $this->user->employeeForCompany($this->companyA->id)?->id);
        $this->assertNull($this->user->employeeForCompany(999));
    }

    public function test_two_files_in_the_same_company_are_never_chosen_arbitrarily(): void
    {
        $this->file($this->companyA, $this->storeA, 'Ficha A duplicada');

        $this->assertNull($this->user->employeeForCompany($this->companyA->id));
        $this->assertSame($this->fileB->id, $this->user->employeeForCompany($this->companyB->id)?->id);
    }

    public function test_archived_file_is_not_resolved_as_the_current_one(): void
    {
        $this->fileA->delete();

        $this->assertNull($this->user->employeeForCompany($this->companyA->id));
        $this->assertSame($this->fileB->id, $this->user->employeeForCompany($this->companyB->id)?->id);
    }

    public function test_contracts_and_schedules_stay_in_the_company_of_each_file(): void
    {
        foreach ([[$this->companyA, $this->fileA], [$this->companyB, $this->fileB]] as [$company, $file]) {
            $profileId = DB::table('workforce_contract_profiles')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'company_id' => $company->id,
                'name' => 'Perfil '.$company->id,
                'weekly_hours' => 20,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('workforce_employee_contract_assignments')->insert([
                'uuid' => (string) Str::uuid(),
                'company_id' => $company->id,
                'employee_id' => $file->id,
                'contract_profile_id' => $profileId,
                'valid_from' => '2026-01-01',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('workforce_schedule_shifts')->insert([
                'uuid' => (string) Str::uuid(),
                'plan_version_id' => 1,
                'store_id' => $file->stores()->value('stores.id'),
                'employee_id' => $file->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ([[$this->companyA, $this->fileA, $this->storeA], [$this->companyB, $this->fileB, $this->storeB]] as [$company, $file, $store]) {
            session(['company_id' => $company->id]);
            $resolved = $this->user->employeeForCompany();
            $this->assertSame($file->id, $resolved?->id);
            $this->assertSame(
                [$file->id],
                WorkforceEmployeeContractAssignment::query()->pluck('employee_id')->map(fn ($id) => (int) $id)->all()
            );
            $this->assertSame(
                [(int) $store->id],
                DB::table('workforce_schedule_shifts')->where('employee_id', $resolved->id)->pluck('store_id')->map(fn ($id) => (int) $id)->all()
            );
        }
    }

    public function test_terminal_punches_go_to_the_file_of_the_device_company(): void
    {
        session(['company_id' => $this->companyA->id]);
        app(PinService::class)->assign($this->fileA, $this->storeA->id, '0042');
        session(['company_id' => $this->companyB->id]);
        app(PinService::class)->assign($this->fileB, $this->storeB->id, '0042');
        session()->forget('company_id');

        $tokenA = $this->deviceToken($this->storeA, 'uid-a');
        $tokenB = $this->deviceToken($this->storeB, 'uid-b');

        $this->withToken($tokenA)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0042',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();
        $this->withToken($tokenB)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0042',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $events = WorkforcePunchEvent::withoutGlobalScopes()->orderBy('id')->get(['company_id', 'store_id', 'employee_id']);
        $this->assertCount(2, $events);
        $this->assertSame(
            [$this->companyA->id, $this->storeA->id, $this->fileA->id],
            [(int) $events[0]->company_id, (int) $events[0]->store_id, (int) $events[0]->employee_id]
        );
        $this->assertSame(
            [$this->companyB->id, $this->storeB->id, $this->fileB->id],
            [(int) $events[1]->company_id, (int) $events[1]->store_id, (int) $events[1]->employee_id]
        );
    }

    public function test_archiving_one_company_file_keeps_a_portal_account_used_in_the_other(): void
    {
        $portalRole = Role::create(['key' => 'portal_employee', 'name' => 'Portal', 'level' => 10, 'permissions' => []]);
        $this->user->forceFill(['role_id' => $portalRole->id])->save();
        DB::table('company_user')->where('user_id', $this->user->id)->delete();

        $this->fileA->delete();
        $this->assertSame('kept', app(LinkedAccountGuard::class)->archive($this->fileA));
        $this->assertTrue((bool) $this->user->fresh()->is_active);

        $this->fileB->delete();
        $this->assertSame('deactivated', app(LinkedAccountGuard::class)->archive($this->fileB));
        $this->assertFalse((bool) $this->user->fresh()->is_active);
    }

    private function file(Company $company, Store $store, string $name): Employee
    {
        $employee = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'full_name' => $name,
            'position' => 'Staff',
            'hours' => 20,
            'start_date' => now()->subMonth()->toDateString(),
            'user_id' => $this->user->id,
        ]);
        $employee->stores()->attach($store->id);

        return $employee;
    }

    private function deviceToken(Store $store, string $uid): string
    {
        $created = app(DeviceAuthService::class)->createPendingDevice($store, 'iPad '.$uid, 'light');

        return app(DeviceAuthService::class)->activate($created['activation_code'], $uid)['token'];
    }
}

<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceTimeControlConfig;
use App\Support\SettingsNavigation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class TimeControlRulesSettingsTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Role $adminRole;

    private Role $validatorOnly;

    private Role $settingsEditor;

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

        $this->adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->validatorOnly = Role::create([
            'key' => 'validator',
            'name' => 'Validador',
            'level' => 10,
            'permissions' => [
                'hr.workforce_validations.view' => true,
                'hr.workforce_validations.propose' => true,
                'hr.workforce_validations.reconcile' => true,
            ],
        ]);
        $this->settingsEditor = Role::create([
            'key' => 'settings_tc',
            'name' => 'Ajustes TC',
            'level' => 20,
            'permissions' => [
                'settings.workforce_time_control.view' => true,
                'settings.workforce_time_control.edit' => true,
                'settings.workforce_absence_types.view' => true,
                'settings.workforce_absence_types.edit' => true,
                'hr.workforce_schedules.edit' => true,
                'settings.workforce_schedule_roles.manage' => true,
                'hr.workforce_devices.manage' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa Settings TC']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda S', 'slug' => 'ts']);
        Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Emp',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);

        WorkforceAbsenceType::create([
            'company_id' => null,
            'code' => 'vacation',
            'name' => 'Vacaciones',
            'legal_category' => 'vacation',
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    public function test_validator_cannot_open_time_control_settings(): void
    {
        $user = $this->makeUser($this->validatorOnly);
        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($user)
            ->get(route('settings.workforce.time-control'))
            ->assertForbidden();
    }

    public function test_settings_editor_can_publish_and_simulate(): void
    {
        $user = $this->makeUser($this->settingsEditor);

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($user)
            ->get(route('settings.workforce.time-control'))
            ->assertOk()
            ->assertSee('Control horario')
            ->assertSee('Simulador');

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($user)
            ->post(route('settings.workforce.time-control.update'), [
                'early_arrival' => 'planned',
                'late_arrival' => 'punched',
                'early_departure' => 'punched',
                'late_departure' => 'planned',
                'tolerance_early_arrival_minutes' => 5,
                'tolerance_late_arrival_minutes' => 5,
                'tolerance_early_departure_minutes' => 5,
                'tolerance_late_departure_minutes' => 5,
                'rounding_minutes' => 0,
                'change_notes' => 'Inicial',
            ])
            ->assertRedirect();

        $this->assertSame(1, WorkforceTimeControlConfig::query()->where('company_id', $this->company->id)->count());

        $sim = $this->withSession(['company_id' => $this->company->id])
            ->actingAs($user)
            ->get(route('settings.workforce.time-control', [
                'sim_planned_in' => '10:00',
                'sim_planned_out' => '16:00',
                'sim_punched_in' => '09:53',
                'sim_punched_out' => '16:12',
            ]));
        $sim->assertOk()->assertSee('10:00')->assertSee('16:00');
    }

    public function test_hr_tabs_order_and_multicompany_isolation(): void
    {
        $user = $this->makeUser($this->settingsEditor);
        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.time-control'))
            ->assertOk()
            ->assertSee('Horarios y fichajes')
            ->assertSee('Normativa y contratos')
            ->assertSee('Control horario')
            ->assertSee('Puestos de planificación')
            ->assertSee('Tablets')
            ->assertDontSee('Personal')
            ->assertDontSee('Comunicaciones');

        $tabs = SettingsNavigation::tabsFor('hr')->pluck('label')->all();
        $this->assertSame('Control horario', $tabs[0] ?? null);
        $this->assertContains('Puestos de planificación', $tabs);
        $this->assertContains('Tablets', $tabs);
        $this->assertContains('Tipos de ausencia', $tabs);

        $nav = SettingsNavigation::hrNavigation();
        $this->assertSame(['schedules', 'policy'], collect($nav['categories'])->pluck('key')->all());
        $this->assertSame('schedules', $nav['active_category']);

        $other = Company::create(['name' => 'Otra']);
        WorkforceTimeControlConfig::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $other->id,
            'store_id' => null,
            'version' => 1,
            'effective_from' => now(),
            'is_active' => true,
            'rules' => array_merge((new \App\Services\Workforce\TimeControlRulesService)->defaults(), [
                'change_marker' => 'OTRA-EMPRESA-NO-VISIBLE',
            ]),
            'created_by' => $user->id,
            'change_notes' => 'NOTA-OTRA-EMPRESA',
        ]);

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($user)
            ->get(route('settings.workforce.time-control'))
            ->assertOk()
            ->assertDontSee('NOTA-OTRA-EMPRESA');
    }

    public function test_legacy_devices_and_roles_routes_still_work_with_settings_tabs(): void
    {
        $user = $this->makeUser($this->adminRole);

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($user)
            ->get(route('workforce.admin.devices'))
            ->assertOk()
            ->assertSee('Tablets')
            ->assertSee('Control horario')
            ->assertSee('Horarios y fichajes');

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($user)
            ->get(route('workforce.schedule-roles.index'))
            ->assertOk()
            ->assertSee('Puestos de planificación')
            ->assertSee('Horarios y fichajes');
    }

    public function test_absence_types_settings_page(): void
    {
        $user = $this->makeUser($this->settingsEditor);
        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($user)
            ->get(route('settings.workforce.absence-types'))
            ->assertOk()
            ->assertSee('Vacaciones')
            ->assertSee('Tipos de ausencia');
    }

    private function makeUser(Role $role): User
    {
        $user = User::create([
            'company_id' => $this->company->id,
            'username' => 'u_'.Str::lower(Str::random(8)),
            'name' => 'User',
            'email' => Str::random(6).'@test.com',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $user->setRelation('role', $role);

        return $user;
    }
}

<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Support\SettingsNavigation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class HrSettingsNavigationTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Role $fullHr;

    private Role $onlyTimeControl;

    private Role $onlyJobPositions;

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
        $this->createAuxiliarySettingsSchema();

        Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);

        $this->fullHr = Role::create([
            'key' => 'full_hr',
            'name' => 'Full HR',
            'level' => 50,
            'permissions' => [
                'settings.workforce_time_control.view' => true,
                'settings.workforce_schedule_roles.manage' => true,
                'settings.workforce_devices.manage' => true,
                'hr.workforce_schedules.edit' => true,
                'hr.workforce_devices.manage' => true,
                'settings.workforce_labor_policies.view' => true,
                'settings.workforce_contract_profiles.view' => true,
                'settings.workforce_absence_types.view' => true,
                'settings.overtime.view' => true,
                'settings.job_positions.manage' => true,
                'settings.payroll_templates.manage' => true,
            ],
        ]);

        $this->onlyTimeControl = Role::create([
            'key' => 'only_tc',
            'name' => 'Solo control horario',
            'level' => 10,
            'permissions' => [
                'settings.workforce_time_control.view' => true,
            ],
        ]);

        $this->onlyJobPositions = Role::create([
            'key' => 'only_jobs',
            'name' => 'Solo puestos',
            'level' => 10,
            'permissions' => [
                'settings.job_positions.manage' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa Nav']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda Nav', 'slug' => 'tn']);
        Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Emp Nav',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
    }

    public function test_hr_categories_and_subtabs_structure(): void
    {
        $user = $this->makeUser($this->fullHr);
        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.time-control'))
            ->assertOk();

        $nav = SettingsNavigation::hrNavigation();
        $this->assertSame(
            ['schedules', 'policy', 'staff', 'comms'],
            collect($nav['categories'])->pluck('key')->all()
        );
        $this->assertSame(
            ['Horarios y fichajes', 'Normativa y contratos', 'Personal', 'Comunicaciones'],
            collect($nav['categories'])->pluck('label')->all()
        );
        $this->assertSame('schedules', $nav['active_category']);
        $this->assertSame(
            ['Control horario', 'Horario y día operativo', 'Puestos de planificación', 'Tablets'],
            collect($nav['subtabs'])->pluck('label')->all()
        );
    }

    public function test_active_category_and_subtab_follow_url_and_params(): void
    {
        $user = $this->makeUser($this->fullHr);

        $page = $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.labor-policies', [
                'section' => 'tolerances',
                'store_id' => $this->store->id,
            ]))
            ->assertOk()
            ->assertSee('Horarios y fichajes')
            ->assertSee('Normativa y contratos')
            ->assertSee('Personal')
            ->assertSee('Comunicaciones')
            ->assertSee('Políticas laborales')
            ->assertSee('Perfiles contractuales')
            ->assertSee('Tipos de ausencia')
            ->assertSee('Ajustes de horas extras')
            ->assertSee('id="lp-section-select"', false)
            ->assertSee('Entrada anticipada')
            ->assertDontSee('data-section-btn=');

        $html = $page->getContent();
        $this->assertMatchesRegularExpression(
            '/aria-selected="true"[^>]*>\s*Normativa y contratos/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/aria-selected="true"[^>]*>\s*Políticas laborales/',
            $html
        );
        $this->assertStringContainsString('value="tolerances"', $html);
        $this->assertStringContainsString('name="store_id"', $html);

        $nav = SettingsNavigation::hrNavigation();
        $this->assertSame('policy', $nav['active_category']);
        $this->assertTrue(collect($nav['subtabs'])->firstWhere('label', 'Políticas laborales')['active'] ?? false);
        $this->assertFalse(collect($nav['categories'])->firstWhere('key', 'schedules')['active'] ?? true);
    }

    public function test_permissions_hide_empty_categories_and_subtabs(): void
    {
        $tcUser = $this->makeUser($this->onlyTimeControl);
        $page = $this->actingAs($tcUser)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.time-control'))
            ->assertOk()
            ->assertSee('Horarios y fichajes')
            ->assertDontSee('Normativa y contratos')
            ->assertDontSee('Comunicaciones')
            ->assertDontSee('Puestos de planificación');

        $nav = SettingsNavigation::hrNavigation();
        $this->assertSame(['schedules'], collect($nav['categories'])->pluck('key')->all());
        $this->assertSame(
            ['Control horario', 'Horario y día operativo'],
            collect($nav['subtabs'])->pluck('label')->all()
        );

        // Varias subpestañas del mismo permiso: fila de apartados visible.
        $this->assertStringContainsString('aria-label="Apartados"', $page->getContent());

        $jobsUser = $this->makeUser($this->onlyJobPositions);
        $this->actingAs($jobsUser)->withSession(['company_id' => $this->company->id])
            ->get(route('job-positions-settings.index'))
            ->assertOk()
            ->assertSee('Personal')
            ->assertDontSee('Horarios y fichajes')
            ->assertDontSee('Normativa y contratos');

        $jobsNav = SettingsNavigation::hrNavigation();
        $this->assertSame(['staff'], collect($jobsNav['categories'])->pluck('key')->all());
        $this->assertSame('staff', $jobsNav['active_category']);
        $this->assertSame(['Puestos de empleado'], collect($jobsNav['subtabs'])->pluck('label')->all());
    }

    public function test_legacy_routes_activate_correct_category(): void
    {
        $user = $this->makeUser($this->fullHr);

        $devices = $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.admin.devices'))
            ->assertOk()
            ->assertSee('Horarios y fichajes')
            ->assertSee('Tablets');

        $this->assertMatchesRegularExpression(
            '/aria-selected="true"[^>]*>\s*Horarios y fichajes/',
            $devices->getContent()
        );

        $nav = SettingsNavigation::hrNavigation();
        $this->assertSame('schedules', $nav['active_category']);
        $this->assertTrue(collect($nav['subtabs'])->firstWhere('label', 'Tablets')['active'] ?? false);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedule-roles.index'))
            ->assertOk()
            ->assertSee('Puestos de planificación');

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('overtime-settings.index'))
            ->assertOk()
            ->assertSee('Normativa y contratos')
            ->assertSee('Ajustes de horas extras');

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('email-templates-settings.index'))
            ->assertOk()
            ->assertSee('Comunicaciones')
            ->assertSee('Plantillas de email RR. HH.');

        $comms = SettingsNavigation::hrNavigation();
        $this->assertSame('comms', $comms['active_category']);
        $this->assertSame(['Plantillas de email RR. HH.'], collect($comms['subtabs'])->pluck('label')->all());
    }

    public function test_category_href_points_to_first_allowed_subtab(): void
    {
        $user = $this->makeUser($this->fullHr);
        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.time-control'))
            ->assertOk();

        $nav = SettingsNavigation::hrNavigation();
        $byKey = collect($nav['categories'])->keyBy('key');

        $this->assertSame(route('settings.workforce.time-control'), $byKey['schedules']['href']);
        $this->assertSame(route('settings.workforce.labor-policies'), $byKey['policy']['href']);
        $this->assertSame(route('job-positions-settings.index'), $byKey['staff']['href']);
        $this->assertSame(route('email-templates-settings.index'), $byKey['comms']['href']);
    }

    public function test_responsive_nav_markup_and_theme_classes(): void
    {
        $user = $this->makeUser($this->fullHr);
        $html = $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.contract-profiles'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('overflow-x-auto', $html);
        $this->assertStringContainsString('bg-[#25AD9F]', $html);
        $this->assertStringContainsString('dark:bg-slate-800', $html);
        $this->assertStringContainsString('dark:text-teal-300', $html);
        $this->assertStringContainsString('aria-label="Categorías"', $html);
        $this->assertStringContainsString('aria-label="Apartados"', $html);
        $this->assertStringContainsString('Perfiles contractuales', $html);
    }

    public function test_nine_screens_remain_reachable(): void
    {
        $user = $this->makeUser($this->fullHr);
        $session = ['company_id' => $this->company->id];

        $routes = [
            'settings.workforce.time-control' => 'Control horario',
            'settings.workforce.store-operating-hours' => 'Horario y día operativo',
            'workforce.schedule-roles.index' => 'Puestos de planificación',
            'workforce.admin.devices' => 'Tablets',
            'settings.workforce.labor-policies' => 'Políticas laborales',
            'settings.workforce.contract-profiles' => 'Perfiles contractuales',
            'settings.workforce.absence-types' => 'Tipos de ausencia',
            'overtime-settings.index' => 'Ajustes de horas extras',
            'job-positions-settings.index' => 'Puestos de empleado',
            'email-templates-settings.index' => 'Plantillas de email RR. HH.',
        ];

        foreach ($routes as $name => $label) {
            $this->actingAs($user)->withSession($session)
                ->get(route($name))
                ->assertOk()
                ->assertSee($label);
        }
    }

    private function createAuxiliarySettingsSchema(): void
    {
        if (! Schema::hasTable('job_positions')) {
            Schema::create('job_positions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies');
                $table->string('name');
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        Schema::create('email_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('name');
            $table->string('subject');
            $table->text('body');
            $table->string('type')->default('payroll');
            $table->timestamps();
        });

        Schema::create('overtime_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('overtime_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees');
            $table->foreignId('overtime_type_id')->constrained('overtime_types');
            $table->decimal('price_per_hour', 8, 2)->default(0);
            $table->timestamps();
        });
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

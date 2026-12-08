<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceScheduleRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class ScheduleRolesSettingsTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $otherCompany;

    private Store $storeA;

    private Store $storeB;

    private Role $adminRole;

    private Role $viewerRole;

    private User $admin;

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
        $this->viewerRole = Role::create([
            'key' => 'viewer',
            'name' => 'Viewer',
            'level' => 5,
            'permissions' => ['hr.workforce_schedules.view' => true],
        ]);

        $this->company = Company::create(['name' => 'Empresa Roles']);
        $this->otherCompany = Company::create(['name' => 'Otra']);
        $this->storeA = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda A', 'slug' => 'ra']);
        $this->storeB = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda B', 'slug' => 'rb']);
        Store::create(['company_id' => $this->otherCompany->id, 'name' => 'Ajena', 'slug' => 'rx']);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'roles_admin',
            'name' => 'Admin Roles',
            'email' => 'roles@test.com',
            'password' => Hash::make('password'),
            'role_id' => $this->adminRole->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->admin->setRelation('role', $this->adminRole);
    }

    public function test_index_renders_compact_table_and_settings_tabs(): void
    {
        WorkforceScheduleRole::create([
            'company_id' => $this->company->id,
            'name' => 'Cocina',
            'color' => '#25AD9F',
            'default_break_minutes' => 30,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($this->admin)
            ->get(route('workforce.schedule-roles.index'))
            ->assertOk()
            ->assertSee('Puestos de planificación')
            ->assertSee('Cocina')
            ->assertSee('Añadir puesto')
            ->assertSee('Descanso')
            ->assertSee('#25AD9F', false)
            ->assertSee('data-color="#0EA5E9"', false)
            ->assertSee('data-color="#8B5CF6"', false)
            ->assertSee('data-color="#F97316"', false)
            ->assertSee('aria-pressed="true"', false);
    }

    public function test_invalid_color_is_rejected_and_does_not_create_the_role(): void
    {
        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($this->admin)
            ->from(route('workforce.schedule-roles.index'))
            ->post(route('workforce.schedule-roles.store'), [
                'name' => 'Color Invalido',
                'color' => 'verde',
            ])
            ->assertRedirect(route('workforce.schedule-roles.index'))
            ->assertSessionHasErrors('color');

        $this->assertNull(WorkforceScheduleRole::query()->where('name', 'Color Invalido')->first());
    }

    public function test_create_edit_break_color_and_stores(): void
    {
        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($this->admin)
            ->post(route('workforce.schedule-roles.store'), [
                'name' => 'Barra',
                'color' => '#f97316',
                'default_break_minutes' => 15,
                'store_ids' => [$this->storeA->id],
            ])
            ->assertRedirect(route('workforce.schedule-roles.index'));

        $role = WorkforceScheduleRole::query()->where('name', 'Barra')->first();
        $this->assertNotNull($role);
        $this->assertSame('#F97316', $role->color);
        $this->assertSame(15, (int) $role->default_break_minutes);
        $this->assertEqualsCanonicalizing([$this->storeA->id], $role->stores()->pluck('stores.id')->all());

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($this->admin)
            ->put(route('workforce.schedule-roles.update', $role), [
                'name' => 'Barra VIP',
                'color' => '#224D5F',
                'default_break_minutes' => 20,
                'store_ids' => [$this->storeA->id, $this->storeB->id],
            ])
            ->assertRedirect();

        $role->refresh();
        $this->assertSame('Barra VIP', $role->name);
        $this->assertSame('#224D5F', $role->color);
        $this->assertSame(20, (int) $role->default_break_minutes);
        $this->assertCount(2, $role->stores);
    }

    public function test_archive_soft_deletes_without_removing_color_history_row(): void
    {
        $role = WorkforceScheduleRole::create([
            'company_id' => $this->company->id,
            'name' => 'Temporal',
            'color' => '#64748B',
            'default_break_minutes' => 0,
            'is_active' => true,
        ]);

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($this->admin)
            ->delete(route('workforce.schedule-roles.destroy', $role), ['confirmed' => 1])
            ->assertRedirect();

        $this->assertSoftDeleted('workforce_schedule_roles', ['id' => $role->id]);
        $this->assertSame('#64748B', WorkforceScheduleRole::withTrashed()->find($role->id)->color);
    }

    public function test_viewer_without_edit_permission_forbidden(): void
    {
        $viewer = User::create([
            'company_id' => $this->company->id,
            'username' => 'roles_viewer',
            'name' => 'Viewer',
            'email' => 'v@test.com',
            'password' => Hash::make('password'),
            'role_id' => $this->viewerRole->id,
            'is_active' => true,
        ]);
        $viewer->setRelation('role', $this->viewerRole);

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($viewer)
            ->get(route('workforce.schedule-roles.index'))
            ->assertForbidden();
    }

    public function test_company_isolation_hides_other_company_roles(): void
    {
        WorkforceScheduleRole::create([
            'company_id' => $this->otherCompany->id,
            'name' => 'SecretoOtraEmpresa',
            'color' => '#000000',
            'default_break_minutes' => 0,
            'is_active' => true,
        ]);

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($this->admin)
            ->get(route('workforce.schedule-roles.index'))
            ->assertOk()
            ->assertDontSee('SecretoOtraEmpresa');
    }

    public function test_existing_colors_are_not_rewritten_on_index(): void
    {
        $role = WorkforceScheduleRole::create([
            'company_id' => $this->company->id,
            'name' => 'Legacy',
            'color' => '#ABCDEF',
            'default_break_minutes' => 0,
            'is_active' => true,
        ]);

        $this->withSession(['company_id' => $this->company->id])
            ->actingAs($this->admin)
            ->get(route('workforce.schedule-roles.index'))
            ->assertOk();

        $this->assertSame('#ABCDEF', $role->fresh()->color);
    }
}

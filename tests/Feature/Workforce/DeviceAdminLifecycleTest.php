<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceDevice;
use App\Services\Workforce\DeviceAuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class DeviceAdminLifecycleTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private User $admin;

    private DeviceAuthService $devices;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();

        $role = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->company = Company::create(['name' => 'Empresa Devices']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Tienda',
            'slug' => 'tienda-1',
        ]);
        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin-devices',
            'name' => 'Admin',
            'email' => 'devices@test.com',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $this->devices = app(DeviceAuthService::class);
    }

    public function test_index_shows_pending_active_and_revoked_in_one_list(): void
    {
        $this->devices->createPendingDevice($this->store, 'Pendiente X', 'system', $this->admin->id);
        $activeBundle = $this->devices->createPendingDevice($this->store, 'Activo X', 'system', $this->admin->id);
        $this->devices->activate($activeBundle['activation_code'], 'uid');
        $revokedBundle = $this->devices->createPendingDevice($this->store, 'Revocado X', 'system', $this->admin->id);
        $this->devices->revoke($revokedBundle['device'], $this->admin->id);

        $this->actingAs($this->admin)
            ->get(route('workforce.admin.devices'))
            ->assertOk()
            ->assertSee('Pendiente X')
            ->assertSee('Activo X')
            ->assertSee('Revocado X')
            ->assertSee('Eliminar')
            ->assertDontSee('Ver revocados')
            ->assertDontSee('Limpiar revocados');
    }

    public function test_delete_only_revoked_and_then_hidden(): void
    {
        $pending = $this->devices->createPendingDevice($this->store, 'Pendiente', 'system', $this->admin->id)['device'];
        $activeBundle = $this->devices->createPendingDevice($this->store, 'Activo', 'system', $this->admin->id);
        $activated = $this->devices->activate($activeBundle['activation_code'], 'uid')['device'];
        $revoked = $this->devices->createPendingDevice($this->store, 'Revocado', 'system', $this->admin->id)['device'];
        $this->devices->revoke($revoked, $this->admin->id);

        $this->actingAs($this->admin)
            ->delete(route('workforce.admin.devices.destroy', $revoked->id))
            ->assertRedirect(route('workforce.admin.devices'));

        $this->assertSoftDeleted('workforce_devices', ['id' => $revoked->id]);

        $this->actingAs($this->admin)
            ->get(route('workforce.admin.devices'))
            ->assertOk()
            ->assertDontSee('Revocado')
            ->assertSee('Pendiente')
            ->assertSee('Activo');

        try {
            $this->devices->removeFromList($pending->fresh(), $this->admin->id);
            $this->fail('Pending no debería eliminarse sin revocar.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        try {
            $this->devices->removeFromList($activated->fresh(), $this->admin->id);
            $this->fail('Activo no debería eliminarse sin revocar.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_revoke_then_delete_flow_via_http(): void
    {
        $created = $this->devices->createPendingDevice($this->store, 'Para borrar', 'system', $this->admin->id);
        $device = $created['device'];

        $this->actingAs($this->admin)
            ->post(route('workforce.admin.devices.revoke', $device->id))
            ->assertRedirect(route('workforce.admin.devices'));

        $this->assertSame('revoked', $device->fresh()->status);

        $this->actingAs($this->admin)
            ->delete(route('workforce.admin.devices.destroy', $device->id))
            ->assertRedirect(route('workforce.admin.devices'));

        $this->assertNull(WorkforceDevice::query()->find($device->id));
        $this->assertNotNull(WorkforceDevice::withTrashed()->find($device->id));
    }

    public function test_can_reveal_same_activation_code_for_pending_device(): void
    {
        $created = $this->devices->createPendingDevice($this->store, 'Pendiente código', 'system', $this->admin->id);
        $original = $created['activation_code'];

        $revealed = $this->devices->revealActivationCode($created['device']->fresh(), $this->admin->id);
        $this->assertFalse($revealed['regenerated']);
        $this->assertSame($original, $revealed['activation_code']);

        $this->actingAs($this->admin)
            ->post(route('workforce.admin.devices.reveal-code', $created['device']->id))
            ->assertRedirect(route('workforce.admin.devices'))
            ->assertSessionHas('activation_code', $original)
            ->assertSessionHas('activation_device', 'Pendiente código');
    }

    public function test_reveal_regenerates_when_expired(): void
    {
        $created = $this->devices->createPendingDevice($this->store, 'Caducado', 'system', $this->admin->id);
        $device = $created['device'];
        $device->activation_expires_at = now()->subMinute();
        $device->save();

        $revealed = $this->devices->revealActivationCode($device->fresh(), $this->admin->id);
        $this->assertTrue($revealed['regenerated']);
        $this->assertNotSame($created['activation_code'], $revealed['activation_code']);
        $this->assertTrue($device->fresh()->activation_expires_at->isFuture());
    }
}

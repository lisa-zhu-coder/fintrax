<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceDevice;
use App\Models\WorkforcePunchEvent;
use App\Services\Workforce\DeviceAuthService;
use App\Services\Workforce\PinService;
use App\Workforce\PunchSyncStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkforceFoundationTest extends TestCase
{
    use CreatesWorkforceSchema;

    private string $token;

    private WorkforceDevice $device;

    private Employee $employee;

    private Company $company;

    private Store $store;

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

        $this->company = Company::create(['name' => 'Empresa Demo']);
        session(['company_id' => $this->company->id]);

        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Tienda Centro',
            'slug' => 'tienda-centro',
        ]);

        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Prueba',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employee->stores()->attach($this->store->id);

        $created = app(DeviceAuthService::class)->createPendingDevice($this->store, 'iPad Caja', 'dark');
        $activated = app(DeviceAuthService::class)->activate($created['activation_code'], 'ipad-test-1');
        $this->device = $activated['device'];
        $this->token = $activated['token'];

        app(PinService::class)->assign($this->employee, $this->store->id, '0123');
    }

    public function test_bootstrap_requires_device_token(): void
    {
        $this->getJson('/api/workforce/terminal/bootstrap')
            ->assertStatus(401)
            ->assertJsonPath('code', 'device_unauthorized')
            ->assertHeaderMissing('WWW-Authenticate');
    }

    public function test_device_header_authorizes_bootstrap_sync_and_punches_without_bearer(): void
    {
        $this->withHeader('X-Workforce-Device-Token', $this->token)
            ->getJson('/api/workforce/terminal/bootstrap')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->withHeader('X-Workforce-Device-Token', $this->token)
            ->postJson('/api/workforce/punches', [
                'intent' => 'arrival',
                'pin' => '0123',
                'idempotency_key' => (string) Str::uuid(),
            ])->assertOk()
            ->assertJsonPath('type', 'clock_in');

        $this->withHeader('X-Workforce-Device-Token', $this->token)
            ->postJson('/api/workforce/sync', [
                'events' => [[
                    'uuid' => (string) Str::uuid(),
                    'idempotency_key' => (string) Str::uuid(),
                    'employee_id' => $this->employee->id,
                    'type' => 'clock_out',
                    'origin_recorded_at' => now()->subMinute()->toIso8601String(),
                    'device_sequence' => 2,
                    'trusted_server_anchor_at' => now()->subMinutes(5)->toIso8601String(),
                ]],
            ])->assertOk()
            ->assertJsonMissing(['code' => 'device_unauthorized']);

        $this->withHeader('X-Workforce-Device-Token', 'token-invalido')
            ->getJson('/api/workforce/terminal/bootstrap')
            ->assertStatus(401)
            ->assertJsonPath('code', 'device_unauthorized')
            ->assertHeaderMissing('WWW-Authenticate');

        $this->withToken($this->token)
            ->getJson('/api/workforce/terminal/bootstrap')
            ->assertOk();

        app(DeviceAuthService::class)->revoke($this->device);

        $this->withHeader('X-Workforce-Device-Token', $this->token)
            ->getJson('/api/workforce/terminal/bootstrap')
            ->assertStatus(401)
            ->assertJsonPath('code', 'device_unauthorized');

        $this->withHeader('X-Workforce-Device-Token', $this->token)
            ->postJson('/api/workforce/sync', [
                'events' => [[
                    'uuid' => (string) Str::uuid(),
                    'idempotency_key' => (string) Str::uuid(),
                    'employee_id' => $this->employee->id,
                    'type' => 'clock_in',
                    'origin_recorded_at' => now()->toIso8601String(),
                    'device_sequence' => 3,
                ]],
            ])->assertStatus(401)
            ->assertJsonPath('code', 'device_unauthorized');
    }

    public function test_online_clock_in_with_leading_zero_pin(): void
    {
        $response = $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0123',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('type', 'clock_in')
            ->assertJsonPath('sync_status', PunchSyncStatus::ACCEPTED);

        $this->assertDatabaseHas('workforce_punch_events', [
            'employee_id' => $this->employee->id,
            'type' => 'clock_in',
            'source' => 'online',
        ]);
    }

    public function test_duplicate_clock_in_rejected(): void
    {
        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0123',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0123',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422)
            ->assertJsonPath('code', 'duplicate_clock_in');
    }

    public function test_departure_requires_choice_then_break_and_return(): void
    {
        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0123',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure',
            'pin' => '0123',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409)
            ->assertJsonPath('requires_choice', true);

        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure_break',
            'pin' => '0123',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('type', 'break_start');

        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0123',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('type', 'break_end');
    }

    public function test_offline_sync_batch_and_idempotency(): void
    {
        $uuid = (string) Str::uuid();
        $key = (string) Str::uuid();

        $payload = [
            'events' => [[
                'uuid' => $uuid,
                'idempotency_key' => $key,
                'employee_id' => $this->employee->id,
                'type' => 'clock_in',
                'origin_recorded_at' => now()->subMinute()->toIso8601String(),
                'origin_timezone' => 'Europe/Madrid',
                'device_sequence' => 1,
                'trusted_server_anchor_at' => now()->subMinutes(5)->toIso8601String(),
            ]],
        ];

        $this->withToken($this->token)->postJson('/api/workforce/sync', $payload)
            ->assertOk()
            ->assertJsonPath('results.0.ok', true)
            ->assertJsonPath('results.0.sync_status', PunchSyncStatus::PENDING_REVIEW);

        $this->withToken($this->token)->postJson('/api/workforce/sync', $payload)
            ->assertOk()
            ->assertJsonPath('results.0.duplicated', true);

        $this->assertSame(1, WorkforcePunchEvent::withoutGlobalScopes()->where('uuid', $uuid)->count());
    }

    public function test_revoked_device_cannot_sync(): void
    {
        app(DeviceAuthService::class)->revoke($this->device);

        $this->withToken($this->token)->postJson('/api/workforce/sync', [
            'events' => [[
                'uuid' => (string) Str::uuid(),
                'idempotency_key' => (string) Str::uuid(),
                'employee_id' => $this->employee->id,
                'type' => 'clock_in',
                'origin_recorded_at' => now()->toIso8601String(),
                'device_sequence' => 1,
            ]],
        ])->assertStatus(401);
    }

    public function test_revoked_device_cannot_bootstrap(): void
    {
        $this->withToken($this->token)
            ->getJson('/api/workforce/terminal/bootstrap')
            ->assertOk();

        app(DeviceAuthService::class)->revoke($this->device);

        $this->withToken($this->token)
            ->getJson('/api/workforce/terminal/bootstrap')
            ->assertStatus(401)
            ->assertJsonPath('code', 'device_unauthorized');
    }

    public function test_wrong_pin_does_not_reveal_employee(): void
    {
        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '9999',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422)
            ->assertJsonPath('message', 'PIN incorrecto.')
            ->assertJsonMissingPath('employee_id');
    }

    public function test_company_isolation_on_events(): void
    {
        $other = Company::create(['name' => 'Otra']);
        session(['company_id' => $other->id]);

        $this->assertSame(
            0,
            WorkforcePunchEvent::count(),
            'Global scope debe ocultar eventos de otra empresa'
        );

        session(['company_id' => $this->company->id]);
        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0123',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        session(['company_id' => $other->id]);
        $this->assertSame(0, WorkforcePunchEvent::count());
        $this->assertSame(1, WorkforcePunchEvent::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_offline_credential_planner_is_disabled(): void
    {
        $planner = app(\App\Services\Workforce\OfflineCredentialPlanner::class);
        $this->assertFalse($planner->isEnabled());
        $this->expectException(\RuntimeException::class);
        $planner->buildBundleForDevice($this->device->id);
    }
}

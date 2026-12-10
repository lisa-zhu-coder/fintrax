<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceDevice;
use App\Services\Workforce\DeviceAuthService;
use App\Services\Workforce\PinService;
use App\Workforce\PunchSyncStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkforceTerminalFlowTest extends TestCase
{
    use CreatesWorkforceSchema;

    private string $token;

    private WorkforceDevice $device;

    private Employee $employee;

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

        $company = Company::create(['name' => 'Empresa Terminal']);
        session(['company_id' => $company->id]);
        $store = Store::create(['company_id' => $company->id, 'name' => 'Centro', 'slug' => 'centro-'.Str::random(4)]);
        $this->employee = Employee::create([
            'company_id' => $company->id,
            'full_name' => 'Pedro Terminal',
            'position' => 'Staff',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employee->stores()->attach($store->id);

        $created = app(DeviceAuthService::class)->createPendingDevice($store, 'iPad Test', 'light');
        $activated = app(DeviceAuthService::class)->activate($created['activation_code'], 'uid-1');
        $this->device = $activated['device'];
        $this->token = $activated['token'];
        app(PinService::class)->assign($this->employee, $store->id, '0042');
    }

    public function test_terminal_page_loads(): void
    {
        $this->get('/workforce/terminal')
            ->assertOk()
            ->assertSee('Fintrax Terminal', false)
            ->assertSee('workforce/apple-touch-icon.png', false);

        $manifest = json_decode(file_get_contents(public_path('workforce/manifest.webmanifest')), true);
        $this->assertSame('Fintrax Terminal', $manifest['name']);
        $this->assertSame('Fintrax Terminal', $manifest['short_name']);
        $this->assertSame('/workforce/terminal', $manifest['start_url']);
        $this->assertSame('/workforce/', $manifest['scope']);
        $this->assertSame('/workforce/icons/icon-192.png', $manifest['icons'][0]['src']);
        $this->assertSame('/workforce/icons/icon-512.png', $manifest['icons'][1]['src']);
        $this->assertNotSame('/apple-touch-icon.png', $manifest['icons'][0]['src']);
    }

    public function test_bootstrap_exposes_offline_flags_disabled(): void
    {
        $this->withToken($this->token)
            ->getJson('/api/workforce/terminal/bootstrap')
            ->assertOk()
            ->assertJsonPath('offline_pin_enabled', false)
            ->assertJsonPath('offline_events_require_review', true)
            ->assertJsonPath('store.name', 'Centro');
    }

    public function test_departure_choice_token_flow(): void
    {
        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival',
            'pin' => '0042',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $choice = $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure',
            'pin' => '0042',
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $choice->assertStatus(409)
            ->assertJsonPath('requires_choice', true)
            ->assertJsonStructure(['choice_token']);

        $token = $choice->json('choice_token');

        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure_break',
            'choice_token' => $token,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('type', 'break_start');

        // Token de un solo uso
        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure_end',
            'choice_token' => $token,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422)->assertJsonPath('code', 'choice_token_invalid');
    }

    public function test_full_shift_online_with_break_and_end(): void
    {
        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival', 'pin' => '0042', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $choice = $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure', 'pin' => '0042', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $tok = $choice->json('choice_token');

        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure_break', 'choice_token' => $tok, 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'arrival', 'pin' => '0042', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('type', 'break_end');

        $choice2 = $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure', 'pin' => '0042', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $this->withToken($this->token)->postJson('/api/workforce/punches', [
            'intent' => 'departure_end',
            'choice_token' => $choice2->json('choice_token'),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('type', 'clock_out')
            ->assertJsonPath('sync_status', PunchSyncStatus::ACCEPTED);
    }

    public function test_pwa_assets_exist_on_disk(): void
    {
        foreach ([
            'workforce/manifest.webmanifest',
            'workforce/js/db.js',
            'workforce/js/sync.js',
            'workforce/js/terminal-app.js',
            'workforce/css/terminal.css',
            'workforce/sw.js',
            'workforce/icons/icon-192.svg',
            'workforce/icons/fintrax-logo.svg',
        ] as $rel) {
            $this->assertFileExists(public_path($rel), $rel);
        }
    }

    public function test_terminal_keeps_authorization_free_for_perimeter_auth(): void
    {
        $sync = file_get_contents(public_path('workforce/js/sync.js'));
        $app = file_get_contents(public_path('workforce/js/terminal-app.js'));
        $worker = file_get_contents(public_path('workforce/sw.js'));

        $this->assertStringContainsString("'X-Workforce-Device-Token'", $sync);
        $this->assertStringNotContainsString('Bearer', $sync);
        $this->assertDoesNotMatchRegularExpression('/Authorization\s*:/', $sync);
        $this->assertStringNotContainsString('token=', $sync);
        $this->assertStringContainsString("data.code === 'device_unauthorized'", $sync);
        $this->assertStringContainsString("code: 'auth_blocked'", $sync);
        $this->assertStringContainsString('El terminal sigue activado.', $app);
        $this->assertStringNotContainsString('Bearer', $app);
        $this->assertStringContainsString("const CACHE = CACHE_PREFIX + 'v11';", $worker);
    }

    public function test_offline_pin_flag_remains_disabled(): void
    {
        $this->assertFalse((bool) config('workforce.offline_pin.enabled'));
    }
}

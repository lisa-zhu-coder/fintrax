<?php

namespace Tests\Feature\Workforce;

use App\Mail\PinRegeneratedMail;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceEmployeePin;
use App\Services\Workforce\DeviceAuthService;
use App\Services\Workforce\PinCrypto;
use App\Services\Workforce\PinService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class PinSecurityTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'mail.default' => 'array',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();
        $this->company = Company::create(['name' => 'Empresa PIN']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Centro',
            'slug' => 'centro-pin',
        ]);
        $this->employee = $this->makeEmployee('Ana PIN');
        $this->employee->stores()->attach($this->store->id);
    }

    public function test_pin_keeps_leading_zeros_and_is_the_same_in_every_store(): void
    {
        $other = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Norte',
            'slug' => 'norte-pin',
        ]);
        $this->employee->stores()->attach($other->id);

        app(PinService::class)->assign($this->employee, $this->store->id, '0070');

        $rows = WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $this->employee->id)->get();
        $this->assertCount(2, $rows);
        $this->assertSame($rows[0]->pin_hash, $rows[1]->pin_hash);
        $this->assertSame($rows[0]->pin_lookup, $rows[1]->pin_lookup);
        $this->assertNotNull($rows[0]->pin_encrypted);
        $this->assertSame('0070', app(PinService::class)->reveal($this->employee));
        $this->assertTrue(Hash::check('0070', $rows[0]->pin_hash));
    }

    public function test_same_store_rejects_a_duplicate_and_separate_stores_allow_it(): void
    {
        $second = $this->makeEmployee('Bea PIN');
        $second->stores()->attach($this->store->id);
        app(PinService::class)->assign($this->employee, $this->store->id, '1111');

        try {
            app(PinService::class)->assign($second, $this->store->id, '1111');
            $this->fail('El PIN duplicado tendría que rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }

        $elsewhere = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Sur',
            'slug' => 'sur-pin',
        ]);
        $third = $this->makeEmployee('Celia PIN');
        $third->stores()->attach($elsewhere->id);
        app(PinService::class)->assign($third, $elsewhere->id, '1111');
        $this->assertSame('1111', app(PinService::class)->reveal($third));
    }

    public function test_store_collision_keeps_the_previous_assignment_until_confirmation(): void
    {
        Mail::fake();
        $other = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Este',
            'slug' => 'este-pin',
        ]);
        $second = $this->makeEmployee('Dario PIN');
        $second->stores()->attach($other->id);
        app(PinService::class)->assign($this->employee, $this->store->id, '2222');
        app(PinService::class)->assign($second, $other->id, '2222');

        try {
            app(PinService::class)->syncAssignments($second, [$other->id, $this->store->id], false, null);
            $this->fail('La colisión tendría que pedir confirmación.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin_regeneration', $e->errors());
            $this->assertStringNotContainsString('Ana', $e->errors()['pin_regeneration'][0]);
        }

        $this->assertSame([$other->id], $second->stores()->pluck('stores.id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('2222', app(PinService::class)->reveal($second));

        app(PinService::class)->syncAssignments($second, [$other->id, $this->store->id], true, null);
        $second->unsetRelation('stores');
        $this->assertEqualsCanonicalizing(
            [$other->id, $this->store->id],
            $second->stores()->pluck('stores.id')->map(fn ($id) => (int) $id)->all()
        );
        $fresh = app(PinService::class)->reveal($second);
        $this->assertNotSame('2222', $fresh);
        $this->assertSame($fresh, app(PinCrypto::class)->decrypt(
            (string) WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $second->id)->where('store_id', $this->store->id)->value('pin_encrypted'),
            1
        ));
        Mail::assertNothingSent();
    }

    public function test_legacy_pin_still_clocks_in_and_is_not_copied_without_confirmation(): void
    {
        WorkforceEmployeePin::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'store_id' => $this->store->id,
            'pin_hash' => Hash::make('0123'),
            'is_active' => true,
        ]);
        $device = $this->device();
        $verified = app(PinService::class)->verifyForDevice($device, '0123');
        $this->assertTrue($verified['ok']);
        $this->assertSame('legacy', app(PinService::class)->status($this->employee));

        $other = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Oeste',
            'slug' => 'oeste-pin',
        ]);
        $before = WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $this->employee->id)->first()->pin_hash;

        try {
            app(PinService::class)->syncAssignments($this->employee, [$this->store->id, $other->id], false, null);
            $this->fail('Un PIN heredado no se copia solo.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin_regeneration', $e->errors());
        }

        $this->assertSame([$this->store->id], $this->employee->stores()->pluck('stores.id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($before, WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $this->employee->id)->value('pin_hash'));

        $punchId = DB::table('workforce_punch_events')->insertGetId([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'type' => 'clock_in',
            'idempotency_key' => 'punch-legacy',
            'origin_recorded_at' => now(),
            'server_received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(PinService::class)->syncAssignments($this->employee, [$this->store->id, $other->id], true, null);
        $this->assertFalse(app(PinService::class)->verifyForDevice($device, '0123')['ok']);
        $this->assertSame('clock_in', DB::table('workforce_punch_events')->where('id', $punchId)->value('type'));
        $this->assertSame(2, WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $this->employee->id)->where('is_active', true)->count());
    }

    public function test_missing_or_wrong_keys_block_generation_and_keep_bcrypt(): void
    {
        app(PinService::class)->assign($this->employee, $this->store->id, '3333');
        $hash = WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $this->employee->id)->value('pin_hash');

        config(['workforce.pin_crypto.cipher_key' => null]);
        try {
            app(PinService::class)->regenerate($this->employee, null);
            $this->fail('Sin clave no se genera un PIN.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }
        $this->assertSame($hash, WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $this->employee->id)->value('pin_hash'));
        $this->assertTrue(app(PinService::class)->verifyForDevice($this->device(), '3333')['ok']);

        $this->configurePinKeys();
        config(['workforce.pin_crypto.cipher_key' => 'base64:'.base64_encode(str_repeat('c', 32))]);
        $this->assertSame('unavailable', app(PinService::class)->status($this->employee));
        $this->assertTrue(app(PinService::class)->verifyForDevice($this->device(), '3333')['ok']);
    }

    public function test_previous_key_decrypts_until_rekey(): void
    {
        app(PinService::class)->assign($this->employee, $this->store->id, '4444');
        config([
            'workforce.pin_crypto.version' => 2,
            'workforce.pin_crypto.cipher_key' => 'base64:'.base64_encode(str_repeat('c', 32)),
            'workforce.pin_crypto.lookup_key' => 'base64:'.base64_encode(str_repeat('d', 32)),
            'workforce.pin_crypto.previous_version' => 1,
            'workforce.pin_crypto.previous_cipher_key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'workforce.pin_crypto.previous_lookup_key' => 'base64:'.base64_encode(str_repeat('b', 32)),
        ]);

        $this->assertSame('4444', app(PinService::class)->reveal($this->employee));
        $result = app(PinService::class)->rekeyStoredPins();
        $this->assertSame(1, $result['updated']);
        config([
            'workforce.pin_crypto.previous_version' => null,
            'workforce.pin_crypto.previous_cipher_key' => null,
            'workforce.pin_crypto.previous_lookup_key' => null,
        ]);
        $this->assertSame('4444', app(PinService::class)->reveal($this->employee));
        $this->assertSame(2, (int) WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $this->employee->id)->value('pin_key_version'));
    }

    public function test_portal_reveal_requires_the_account_password_and_hides_the_pin_in_html(): void
    {
        $user = User::create([
            'company_id' => $this->company->id,
            'username' => 'ana.pin',
            'name' => 'Ana PIN',
            'email' => 'ana.pin@example.test',
            'password' => 'Clave-portal-30',
            'is_active' => true,
        ]);
        $this->employee->update(['user_id' => $user->id]);
        app(PinService::class)->assign($this->employee, $this->store->id, '0123');

        $this->actingAs($user)->get(route('portal.perfil.seguridad'))
            ->assertOk()
            ->assertSee('Mi PIN de fichaje')
            ->assertSee('••••')
            ->assertSee('Verificar identidad')
            ->assertSee('Mostrar PIN')
            ->assertSee('visibilitychange')
            ->assertSee('pagehide')
            ->assertSee('15000')
            ->assertDontSee('0123');

        $this->actingAs($user)->postJson(route('portal.pin.reveal'), [
            'current_password' => 'clave-erronea',
        ])->assertStatus(422)->assertJsonMissing(['pin' => '0123']);

        $this->actingAs($user)->postJson(route('portal.pin.reveal'), [
            'current_password' => 'Clave-portal-30',
        ])->assertOk()
            ->assertJsonPath('pin', '0123')
            ->assertHeader('Cache-Control', 'no-store, private');

        $stranger = User::create([
            'company_id' => $this->company->id,
            'username' => 'otra.pin',
            'name' => 'Otra',
            'email' => 'otra.pin@example.test',
            'password' => 'Clave-portal-30',
            'is_active' => true,
        ]);
        $other = $this->makeEmployee('Otra PIN');
        $other->update(['user_id' => $stranger->id]);
        $other->stores()->attach($this->store->id);
        $this->flushSession();
        $this->actingAs($stranger)->postJson(route('portal.pin.reveal'), [
            'current_password' => 'Clave-portal-30',
        ])->assertStatus(422)->assertJsonMissing(['pin' => '0123']);
    }

    public function test_regeneration_invalidates_the_previous_pin_and_omits_it_from_mail_and_logs(): void
    {
        Mail::fake();
        $user = User::create([
            'company_id' => $this->company->id,
            'username' => 'ana.pin',
            'name' => 'Ana PIN',
            'email' => 'ana.pin@example.test',
            'password' => 'Clave-portal-30',
            'is_active' => true,
        ]);
        $this->employee->update(['user_id' => $user->id]);
        app(PinService::class)->assign($this->employee, $this->store->id, '5555');
        $logged = '';
        Log::listen(function ($event) use (&$logged) {
            $logged .= json_encode($event->context);
        });

        $pin = app(PinService::class)->regenerate($this->employee, $user->id);

        $this->assertFalse(app(PinService::class)->verifyForDevice($this->device(), '5555')['ok']);
        $this->assertTrue(app(PinService::class)->verifyForDevice($this->device(), $pin)['ok']);
        $this->assertStringNotContainsString($pin, $logged);
        $this->assertStringNotContainsString('5555', $logged);
        Mail::assertSent(PinRegeneratedMail::class, function (PinRegeneratedMail $mail) use ($pin) {
            $html = $mail->render();

            return ! str_contains($html, $pin) && str_contains($html, 'no incluye el PIN');
        });
    }

    public function test_terminal_locks_the_device_without_blaming_an_employee(): void
    {
        config(['workforce.device_pin_max_attempts' => 2, 'workforce.device_pin_lock_minutes' => 30]);
        app(PinService::class)->assign($this->employee, $this->store->id, '6666');
        $device = $this->device();

        $this->assertSame('invalid_pin', app(PinService::class)->verifyForDevice($device, '0000')['code']);
        $device->refresh();
        $this->assertSame(1, (int) $device->failed_pin_attempts);
        $this->assertSame(0, (int) WorkforceEmployeePin::withoutGlobalScopes()->where('employee_id', $this->employee->id)->value('failed_attempts'));

        $this->assertSame('invalid_pin', app(PinService::class)->verifyForDevice($device->fresh(), '0001')['code']);
        $locked = app(PinService::class)->verifyForDevice($device->fresh(), '6666');
        $this->assertSame('device_locked', $locked['code']);
        $this->assertNull($locked['employee_id']);
    }

    public function test_companies_do_not_share_terminal_matches(): void
    {
        $otherCompany = Company::create(['name' => 'Otra empresa']);
        $otherStore = Store::create([
            'company_id' => $otherCompany->id,
            'name' => 'Ajena',
            'slug' => 'ajena-pin',
        ]);
        session(['company_id' => $otherCompany->id]);
        $other = Employee::create([
            'company_id' => $otherCompany->id,
            'full_name' => 'Ajena',
            'position' => 'Staff',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $other->stores()->attach($otherStore->id);
        app(PinService::class)->assign($other, $otherStore->id, '7777');
        session(['company_id' => $this->company->id]);
        app(PinService::class)->assign($this->employee, $this->store->id, '7777');

        $created = app(DeviceAuthService::class)->createPendingDevice($this->store, 'Terminal', 'light');
        $activated = app(DeviceAuthService::class)->activate($created['activation_code'], 'uid-company');
        $match = app(PinService::class)->verifyForDevice($activated['device'], '7777');
        $this->assertSame($this->employee->id, $match['employee_id']);
    }

    public function test_service_worker_does_not_cache_pin_requests(): void
    {
        $worker = file_get_contents(public_path('portal-assets/sw.js'));
        $this->assertStringContainsString("url.pathname.startsWith('/mi/pin')", $worker);
        $this->assertStringContainsString("event.request.method !== 'GET'", $worker);
    }

    private function makeEmployee(string $name): Employee
    {
        return Employee::create([
            'company_id' => $this->company->id,
            'full_name' => $name,
            'position' => 'Staff',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
    }

    private function device(): \App\Models\WorkforceDevice
    {
        $created = app(DeviceAuthService::class)->createPendingDevice($this->store, 'Terminal PIN', 'light');
        $activated = app(DeviceAuthService::class)->activate($created['activation_code'], 'uid-'.uniqid());

        return $activated['device'];
    }
}

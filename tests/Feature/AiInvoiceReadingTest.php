<?php

namespace Tests\Feature;

use App\Models\AiConnection;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AiInvoiceReadingTest extends TestCase
{
    private Company $company;

    private User $super;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        DB::reconnect('sqlite');
        $this->schema();

        $this->company = Company::create(['name' => 'Cafés Norte']);
        $superRole = Role::create(['key' => 'super_admin', 'name' => 'Super', 'level' => 100, 'permissions' => []]);
        $adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->super = $this->user($superRole, null);
        $this->admin = $this->user($adminRole, $this->company->id);
    }

    public function test_only_super_admin_can_save_a_connection_and_the_key_stays_hidden(): void
    {
        $this->asUser($this->admin)
            ->get(route('settings.ai-connection.edit'))
            ->assertForbidden();

        $this->asUser($this->admin)
            ->get(route('invoices.upload'))
            ->assertOk()
            ->assertDontSee('Conexión IA');

        $this->asUser($this->super)
            ->get(route('settings.ai-connection.edit'))
            ->assertOk()
            ->assertSee('Conexión IA')
            ->assertSee('GPT-6.1 Terra')
            ->assertSee('Claude Haiku 5.5')
            ->assertSee('type="text"', false)
            ->assertDontSee('type="password"', false);

        $this->asUser($this->super)
            ->put(route('settings.ai-connection.update'), [
                'provider' => 'anthropic',
                'model' => 'gpt-6-luna',
                'api_key' => 'sk-ant-test',
                'is_enabled' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('model');

        $this->asUser($this->super)
            ->put(route('settings.ai-connection.update'), [
                'provider' => 'openai',
                'model' => 'gpt-6-luna',
                'api_key' => '',
                'is_enabled' => '1',
            ])
            ->assertSessionHasErrors('api_key');

        Http::fake([
            'https://api.openai.com/v1/models/*' => Http::response(['id' => 'gpt-6-luna'], 200),
        ]);

        $key = 'sk-test-secret-key-1234';
        $this->asUser($this->super)
            ->put(route('settings.ai-connection.update'), [
                'provider' => 'openai',
                'model' => 'gpt-6-luna',
                'api_key' => $key,
                'is_enabled' => '1',
            ])
            ->assertRedirect(route('settings.ai-connection.edit'))
            ->assertSessionHas('success');

        $stored = DB::table('ai_connections')->value('api_key');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString($key, $stored);
        $this->assertSame($key, AiConnection::query()->firstOrFail()->api_key);

        $this->asUser($this->super)
            ->get(route('settings.ai-connection.edit'))
            ->assertOk()
            ->assertSee('Conectado')
            ->assertSee('Desconectar')
            ->assertSee('OpenAI')
            ->assertSee('GPT-6 Luna')
            ->assertDontSee($key)
            ->assertDontSee('name="api_key"', false);

        $this->asUser($this->super)
            ->delete(route('settings.ai-connection.destroy'))
            ->assertRedirect(route('settings.ai-connection.edit'))
            ->assertSessionHas('success');

        $connection = AiConnection::query()->firstOrFail();
        $this->assertFalse($connection->is_enabled);
        $this->assertNull($connection->api_key);

        $this->asUser($this->super)
            ->get(route('settings.ai-connection.edit'))
            ->assertOk()
            ->assertSee('Pega la clave API')
            ->assertDontSee('Conectado');
    }

    public function test_upload_fills_the_form_from_openai_and_stores_the_cif(): void
    {
        AiConnection::create([
            'company_id' => $this->company->id,
            'provider' => 'openai',
            'model' => 'gpt-6-luna',
            'api_key' => 'sk-test-secret-key-1234',
            'is_enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.openai.com/*' => Http::response([
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'date' => '01/12/2026',
                            'invoice_number' => ' F-99 ',
                            'supplier_name' => 'Proveedor Demo',
                            'supplier_cif' => 'b-12345678',
                            'total_amount' => '1.234,50',
                            'payment_method' => 'tarjeta',
                            'status' => 'PAGADA',
                            'details' => 'Café de especialidad',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $this->asUser($this->super)
            ->get(route('invoices.upload'))
            ->assertOk()
            ->assertSee('Lectura con IA')
            ->assertSee('OpenAI · gpt-6-luna');

        $this->asUser($this->super)
            ->post(route('invoices.upload.store'), [
                'file' => UploadedFile::fake()->createWithContent('factura.pdf', "%PDF-1.4\n%%EOF"),
            ])
            ->assertRedirect(route('invoices.create'))
            ->assertSessionHas('success');

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && ($body['model'] ?? null) === 'gpt-6-luna'
                && ($body['input'][0]['content'][0]['type'] ?? null) === 'input_file'
                && ($body['input'][0]['content'][0]['detail'] ?? null) === 'high'
                && $request->hasHeader('Authorization');
        });

        $this->actingAs($this->super)
            ->get(route('invoices.create'))
            ->assertOk()
            ->assertSee('Leído con IA')
            ->assertSee('OpenAI · gpt-6-luna')
            ->assertSee('Proveedor Demo')
            ->assertSee('B12345678')
            ->assertSee('Café de especialidad')
            ->assertSee('value="2026-12-01"', false)
            ->assertSee('value="card" selected', false)
            ->assertSee('value="pagada" selected', false)
            ->assertSee('1234.5', false);

        $this->asUser($this->super)
            ->post(route('invoices.store'), [
                'date' => '2026-12-01',
                'invoice_number' => 'F-99',
                'supplier_name' => 'Proveedor Demo',
                'supplier_cif' => 'B12345678',
                'total_amount' => '1234.50',
                'payment_method' => 'card',
                'status' => 'pagada',
                'details' => 'Café de especialidad',
            ])
            ->assertRedirect();

        $invoice = Invoice::query()->firstOrFail();
        $this->assertSame('B12345678', $invoice->supplier_cif);
        $this->assertSame('Proveedor Demo', $invoice->supplier_name);
        $this->assertSame('1234.50', $invoice->total_amount);
    }

    public function test_upload_sends_an_image_to_anthropic(): void
    {
        AiConnection::create([
            'company_id' => $this->company->id,
            'provider' => 'anthropic',
            'model' => 'claude-haiku-5-5',
            'api_key' => 'sk-ant-test-9876',
            'is_enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [[
                    'type' => 'text',
                    'text' => "```json\n".json_encode([
                        'date' => '2026-11-02',
                        'invoice_number' => 'A-1',
                        'supplier_name' => 'Foto Proveedor',
                        'supplier_cif' => 'A11111111',
                        'total_amount' => 18.4,
                        'payment_method' => null,
                        'status' => 'pendiente',
                        'details' => null,
                    ])."\n```",
                ]],
            ]),
        ]);

        $this->asUser($this->super)
            ->post(route('invoices.upload.store'), [
                'file' => UploadedFile::fake()->image('factura.png', 40, 40),
            ])
            ->assertRedirect(route('invoices.create'));

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && ($body['model'] ?? null) === 'claude-haiku-5-5'
                && ($body['messages'][0]['content'][0]['type'] ?? null) === 'image'
                && ($body['messages'][0]['content'][0]['source']['media_type'] ?? null) === 'image/png'
                && $request->hasHeader('x-api-key')
                && $request->hasHeader('anthropic-version');
        });

        $this->assertSame('Foto Proveedor', session('extracted_data.supplier_name'));
        $this->assertSame('A11111111', session('extracted_data.supplier_cif'));
    }

    public function test_upload_falls_back_to_rules_when_ai_is_off_or_fails(): void
    {
        Http::preventStrayRequests();

        $this->asUser($this->super)
            ->post(route('invoices.upload.store'), [
                'file' => UploadedFile::fake()->image('factura.png', 40, 40),
            ])
            ->assertRedirect(route('invoices.create'))
            ->assertSessionHas('warning');

        Http::assertNothingSent();
        $this->assertStringContainsString('reglas automáticas', (string) session('warning'));
        $this->assertSame('rules', session('extraction_source'));
        $this->assertSame('', session('extracted_data.supplier_name'));

        $this->actingAs($this->super)
            ->get(route('invoices.create'))
            ->assertOk()
            ->assertSee('Leído con reglas')
            ->assertDontSee('Leído con IA');

        AiConnection::create([
            'company_id' => $this->company->id,
            'provider' => 'openai',
            'model' => 'gpt-6.1-terra',
            'api_key' => 'sk-test-secret-key-1234',
            'is_enabled' => true,
        ]);

        Http::fake([
            'https://api.openai.com/*' => Http::response(['error' => 'no'], 503),
        ]);

        $this->asUser($this->super)
            ->post(route('invoices.upload.store'), [
                'file' => UploadedFile::fake()->image('factura.png', 40, 40),
            ])
            ->assertRedirect(route('invoices.create'))
            ->assertSessionHas('warning');

        $this->assertStringContainsString('no ha respondido', (string) session('warning'));
        $this->assertStringContainsString('reglas automáticas', (string) session('warning'));
    }

    public function test_a_batch_is_reviewed_one_by_one_and_only_accepted_invoices_are_stored(): void
    {
        AiConnection::create([
            'company_id' => $this->company->id,
            'provider' => 'openai',
            'model' => 'gpt-6-luna',
            'api_key' => 'sk-test-secret-key-1234',
            'is_enabled' => true,
        ]);

        $reading = function (string $supplier, string $number, string $amount): array {
            return [
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'date' => '2026-12-02',
                            'invoice_number' => $number,
                            'supplier_name' => $supplier,
                            'supplier_cif' => 'B12345678',
                            'total_amount' => $amount,
                            'payment_method' => 'efectivo',
                            'status' => 'pendiente',
                            'details' => 'Lote',
                        ]),
                    ]],
                ]],
            ];
        };

        Http::preventStrayRequests();
        Http::fake([
            'api.openai.com/*' => Http::sequence()
                ->push($reading('Proveedor Solo', 'S-1', '5'))
                ->push($reading('Proveedor Uno', 'L-1', '10'))
                ->push($reading('Proveedor Dos', 'L-2', '20')),
        ]);

        $this->asUser($this->super)
            ->get(route('invoices.upload'))
            ->assertOk()
            ->assertSee('Añadir más')
            ->assertSee('name="files[]"', false)
            ->assertDontSee('Varias facturas');

        $this->asUser($this->super)
            ->post(route('invoices.upload.batch'), [
                'files' => [
                    UploadedFile::fake()->createWithContent('una.pdf', "%PDF-1.4\n%%EOF"),
                ],
            ])
            ->assertRedirect(route('invoices.create'));

        $this->asUser($this->super)
            ->post(route('invoices.upload.batch'), [
                'files' => [
                    UploadedFile::fake()->createWithContent('primera.pdf', "%PDF-1.4\n%%EOF"),
                    UploadedFile::fake()->createWithContent('segunda.pdf', "%PDF-1.4\n%%EOF"),
                ],
            ])
            ->assertRedirect(route('invoices.upload.review'));

        $first = session('invoice_batch.items.0');
        $second = session('invoice_batch.items.1');
        $this->assertIsArray($first);
        $this->assertIsArray($second);

        $this->actingAs($this->super)
            ->get(route('invoices.upload.review'))
            ->assertOk()
            ->assertSee('Proveedor Uno')
            ->assertSee('primera.pdf')
            ->assertSee('Quedan 2')
            ->assertSee('Aceptar y guardar')
            ->assertSee('Rechazar');

        $this->actingAs($this->super)
            ->post(route('invoices.upload.batch.accept', $first['id']), [
                'date' => '2026-12-02',
                'total_amount' => '10',
                'status' => 'pendiente',
            ])
            ->assertSessionHasErrors('supplier_name');
        $this->assertSame(0, Invoice::query()->count());

        $this->actingAs($this->super)
            ->post(route('invoices.upload.batch.accept', $first['id']), [
                'date' => '2026-12-02',
                'invoice_number' => 'L-1',
                'supplier_name' => 'Proveedor Corregido',
                'supplier_cif' => 'B12345678',
                'total_amount' => '10.50',
                'payment_method' => 'cash',
                'status' => 'pendiente',
                'details' => 'Lote revisado',
            ])
            ->assertRedirect(route('invoices.upload.review'))
            ->assertSessionHas('success');

        $invoice = Invoice::query()->firstOrFail();
        $this->assertSame('Proveedor Corregido', $invoice->supplier_name);
        $this->assertSame('10.50', $invoice->total_amount);
        $this->assertNotNull($invoice->file_path);

        $this->actingAs($this->super)
            ->get(route('invoices.upload.review'))
            ->assertOk()
            ->assertSee('Proveedor Dos')
            ->assertSee('segunda.pdf')
            ->assertSee('Quedan 1');

        $this->actingAs($this->super)
            ->post(route('invoices.upload.batch.reject', $second['id']))
            ->assertRedirect(route('invoices.index'))
            ->assertSessionHas('success');

        $this->assertSame(1, Invoice::query()->count());
        $this->assertNull(session('invoice_batch'));
        $this->assertFalse(\Illuminate\Support\Facades\Storage::disk('local')->exists($first['path']));
        $this->assertFalse(\Illuminate\Support\Facades\Storage::disk('local')->exists($second['path']));
    }

    private function asUser(User $user)
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession(['company_id' => $this->company->id]);
    }

    private function user(Role $role, ?int $companyId): User
    {
        return User::create([
            'company_id' => $companyId,
            'username' => 'user_'.Str::random(8),
            'name' => 'Usuario',
            'email' => Str::random(8).'@test.local',
            'password' => 'password',
            'role_id' => $role->id,
            'is_active' => true,
        ]);
    }

    private function schema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->integer('level');
            $table->json('permissions');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password');
            $table->unsignedBigInteger('role_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('company_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->timestamps();
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('ai_connections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->unique();
            $table->string('provider');
            $table->string('model');
            $table->text('api_key')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->date('date');
            $table->string('invoice_number')->nullable();
            $table->decimal('total_amount', 10, 2);
            $table->string('supplier_name');
            $table->string('supplier_cif', 32)->nullable();
            $table->text('details')->nullable();
            $table->string('file_path')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('status')->default('pendiente');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('invoice_number')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}

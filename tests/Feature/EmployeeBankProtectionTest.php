<?php

namespace Tests\Feature;

use App\EmployeeChanges\EmployeeChangeAuthorizer;
use App\EmployeeChanges\EmployeeChangePermissions;
use App\Models\Company;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\UsesPublishedSchema;
use Tests\TestCase;

class EmployeeBankProtectionTest extends TestCase
{
    use UsesPublishedSchema;

    private const IBAN = 'ES9121000418450200051332';

    private const OTHER = 'GB82WEST12345698765432';

    private Company $company;

    private Company $otherCompany;

    private Store $storeA;

    private Store $storeB;

    private Store $storeC;

    private Store $foreignStore;

    private JobPosition $job;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPublishedSchema();
        $this->extend();

        $this->company = Company::create(['name' => 'Sociedad Bancaria']);
        $this->otherCompany = Company::create(['name' => 'Otra Sociedad']);
        $this->storeA = Store::create(['company_id' => $this->company->id, 'name' => 'Norte', 'slug' => 'norte-iban']);
        $this->storeB = Store::create(['company_id' => $this->company->id, 'name' => 'Sur', 'slug' => 'sur-iban']);
        $this->storeC = Store::create(['company_id' => $this->company->id, 'name' => 'Este', 'slug' => 'este-iban']);
        $this->foreignStore = Store::create(['company_id' => $this->otherCompany->id, 'name' => 'Ajena', 'slug' => 'ajena-iban']);
        $this->job = JobPosition::create(['company_id' => $this->company->id, 'name' => 'Dependienta', 'sort_order' => 1]);
        $this->employee = $this->makeEmployee($this->storeA, self::IBAN);
    }

    public function test_store_lead_without_bank_permission_cannot_read_or_write_iban(): void
    {
        $lead = $this->makeUser('encargada', 'manager', $this->staff(), [$this->storeA->id]);
        $logs = $this->captureLogs();

        $show = $this->act($lead)->get(route('employees.show', $this->employee));
        $show->assertOk();
        $this->assertIbanAbsent($show->getContent());
        $show->assertDontSee('data-iban-reveal', false);
        $show->assertDontSee('data-employee-tab-target="banco"', false);
        $show->assertDontSee('Eliminar IBAN', false);
        $show->assertDontSee('name="iban"', false);

        $this->act($lead)->get(route('employees.edit', $this->employee))
            ->assertOk()
            ->assertDontSee('name="iban"', false);
        $this->act($lead)->get(route('employees.create'))
            ->assertOk()
            ->assertDontSee('name="iban"', false);

        $this->act($lead)->post(route('employees.iban.reveal', $this->employee))
            ->assertNotFound()
            ->assertDontSee(self::IBAN, false);

        $this->act($lead)->put(route('employees.update', $this->employee), $this->payload(['iban' => self::OTHER]))
            ->assertSessionHasErrors('iban');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        $this->assertDeniedAudit($lead);
        $this->assertLogsHideIban($logs);
    }

    public function test_human_resources_can_read_without_editing(): void
    {
        $hr = $this->makeUser('rrhh', 'hr', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id, $this->storeB->id]);

        $show = $this->act($hr)->get(route('employees.edit', $this->employee));
        $show->assertOk()->assertSee('•••• 1332', false)->assertDontSee('data-iban-reveal', false)->assertDontSee('Modificar IBAN', false)->assertSee('Gestionar datos bancarios', false)->assertDontSee('name="iban"', false);
        $this->assertIbanAbsent($show->getContent());

        $this->act($hr)->post(route('employees.iban.reveal', $this->employee))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['iban' => 'ES91 2100 0418 4502 0005 1332']);

        $this->act($hr)->put(route('employees.update', $this->employee), $this->payload(['iban' => self::OTHER]))
            ->assertSessionHasErrors('iban');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
    }

    public function test_finance_can_read_and_edit_but_edit_alone_does_not_reveal(): void
    {
        $finance = $this->makeUser('finanzas', 'finance', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
            EmployeeChangePermissions::BANK_REVIEW => true,
            EmployeeChangePermissions::BANK_COMPANY => true,
        ]), [$this->storeA->id, $this->storeB->id]);

        $page = $this->act($finance)->get(route('employees.edit', $this->employee));
        $page->assertOk()->assertSee('•••• 1332', false)->assertDontSee('data-iban-reveal', false)->assertDontSee('Modificar IBAN', false)->assertSee('Gestionar datos bancarios', false);
        $this->assertIbanAbsent($page->getContent());
        $page->assertDontSee('name="iban"', false);

        $this->act($finance)->put(route('employees.update', $this->employee), $this->payload(['iban' => self::OTHER]))
            ->assertRedirect();
        $this->assertSame(self::OTHER, $this->employee->fresh()->iban);

        $editor = $this->makeUser('editor', 'bank-editor', $this->staff([
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id, $this->storeB->id]);
        $edit = $this->act($editor)->get(route('employees.edit', $this->employee));
        $edit->assertOk()->assertDontSee('data-iban-reveal', false)->assertDontSee('Modificar IBAN', false)->assertSee('Gestionar datos bancarios', false)->assertDontSee('name="iban"', false);
        $this->assertIbanAbsent($edit->getContent());
        $this->assertStringNotContainsString('•••• 1332', $edit->getContent());
        $this->act($editor)->post(route('employees.iban.reveal', $this->employee))->assertNotFound();
    }

    public function test_bank_reviewer_cannot_edit_directly_and_approval_stays_on_the_service(): void
    {
        $reviewer = $this->makeUser('revisor', 'bank-review', $this->staff([
            EmployeeChangePermissions::BANK_REVIEW => true,
            EmployeeChangePermissions::BANK_COMPANY => true,
        ]), [$this->storeA->id, $this->storeB->id]);

        $authorizer = app(EmployeeChangeAuthorizer::class);
        $this->assertTrue($authorizer->canReview($reviewer, $this->employee, 'iban'));
        $this->assertFalse($authorizer->canEditBank($reviewer, $this->employee));
        $this->assertFalse($authorizer->canViewEmployeeIban($reviewer, $this->employee));

        $this->act($reviewer)->put(route('employees.update', $this->employee), $this->payload(['iban' => self::OTHER]))
            ->assertSessionHasErrors('iban');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        $this->assertStringContainsString(
            'EmployeeChangeService',
            file_get_contents(app_path('Http/Controllers/EmployeeChangeInboxController.php'))
        );
    }

    public function test_admin_and_super_admin_without_explicit_bank_keys_are_blocked(): void
    {
        $admin = $this->makeUser('admin', 'admin', [], []);
        $super = $this->makeUser('super', 'super_admin', [], []);

        foreach ([$admin, $super] as $user) {
            $this->assertTrue($user->hasPermission(EmployeeChangePermissions::BANK_EDIT));
            $show = $this->act($user)->get(route('employees.show', $this->employee));
            $show->assertOk();
            $this->assertIbanAbsent($show->getContent());
            $this->act($user)->post(route('employees.iban.reveal', $this->employee))->assertNotFound();
            $this->act($user)->put(route('employees.update', $this->employee), $this->payload(['iban' => self::OTHER]))
                ->assertSessionHasErrors('iban');
            $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        }
    }

    public function test_store_scope_and_company_scope_follow_the_saved_assignments(): void
    {
        $outside = $this->makeEmployee($this->storeC, self::IBAN, '00000001R');
        $storeUser = $this->makeUser('tienda', 'store-bank', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
        ]), [$this->storeA->id, $this->storeB->id]);
        $companyUser = $this->makeUser('empresa', 'company-bank', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id, $this->storeB->id]);

        $this->act($storeUser)->put(route('employees.update', $outside), $this->payload(['iban' => self::OTHER], $outside))
            ->assertSessionHasErrors('iban');
        $this->assertSame(self::IBAN, $outside->fresh()->iban);

        $this->act($companyUser)->put(route('employees.update', $outside), $this->payload(['iban' => self::OTHER], $outside))
            ->assertRedirect();
        $this->assertSame(self::OTHER, $outside->fresh()->iban);

        $this->act($storeUser)->get(route('employees.edit', $this->employee))
            ->assertOk()
            ->assertSee('•••• 1332', false);
        $this->act($companyUser)->post(route('employees.iban.reveal', $outside->fresh()))
            ->assertOk()
            ->assertJsonPath('iban', 'GB82 WEST 1234 5698 7654 32');
    }

    public function test_employee_of_another_company_is_not_reachable(): void
    {
        $foreign = Employee::create([
            'company_id' => $this->otherCompany->id,
            'full_name' => 'Ajena',
            'first_name' => 'Ajena',
            'last_name' => 'Fuera',
            'dni' => '00000002W',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2026-01-15',
            'iban' => self::IBAN,
        ]);
        $foreign->stores()->attach($this->foreignStore->id);
        $finance = $this->makeUser('finanzas-ajena', 'finance', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id]);

        $this->act($finance)->get(route('employees.show', $foreign))->assertNotFound();
        $this->act($finance)->post(route('employees.iban.reveal', $foreign))->assertNotFound();
    }

    public function test_creation_accepts_iban_only_inside_the_server_scope(): void
    {
        $finance = $this->makeUser('alta', 'finance', $this->staff([
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id, $this->storeB->id]);
        $lead = $this->makeUser('alta-encargada', 'manager', $this->staff(), [$this->storeA->id]);
        $limited = $this->makeUser('alta-tienda', 'store-bank', $this->staff([
            EmployeeChangePermissions::BANK_EDIT => true,
        ]), [$this->storeA->id, $this->storeB->id]);

        $this->act($finance)->get(route('employees.create'))->assertOk()->assertSee('name="iban"', false);
        $this->act($lead)->get(route('employees.create'))->assertOk()->assertDontSee('name="iban"', false);

        $this->act($finance)->post(route('employees.store'), $this->createPayload([
            'dni' => '11111111H',
            'store_ids' => [$this->storeA->id],
            'iban' => self::OTHER,
        ]))->assertRedirect();
        $this->assertSame(self::OTHER, Employee::where('dni', '11111111H')->firstOrFail()->iban);

        $this->act($finance)->post(route('employees.store'), $this->createPayload([
            'dni' => '55555555K',
            'store_ids' => [$this->storeA->id],
            'iban' => '',
        ]))->assertRedirect();
        $this->assertNull(Employee::where('dni', '55555555K')->firstOrFail()->iban);

        $this->act($lead)->post(route('employees.store'), $this->createPayload([
            'dni' => '22222222J',
            'iban' => self::IBAN,
        ]))->assertOk();
        $this->assertNull(Employee::where('dni', '22222222J')->first());

        $this->act($limited)->post(route('employees.store'), $this->createPayload([
            'dni' => '33333333P',
            'store_ids' => [$this->storeC->id],
            'iban' => self::IBAN,
        ]))->assertOk();
        $this->assertNull(Employee::where('dni', '33333333P')->first());

        $this->act($limited)->post(route('employees.store'), $this->createPayload([
            'dni' => '44444444A',
            'store_ids' => [$this->foreignStore->id],
            'iban' => self::IBAN,
        ]))->assertOk();
        $this->assertNull(Employee::where('dni', '44444444A')->first());
    }

    public function test_a_legacy_file_with_only_one_name_part_can_store_an_iban(): void
    {
        $this->employee->update(['first_name' => null, 'last_name' => 'Norte']);
        $keptName = $this->employee->fresh()->full_name;
        $finance = $this->makeUser('nombre-parcial', 'finance', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id, $this->storeB->id]);

        $this->act($finance)->put(route('employees.update', $this->employee), $this->payload([
            'first_name' => '',
            'last_name' => 'Norte',
            'iban' => self::OTHER,
        ]))->assertRedirect(route('employees.show', $this->employee));

        $fresh = $this->employee->fresh();
        $this->assertSame(self::OTHER, $fresh->iban);
        $this->assertNull($fresh->first_name);
        $this->assertSame('Norte', $fresh->last_name);
        $this->assertSame($keptName, $fresh->full_name);

        $rejected = $this->act($finance)
            ->from(route('employees.edit', $this->employee))
            ->followingRedirects()
            ->put(route('employees.update', $this->employee), $this->payload([
                'first_name' => '',
                'last_name' => 'Norte',
                'iban' => 'ES00 0000',
            ]));
        $rejected->assertSee('No se han guardado los cambios', false);
        $rejected->assertSee('El IBAN no es válido', false);
        $this->assertSame(self::OTHER, $this->employee->fresh()->iban);
    }

    public function test_absent_empty_masked_and_tampered_values_follow_the_write_rules(): void
    {
        $finance = $this->makeUser('reglas', 'finance', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id, $this->storeB->id]);
        $lead = $this->makeUser('reglas-encargada', 'manager', $this->staff(), [$this->storeA->id]);
        $logs = $this->captureLogs();

        $this->act($lead)->put(route('employees.update', $this->employee), $this->payload(['phone' => '600111222']))
            ->assertRedirect();
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        $this->assertSame('600111222', $this->employee->fresh()->phone);

        $this->act($lead)->put(route('employees.update', $this->employee), $this->payload([
            'iban' => '',
            'confirm_iban_removal' => '1',
        ]))->assertRedirect();
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);

        $this->act($finance)->put(route('employees.update', $this->employee), $this->payload(['iban' => '']))
            ->assertRedirect();
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        $this->assertSame('600111222', $this->employee->fresh()->phone);

        $this->act($finance)->put(route('employees.update', $this->employee), $this->payload(['iban' => '•••• 1332']))
            ->assertSessionHasErrors('iban');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        $this->act($finance)->put(route('employees.update', $this->employee), $this->payload(['iban' => 'ES00 0000']))
            ->assertSessionHasErrors('iban');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        $back = $this->act($finance)->get(route('employees.edit', $this->employee));
        $this->assertIbanAbsent($back->getContent());
        $back->assertSee('Eliminar IBAN', false);
        $this->assertLogsHideIban($logs);
    }

    public function test_removing_an_iban_requires_permission_and_explicit_confirmation(): void
    {
        $finance = $this->makeUser('borra', 'finance', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id, $this->storeB->id]);
        $reader = $this->makeUser('lee', 'hr', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id, $this->storeB->id]);
        $lead = $this->makeUser('sin-banco', 'manager', $this->staff(), [$this->storeA->id]);

        $this->act($reader)->get(route('employees.edit', $this->employee))
            ->assertOk()
            ->assertDontSee('Eliminar IBAN', false);
        $this->act($finance)->get(route('employees.edit', $this->employee))
            ->assertOk()
            ->assertSee('Eliminar IBAN', false)
            ->assertSee('confirm_iban_removal', false);

        $this->act($lead)->post(route('employees.iban.destroy', $this->employee), [
            'confirm_iban_removal' => '1',
        ])->assertSessionHasErrors('iban_removal');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        $denied = WorkforceAuditLog::query()->where('action', 'employee_bank.denied')->latest('id')->first();
        $this->assertNotNull($denied);
        $this->assertStringNotContainsString(self::IBAN, json_encode($denied->toArray()));

        $this->act($finance)->post(route('employees.iban.destroy', $this->employee), [])
            ->assertSessionHasErrors('confirm_iban_removal');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);

        $this->act($finance)->post(route('employees.iban.destroy', $this->employee), [
            'confirm_iban_removal' => '1',
        ])->assertRedirect(route('employees.edit', $this->employee));
        $this->assertNull($this->employee->fresh()->iban);
        $removed = WorkforceAuditLog::query()->where('action', 'employee_bank.removed')->latest('id')->first();
        $this->assertNotNull($removed);
        $this->assertStringNotContainsString(self::IBAN, json_encode($removed->toArray()));
        $this->assertSame('removed', $removed->after['result']);
    }

    public function test_own_backoffice_file_does_not_expose_iban_and_storage_stays_compatible(): void
    {
        $owner = $this->makeUser('propia', 'hr', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
            'hr.employees.view_own' => true,
        ]), [$this->storeA->id]);
        $this->employee->update(['user_id' => $owner->id]);

        $show = $this->act($owner)->get(route('employees.show', $this->employee));
        $show->assertOk();
        $this->assertIbanAbsent($show->getContent());

        $this->assertStringContainsString("string('iban')->nullable()", file_get_contents(
            database_path('migrations/2024_01_01_000006_create_employees_table.php')
        ));
        $this->assertStringNotContainsString('iban', file_get_contents(app_path('Http/Controllers/PayrollController.php')));
        $this->assertStringContainsString('iban', file_get_contents(app_path('Models/BankAccount.php')));
        $this->assertContains(Schema::getColumnType('employees', 'iban'), ['string', 'varchar']);
    }

    public function test_consultation_header_and_tabs_follow_status_and_permissions(): void
    {
        $this->employee->update(['gross_salary' => 1500]);
        $viewer = $this->makeUser('consulta', 'viewer-file', $this->staff(), [$this->storeA->id]);
        $payroll = $this->makeUser('nomina', 'salary-file', $this->staff([
            'hr.employees.view_salary_store' => true,
        ]), [$this->storeA->id]);
        $bank = $this->makeUser('banco', 'bank-file', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id]);

        $active = $this->act($viewer)->get(route('employees.show', $this->employee));
        $active->assertOk()
            ->assertSee('Ana Norte')
            ->assertSee('Activo')
            ->assertSee('Sociedad Bancaria')
            ->assertSee('Norte')
            ->assertSee('Dependienta')
            ->assertSee('Datos personales')
            ->assertSee('Datos laborales')
            ->assertSee('Acceso y fichaje')
            ->assertDontSee('data-employee-tab-target="banco"', false)
            ->assertDontSee('data-employee-tab-target="documentos"', false)
            ->assertDontSee('data-iban-reveal', false)
            ->assertDontSee('Salario bruto mensual', false);
        $this->assertIbanAbsent($active->getContent());
        $this->assertDoesNotMatchRegularExpression('/bg-\[#25AD9F\] px-3[^>]*>\s*Editar/', $active->getContent());

        $salary = $this->act($payroll)->get(route('employees.show', $this->employee));
        $salary->assertOk()->assertSee('Salario bruto mensual')->assertSee('1.500,00');
        $this->assertIbanAbsent($salary->getContent());

        $bankShow = $this->act($bank)->get(route('employees.show', $this->employee));
        $bankShow->assertOk()
            ->assertSee('data-employee-tab-target="banco"', false)
            ->assertSee('Datos bancarios')
            ->assertSee('•••• 1332', false)
            ->assertSee('data-iban-reveal', false)
            ->assertDontSee('Modificar IBAN', false)
            ->assertDontSee('Eliminar IBAN', false);
        $this->assertIbanAbsent($bankShow->getContent());

        $editor = $this->makeUser('edita', 'bank-editor-file', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id]);
        $editorShow = $this->act($editor)->get(route('employees.show', $this->employee).'?tab=banco');
        $editorShow->assertOk()
            ->assertSee('Modificar IBAN', false)
            ->assertSee('id="iban-edit-dialog"', false)
            ->assertSee('id="iban-edit-open"', false)
            ->assertSee('Guardar IBAN', false)
            ->assertSee('name="iban" value=""', false)
            ->assertDontSee('#iban-editor', false)
            ->assertSee('Eliminar IBAN', false)
            ->assertSee('id="iban-delete-dialog"', false)
            ->assertSee('confirm_iban_removal', false)
            ->assertSee('•••• 1332', false);
        $this->assertIbanAbsent($editorShow->getContent());

        $this->employee->update(['iban' => null]);
        $empty = $this->act($bank)->get(route('employees.show', $this->employee).'?tab=banco');
        $empty->assertOk()
            ->assertSee('Sin dato')
            ->assertDontSee('<button type="button" data-iban-reveal', false)
            ->assertDontSee('Eliminar IBAN', false)
            ->assertDontSee(self::IBAN, false);
        $this->employee->update(['iban' => self::IBAN]);

        $direct = $this->act($viewer)->get(route('employees.show', $this->employee).'?tab=banco');
        $direct->assertOk()
            ->assertDontSee('data-employee-tab-target="banco"', false)
            ->assertDontSee('data-iban-reveal', false);
        $this->assertIbanAbsent($direct->getContent());
        $this->assertMatchesRegularExpression('/class="employee-panel space-y-4 " id="personales"/', $direct->getContent());

        $labor = $this->act($viewer)->get(route('employees.show', $this->employee).'?tab=laborales');
        $labor->assertOk();
        $this->assertMatchesRegularExpression('/class="employee-panel space-y-6 " id="laborales"/', $labor->getContent());
        $this->assertMatchesRegularExpression('/class="employee-panel space-y-4 hidden" id="personales"/', $labor->getContent());

        $this->employee->update(['end_date' => now()->subDay()->toDateString()]);
        $this->act($viewer)->get(route('employees.show', $this->employee))
            ->assertOk()
            ->assertSee('Finalizado')
            ->assertDontSee('>Activo<', false);

        $this->employee->delete();
        $admin = $this->makeUser('archivo', 'admin', [], []);
        $archived = $this->act($admin)->get(route('employees.show', $this->employee));
        $archived->assertOk()
            ->assertSee('Archivado')
            ->assertSee('Restaurar')
            ->assertSee('Eliminar definitivamente')
            ->assertDontSee('data-employee-tab-target="banco"', false)
            ->assertDontSee('data-iban-reveal', false);
        $this->assertIbanAbsent($archived->getContent());
    }

    private function makeEmployee(Store $store, string $iban, string $dni = '12345678Z'): Employee
    {
        $employee = Employee::create([
            'company_id' => $store->company_id,
            'full_name' => 'Ana Norte',
            'first_name' => 'Ana',
            'last_name' => 'Norte',
            'dni' => $dni,
            'position' => 'Dependienta',
            'job_position_id' => $this->job->id,
            'hours' => 40,
            'start_date' => '2026-01-15',
            'iban' => $iban,
        ]);
        $employee->stores()->attach($store->id);

        return $employee;
    }

    private function makeUser(string $username, string $roleKey, array $permissions, array $storeIds): User
    {
        $role = Role::create([
            'key' => $roleKey.'-'.$username,
            'name' => $username,
            'level' => 10,
            'permissions' => $permissions,
        ]);
        if ($roleKey === 'admin' || $roleKey === 'super_admin') {
            $role->update(['key' => $roleKey]);
        }
        $user = User::create([
            'company_id' => $this->company->id,
            'username' => $username,
            'name' => $username,
            'email' => $username.'@test.local',
            'password' => Hash::make('clave-prueba'),
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        foreach ($storeIds as $storeId) {
            \Illuminate\Support\Facades\DB::table('user_store')->insert([
                'user_id' => $user->id,
                'store_id' => $storeId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $user->fresh('role');
    }

    /**
     * @param  array<string, bool>  $bank
     * @return array<string, bool>
     */
    private function staff(array $bank = []): array
    {
        return $bank + [
            'hr.employees.view_store' => true,
            'hr.employees.edit' => true,
            'hr.employees.create' => true,
        ];
    }

    private function act(User $user)
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession(['company_id' => $this->company->id]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(array $extra = [], ?Employee $employee = null): array
    {
        $employee ??= $this->employee;

        return array_merge([
            'first_name' => 'Ana',
            'last_name' => 'Norte',
            'dni' => $employee->dni,
            'job_position_id' => $this->job->id,
            'hours' => 40,
            'start_date' => '2026-01-15',
            'store_ids' => $employee->stores()->pluck('stores.id')->all(),
        ], $extra);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function createPayload(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Nueva',
            'last_name' => 'Ficha',
            'dni' => '99999999R',
            'job_position_id' => $this->job->id,
            'hours' => 40,
            'start_date' => '2026-02-01',
            'store_ids' => [$this->storeA->id],
        ], $extra);
    }

    public function test_bank_tab_updates_only_the_iban_and_rejects_unsafe_values(): void
    {
        $this->employee->update(['gross_salary' => 1800, 'first_name' => 'Ana']);
        $before = $this->employee->fresh()->only(['first_name', 'last_name', 'dni', 'company_id', 'user_id', 'gross_salary', 'hours']);
        $editor = $this->makeUser('guarda', 'bank-save', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id]);

        $logs = $this->captureLogs();
        $saved = $this->act($editor)->postJson(route('employees.iban.update', $this->employee), [
            'iban' => 'GB82 WEST 1234 5698 7654 32',
        ]);
        $saved->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'message' => 'IBAN actualizado correctamente',
                'mask' => '•••• 5432',
            ]);
        $this->assertStringNotContainsString(self::OTHER, $saved->getContent());
        $this->assertSame(self::OTHER, $this->employee->fresh()->iban);
        $this->assertSame($before, $this->employee->fresh()->only(['first_name', 'last_name', 'dni', 'company_id', 'user_id', 'gross_salary', 'hours']));
        $this->assertLogsHideIban($logs);

        $audit = WorkforceAuditLog::query()->where('actor_user_id', $editor->id)->where('action', 'employee_bank.updated')->first();
        $this->assertNotNull($audit);
        $encoded = json_encode($audit->toArray());
        $this->assertStringNotContainsString(self::IBAN, $encoded);
        $this->assertStringNotContainsString(self::OTHER, $encoded);
        $this->assertSame('iban', $audit->after['field']);
        $this->assertSame('updated', $audit->after['result']);

        $this->employee->refresh();
        $this->employee->update(['iban' => self::IBAN]);
        foreach ([
            '   ' => 'Escribe el IBAN completo. Un campo vacío no lo borra.',
            'ES0000000000000000000000' => 'El IBAN no es válido.',
            '•••• 1332' => 'El IBAN no es válido.',
        ] as $value => $message) {
            $rejected = $this->act($editor)->postJson(route('employees.iban.update', $this->employee), ['iban' => $value]);
            $rejected->assertStatus(422)->assertJsonPath('errors.iban.0', $message);
            $this->assertStringNotContainsString(self::IBAN, $rejected->getContent());
            $this->assertStringNotContainsString(self::OTHER, $rejected->getContent());
            $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        }

        $reader = $this->makeUser('lectura', 'bank-read', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id]);
        $this->act($reader)->postJson(route('employees.iban.update', $this->employee), ['iban' => self::OTHER])
            ->assertStatus(422)
            ->assertJsonPath('errors.iban.0', 'No puedes modificar el IBAN.');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
        $this->assertDeniedAudit($reader);

        $plain = $this->makeUser('sin', 'no-bank', $this->staff(), [$this->storeA->id]);
        $this->act($plain)->postJson(route('employees.iban.update', $this->employee), ['iban' => self::OTHER])
            ->assertStatus(422);
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);

        $admin = $this->makeUser('admin-tab', 'admin', [], []);
        $this->act($admin)->postJson(route('employees.iban.update', $this->employee), ['iban' => self::OTHER])
            ->assertStatus(422)
            ->assertJsonPath('errors.iban.0', 'No puedes modificar el IBAN.');
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);

        $editOnly = $this->makeUser('solo', 'edit-only', $this->staff([
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]), [$this->storeA->id]);
        $hidden = $this->act($editOnly)->postJson(route('employees.iban.update', $this->employee), ['iban' => self::OTHER]);
        $hidden->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'IBAN actualizado correctamente']);
        $this->assertStringNotContainsString(self::OTHER, $hidden->getContent());
        $this->assertSame(self::OTHER, $this->employee->fresh()->iban);

        $this->employee->refresh();
        $this->employee->update(['iban' => self::IBAN]);
        $outside = $this->makeEmployee($this->storeC, self::IBAN, '00000002W');
        $storeUser = $this->makeUser('tienda-tab', 'store-tab', $this->staff([
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
        ]), [$this->storeA->id, $this->storeB->id]);
        $this->act($storeUser)->postJson(route('employees.iban.update', $outside), ['iban' => self::OTHER])
            ->assertStatus(422);
        $this->assertSame(self::IBAN, $outside->fresh()->iban);

        $foreign = $this->makeEmployee($this->foreignStore, self::IBAN, '00000003A');
        $this->act($storeUser)->postJson(route('employees.iban.update', $foreign), ['iban' => self::OTHER])
            ->assertNotFound();
        $this->assertSame(self::IBAN, Employee::withoutGlobalScopes()->find($foreign->id)->iban);

        $stranger = $this->makeUser('ajeno', 'stranger', [], []);
        $this->act($stranger)->postJson(route('employees.iban.update', $this->employee), ['iban' => self::OTHER])
            ->assertNotFound();
        $this->assertSame(self::IBAN, $this->employee->fresh()->iban);
    }

    private function assertIbanAbsent(string $html): void
    {
        $this->assertStringNotContainsString(self::IBAN, $html);
        $this->assertStringNotContainsString('ES91 2100 0418 4502 0005 1332', $html);
        $this->assertStringNotContainsString(self::OTHER, $html);
    }

    private function assertDeniedAudit(User $actor): void
    {
        $audit = WorkforceAuditLog::query()->where('actor_user_id', $actor->id)->where('action', 'employee_bank.denied')->first();
        $this->assertNotNull($audit);
        $encoded = json_encode($audit->toArray());
        $this->assertStringNotContainsString(self::IBAN, $encoded);
        $this->assertStringNotContainsString(self::OTHER, $encoded);
    }

    /**
     * @param  list<string>  $logs
     */
    private function assertLogsHideIban(array $logs): void
    {
        $text = implode("\n", $logs);
        $this->assertStringNotContainsString(self::IBAN, $text);
        $this->assertStringNotContainsString(self::OTHER, $text);
    }

    /**
     * @return list<string>
     */
    private function captureLogs(): array
    {
        $logs = [];
        Log::listen(function ($event) use (&$logs) {
            $logs[] = $event->message.' '.json_encode($event->context);
        });

        return $logs;
    }

    private function extend(): void
    {
        $columns = [
            'first_name' => fn (Blueprint $table) => $table->string('first_name')->nullable(),
            'last_name' => fn (Blueprint $table) => $table->string('last_name')->nullable(),
            'dni' => fn (Blueprint $table) => $table->string('dni')->nullable(),
            'phone' => fn (Blueprint $table) => $table->string('phone')->nullable(),
            'email' => fn (Blueprint $table) => $table->string('email')->nullable(),
            'iban' => fn (Blueprint $table) => $table->string('iban')->nullable(),
            'street' => fn (Blueprint $table) => $table->string('street')->nullable(),
            'postal_code' => fn (Blueprint $table) => $table->string('postal_code')->nullable(),
            'city' => fn (Blueprint $table) => $table->string('city')->nullable(),
            'social_security' => fn (Blueprint $table) => $table->string('social_security')->nullable(),
            'end_date' => fn (Blueprint $table) => $table->date('end_date')->nullable(),
            'birth_date' => fn (Blueprint $table) => $table->date('birth_date')->nullable(),
            'shirt_size' => fn (Blueprint $table) => $table->string('shirt_size')->nullable(),
            'blazer_size' => fn (Blueprint $table) => $table->string('blazer_size')->nullable(),
            'pants_size' => fn (Blueprint $table) => $table->string('pants_size')->nullable(),
            'gross_salary' => fn (Blueprint $table) => $table->decimal('gross_salary', 10, 2)->nullable(),
            'net_salary' => fn (Blueprint $table) => $table->decimal('net_salary', 10, 2)->nullable(),
            'job_position_id' => fn (Blueprint $table) => $table->unsignedBigInteger('job_position_id')->nullable(),
        ];
        $missing = array_filter(
            $columns,
            fn (string $column) => ! Schema::hasColumn('employees', $column),
            ARRAY_FILTER_USE_KEY
        );
        if ($missing !== []) {
            Schema::table('employees', function (Blueprint $table) use ($missing) {
                foreach ($missing as $add) {
                    $add($table);
                }
            });
        }
        Schema::create('job_positions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('workforce_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->unsignedBigInteger('actor_device_id')->nullable();
            $table->string('action', 64);
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });
    }
}

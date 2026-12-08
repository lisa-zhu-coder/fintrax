<?php

namespace Tests\Feature;

use App\EmployeeChanges\EmployeeChangeAuthorizer;
use App\EmployeeChanges\EmployeeChangeCrypto;
use App\EmployeeChanges\EmployeeChangeException;
use App\EmployeeChanges\EmployeeChangeFields;
use App\EmployeeChanges\EmployeeChangePermissions;
use App\EmployeeChanges\EmployeeChangePresenter;
use App\EmployeeChanges\EmployeeChangeService;
use App\Mail\EmployeeChangeDecidedMail;
use App\Mail\EmployeeChangeRequestedMail;
use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Support\PermissionDefinitions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeChangeRequestTest extends TestCase
{
    private User $employeeUser;

    private Employee $employee;

    private User $personalReviewer;

    private User $storeReviewer;

    private User $bankReviewer;

    private User $admin;

    private User $manager;

    private int $storeA;

    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema();
        $this->keys();
        $this->people();
    }

    public function test_valid_request_is_pending_and_hidden(): void
    {
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');

        $this->assertSame(EmployeeChangeRequest::PENDING, $request->status);
        $this->assertSame(1, (int) DB::table('employee_change_requests')->value('pending_slot'));
        $this->assertStringNotContainsString('600111222', $request->proposed_encrypted);
        $this->assertSame('600000000', $this->employee->fresh()->phone);
        $this->assertAuditDoesNotLeak('employee_change.requested');
    }

    public function test_rejected_fields_and_equal_value(): void
    {
        foreach (['gross_salary', 'hours', 'position', 'user_id', 'password', 'pin', 'store_ids'] as $field) {
            try {
                $this->service()->submit($this->employeeUser, $field, 'algo');
                $this->fail($field);
            } catch (EmployeeChangeException $exception) {
                $this->assertSame(EmployeeChangeException::INVALID, $exception->error);
            }
        }

        try {
            $this->service()->submit($this->employeeUser, 'phone', '600000000');
            $this->fail('equal');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::UNCHANGED, $exception->error);
        }
        $this->assertSame(0, EmployeeChangeRequest::query()->count());
    }

    public function test_each_field_is_validated(): void
    {
        $valid = [
            'first_name' => 'María',
            'last_name' => 'López',
            'birth_date' => '1990-04-02',
            'dni' => '12345678Z',
            'phone' => '600111222',
            'email' => 'Maria.Nueva@example.test',
            'address' => ['street' => 'Mayor 1', 'postal_code' => '45001', 'city' => 'Toledo'],
            'social_security' => '28 123456789012',
            'iban' => 'GB82 WEST 1234 5698 7654 32',
            'shirt_size' => 'M',
            'blazer_size' => '38',
            'pants_size' => '40',
        ];
        foreach ($valid as $field => $value) {
            $canonical = (new EmployeeChangeFields)->proposed($field, $value);
            $this->assertNotNull($canonical === null ? true : $canonical);
        }

        $invalid = [
            'first_name' => '',
            'last_name' => '   ',
            'birth_date' => '1890-01-01',
            'dni' => '12345678A',
            'phone' => 'abc',
            'email' => 'no-es-correo',
            'address' => ['street' => 'Mayor', 'postal_code' => '12345678901', 'city' => 'Toledo'],
            'social_security' => 'SS-123',
            'iban' => 'GB82WEST12345698765433',
            'shirt_size' => str_repeat('M', 51),
        ];
        foreach ($invalid as $field => $value) {
            try {
                (new EmployeeChangeFields)->proposed($field, $value);
                $this->fail($field);
            } catch (EmployeeChangeException $exception) {
                $this->assertSame(EmployeeChangeException::INVALID, $exception->error, $field);
            }
        }
    }

    public function test_duplicate_pending_is_rejected_and_history_is_kept(): void
    {
        $first = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        try {
            $this->service()->submit($this->employeeUser, 'phone', '600222333');
            $this->fail('duplicate');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::DUPLICATE, $exception->error);
        }

        $this->service()->cancel($this->employeeUser, (int) $first->id);
        $second = $this->service()->submit($this->employeeUser, 'phone', '600222333');
        $this->service()->approve($this->personalReviewer, (int) $second->id);
        $third = $this->service()->submit($this->employeeUser, 'phone', '600333444');
        $this->assertSame(3, EmployeeChangeRequest::query()->count());
        $this->assertSame(1, EmployeeChangeRequest::query()->where('status', 'pending')->count());
        $this->assertSame((int) $third->id, (int) EmployeeChangeRequest::query()->where('status', 'pending')->value('id'));
    }

    public function test_only_the_owner_can_cancel_and_the_file_stays(): void
    {
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        try {
            $this->service()->cancel($this->personalReviewer, (int) $request->id);
            $this->fail('stranger');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        $this->assertSame('pending', $request->fresh()->status);

        $this->service()->cancel($this->employeeUser, (int) $request->id);
        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertNull(DB::table('employee_change_requests')->value('pending_slot'));
        $this->assertSame('600000000', $this->employee->fresh()->phone);
    }

    public function test_approval_updates_only_the_field_and_blocks_repetition_and_self_approval(): void
    {
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $password = $this->employeeUser->fresh()->password;
        $pin = DB::table('workforce_employee_pins')->value('pin_hash');

        try {
            $this->service()->approve($this->manager, (int) $request->id);
            $this->fail('manager');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        try {
            $this->service()->approve($this->admin, (int) $request->id);
            $this->fail('admin shortcut');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        $this->assertTrue($this->admin->hasPermission('hr.employee_bank.edit'));
        $this->assertFalse(app(EmployeeChangeAuthorizer::class)->canEditBank($this->admin, $this->employee));
        $this->assertFalse(app(EmployeeChangeAuthorizer::class)->canReview($this->employeeUser, $this->employee, 'phone'));

        $this->service()->approve($this->personalReviewer, (int) $request->id);
        $employee = $this->employee->fresh();
        $this->assertSame('600111222', $employee->phone);
        $this->assertSame('40.00', (string) $employee->hours);
        $this->assertSame('1800.00', (string) $employee->gross_salary);
        $this->assertSame('Dependienta', $employee->position);
        $this->assertSame($password, $this->employeeUser->fresh()->password);
        $this->assertSame($pin, DB::table('workforce_employee_pins')->value('pin_hash'));
        $this->assertSame([$this->storeA], $employee->stores()->withoutGlobalScopes()->pluck('stores.id')->map(fn ($id) => (int) $id)->all());

        try {
            $this->service()->approve($this->personalReviewer, (int) $request->id);
            $this->fail('repeat');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::NOT_PENDING, $exception->error);
        }
        $this->assertSame('600111222', $this->employee->fresh()->phone);
    }

    public function test_rejection_encrypts_the_reason_and_leaves_the_file(): void
    {
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        try {
            $this->service()->reject($this->personalReviewer, (int) $request->id, 'El teléfono 600111222 no consta.');
            $this->fail('leak');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::REASON, $exception->error);
        }
        $this->assertSame('pending', $request->fresh()->status);

        $this->service()->reject($this->personalReviewer, (int) $request->id, 'No coincide con la documentación.');
        $fresh = $request->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertStringNotContainsString('documentación', (string) $fresh->decision_reason_encrypted);
        $this->assertSame('No coincide con la documentación.', $this->service()->reason($fresh));
        $this->assertSame('600000000', $this->employee->fresh()->phone);
        $this->assertAuditDoesNotLeak('employee_change.rejected');
    }

    public function test_conflict_is_limited_to_the_requested_field(): void
    {
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $this->employee->forceFill(['hours' => 20])->save();
        $this->service()->approve($this->personalReviewer, (int) $request->id);
        $this->assertSame('600111222', $this->employee->fresh()->phone);
        $this->assertSame('20.00', (string) $this->employee->fresh()->hours);

        $again = $this->service()->submit($this->employeeUser, 'phone', '611222333');
        $this->employee->forceFill(['phone' => '622000000'])->save();
        try {
            $this->service()->approve($this->personalReviewer, (int) $again->id);
            $this->fail('conflict');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::CONFLICT, $exception->error);
        }
        $this->assertSame('pending', $again->fresh()->status);
        $this->assertSame('622000000', $this->employee->fresh()->phone);
        $this->service()->cancel($this->employeeUser, (int) $again->id);
    }

    public function test_name_updates_full_name_and_contact_email_does_not_change_login(): void
    {
        $first = $this->service()->submit($this->employeeUser, 'first_name', 'maría');
        $this->service()->approve($this->personalReviewer, (int) $first->id);
        $this->assertSame('María', $this->employee->fresh()->first_name);
        $this->assertSame('María López', $this->employee->fresh()->full_name);

        $last = $this->service()->submit($this->employeeUser, 'last_name', 'ruiz');
        $this->service()->approve($this->personalReviewer, (int) $last->id);
        $this->assertSame('María Ruiz', $this->employee->fresh()->full_name);

        $mail = $this->service()->submit($this->employeeUser, 'email', 'nueva.contacto@example.test');
        $this->service()->approve($this->personalReviewer, (int) $mail->id);
        $this->assertSame('nueva.contacto@example.test', $this->employee->fresh()->email);
        $this->assertSame('acceso@example.test', $this->employeeUser->fresh()->email);
    }

    public function test_legacy_full_name_is_rebuilt_only_after_both_parts_are_approved(): void
    {
        $this->employee->forceFill([
            'full_name' => 'Karen Granados',
            'first_name' => null,
            'last_name' => null,
        ])->save();

        $first = $this->service()->submit($this->employeeUser, 'first_name', 'Ana');
        $this->service()->approve($this->personalReviewer, (int) $first->id);
        $afterFirst = $this->employee->fresh();
        $this->assertSame('Ana', $afterFirst->first_name);
        $this->assertNull($afterFirst->last_name);
        $this->assertSame('Karen Granados', $afterFirst->full_name);

        $last = $this->service()->submit($this->employeeUser, 'last_name', 'Ruiz');
        $this->service()->approve($this->personalReviewer, (int) $last->id);
        $afterBoth = $this->employee->fresh();
        $this->assertSame('Ana', $afterBoth->first_name);
        $this->assertSame('Ruiz', $afterBoth->last_name);
        $this->assertSame('Ana Ruiz', $afterBoth->full_name);
    }

    public function test_scope_company_and_store_boundaries(): void
    {
        $phone = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $this->assertTrue(app(EmployeeChangeAuthorizer::class)->canReview($this->storeReviewer, $this->employee, 'phone'));
        $this->moveToStore($this->storeB);
        $this->assertFalse(app(EmployeeChangeAuthorizer::class)->canReview($this->storeReviewer, $this->employee, 'phone'));
        try {
            $this->service()->approve($this->storeReviewer, (int) $phone->id);
            $this->fail('other store');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        $this->moveToStore($this->storeA);
        $this->assertTrue(app(EmployeeChangeAuthorizer::class)->canReview($this->personalReviewer, $this->employee->fresh(), 'phone'));

        $other = $this->otherCompanyEmployee();
        $this->assertFalse(app(EmployeeChangeAuthorizer::class)->canReview($this->personalReviewer, $other, 'phone'));

        $iban = $this->service()->submit($this->employeeUser, 'iban', 'GB82WEST12345698765432');
        try {
            $this->service()->approve($this->personalReviewer, (int) $iban->id);
            $this->fail('personal cannot approve iban');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        $this->service()->approve($this->bankReviewer, (int) $iban->id);
        $this->assertSame('GB82WEST12345698765432', $this->employee->fresh()->iban);
        $this->assertFalse(app(EmployeeChangeAuthorizer::class)->canViewBank($this->manager, $this->employee));
        $this->assertTrue(app(EmployeeChangeAuthorizer::class)->canViewBank($this->bankReviewer, $this->employee->fresh()));
        $this->assertFalse(app(EmployeeChangeAuthorizer::class)->canReview($this->bankReviewer, $this->employee->fresh(), 'phone'));
    }

    public function test_missing_reviewer_list_has_no_personal_data_and_missing_keys_do_not_write(): void
    {
        $this->personalReviewer->role->forceFill(['permissions' => []])->save();
        $this->storeReviewer->role->forceFill(['permissions' => []])->save();
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $rows = $this->service()->uncovered($this->admin, (int) $this->employee->company_id);
        $encoded = json_encode($rows);
        $this->assertSame([(int) $request->id], array_column($rows, 'id'));
        $this->assertStringNotContainsString('600111222', (string) $encoded);
        try {
            $this->service()->uncovered($this->employeeUser, (int) $this->employee->company_id);
            $this->fail('manager list');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }

        $this->personalReviewer->role->forceFill([
            'permissions' => [
                EmployeeChangePermissions::PERSONAL_REVIEW => true,
                EmployeeChangePermissions::PERSONAL_COMPANY => true,
            ],
        ])->save();
        $this->assertSame([], $this->service()->uncovered($this->admin, (int) $this->employee->company_id));

        config(['employee_changes.cipher_key' => null]);
        try {
            $this->service()->submit($this->employeeUser, 'email', 'otra@example.test');
            $this->fail('keys');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::KEYS, $exception->error);
        }
        $this->assertSame('ana.lopez@example.test', $this->employee->fresh()->email);
    }

    public function test_catalog_keys_do_not_inherit_generic_edit_and_rekey_keeps_the_baseline(): void
    {
        $role = new Role(['permissions' => ['edit' => true, 'view' => true]]);
        $this->assertFalse($role->hasPermission('hr.employee_bank.edit'));
        $this->assertFalse($role->hasPermission('hr.employee_changes_personal.review'));
        $role->permissions = [EmployeeChangePermissions::BANK_EDIT => true];
        $this->assertTrue($role->hasPermission(EmployeeChangePermissions::BANK_EDIT));
        $this->assertContains(EmployeeChangePermissions::BANK_VIEW, PermissionDefinitions::allKeys());

        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $hmac = $request->baseline_hmac;
        config([
            'employee_changes.version' => 2,
            'employee_changes.cipher_key' => 'base64:'.base64_encode(str_repeat('e', 32)),
            'employee_changes.lookup_key' => 'base64:'.base64_encode(str_repeat('f', 32)),
            'employee_changes.previous_version' => 1,
            'employee_changes.previous_cipher_key' => 'base64:'.base64_encode(str_repeat('c', 32)),
            'employee_changes.previous_lookup_key' => 'base64:'.base64_encode(str_repeat('d', 32)),
        ]);
        $result = $this->service()->rekey();
        $fresh = $request->fresh();
        $this->assertSame(1, $result['updated']);
        $this->assertSame(2, (int) $fresh->key_version);
        $this->assertSame(1, (int) $fresh->baseline_key_version);
        $this->assertSame($hmac, $fresh->baseline_hmac);
        $this->assertSame('600000000', $this->service()->readBaseline($fresh)['value']);
        $this->service()->approve($this->personalReviewer, (int) $fresh->id);
        $this->assertSame('600111222', $this->employee->fresh()->phone);
    }

    public function test_address_approval_writes_only_the_three_columns(): void
    {
        $request = $this->service()->submit($this->employeeUser, 'address', [
            'street' => 'Mayor 1',
            'postal_code' => '45001',
            'city' => 'Toledo',
        ]);
        $this->assertStringNotContainsString('Mayor', $request->proposed_encrypted);

        $this->service()->approve($this->personalReviewer, (int) $request->id);
        $employee = $this->employee->fresh();
        $this->assertSame('Mayor 1', $employee->street);
        $this->assertSame('45001', $employee->postal_code);
        $this->assertSame('Toledo', $employee->city);
        $this->assertSame('600000000', $employee->phone);
        $this->assertSame('Ana', $employee->first_name);

        $again = $this->service()->submit($this->employeeUser, 'address', [
            'street' => 'Mayor 1',
            'postal_code' => '45002',
            'city' => 'Toledo',
        ]);
        $this->employee->forceFill(['city' => 'Madrid'])->save();
        try {
            $this->service()->approve($this->personalReviewer, (int) $again->id);
            $this->fail('address conflict');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::CONFLICT, $exception->error);
        }
        $this->assertSame('Madrid', $this->employee->fresh()->city);
        $this->assertSame('45001', $this->employee->fresh()->postal_code);
    }

    public function test_another_company_cannot_review_or_list_the_request(): void
    {
        $foreign = $this->foreignPortalUser();
        $previous = session('company_id');
        session(['company_id' => $foreign['company']]);
        $request = $this->service()->submit($foreign['user'], 'phone', '611000111');
        session(['company_id' => $previous]);

        $this->assertSame($foreign['company'], (int) $request->company_id);
        try {
            $this->service()->approve($this->personalReviewer, (int) $request->id);
            $this->fail('cross company');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        try {
            $this->service()->uncovered($this->admin, $foreign['company']);
            $this->fail('cross company list');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        $this->assertSame('600000000', Employee::withoutGlobalScopes()->find($foreign['employee'])->phone);
        $this->assertSame('pending', $request->fresh()->status);

        $this->service()->approve($foreign['reviewer'], (int) $request->id);
        $this->assertSame('611000111', Employee::withoutGlobalScopes()->find($foreign['employee'])->phone);
    }

    public function test_owner_cannot_approve_and_a_swapped_ciphertext_does_not_write(): void
    {
        $phone = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $this->employee->forceFill(['user_id' => $this->personalReviewer->id])->save();
        try {
            $this->service()->approve($this->personalReviewer, (int) $phone->id);
            $this->fail('self');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        $this->employee->forceFill(['user_id' => $this->employeeUser->id])->save();
        $this->assertSame('600000000', $this->employee->fresh()->phone);

        $email = $this->service()->submit($this->employeeUser, 'email', 'otra.contacto@example.test');
        $phone->forceFill(['proposed_encrypted' => $email->proposed_encrypted])->save();
        try {
            $this->service()->approve($this->personalReviewer, (int) $phone->id);
            $this->fail('swapped');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::KEYS, $exception->error);
        }
        $this->assertSame('pending', $phone->fresh()->status);
        $this->assertSame('600000000', $this->employee->fresh()->phone);
        $this->assertSame('ana.lopez@example.test', $this->employee->fresh()->email);
    }

    public function test_lost_key_blocks_approval_and_rekey_but_cancel_still_works(): void
    {
        $request = $this->service()->submit($this->employeeUser, 'dni', 'X1234567L');
        $this->assertStringNotContainsString('X1234567L', (string) json_encode(
            WorkforceAuditLog::query()->where('action', 'employee_change.requested')->latest('id')->first()?->toArray()
        ));

        config([
            'employee_changes.version' => 2,
            'employee_changes.cipher_key' => 'base64:'.base64_encode(str_repeat('e', 32)),
            'employee_changes.lookup_key' => 'base64:'.base64_encode(str_repeat('f', 32)),
            'employee_changes.previous_version' => null,
            'employee_changes.previous_cipher_key' => null,
            'employee_changes.previous_lookup_key' => null,
        ]);

        try {
            $this->service()->approve($this->personalReviewer, (int) $request->id);
            $this->fail('lost key');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::KEYS, $exception->error);
        }
        $this->assertSame('12345678Z', $this->employee->fresh()->dni);
        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(1, $this->service()->rekey()['unreadable']);
        $this->assertSame(1, (int) $request->fresh()->key_version);

        $this->service()->cancel($this->employeeUser, (int) $request->id);
        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertSame('12345678Z', $this->employee->fresh()->dni);
    }

    public function test_uniform_permission_does_not_review_personal_data(): void
    {
        $uniform = $this->user((int) $this->employee->company_id, $this->role('uniforms', [
            EmployeeChangePermissions::UNIFORM_REVIEW => true,
            EmployeeChangePermissions::UNIFORM_COMPANY => true,
        ]), 'uniforme', 'uniforme@example.test');
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $this->assertFalse(app(EmployeeChangeAuthorizer::class)->canReview($uniform, $this->employee, 'phone'));
        $this->assertFalse(app(EmployeeChangeAuthorizer::class)->canReview($uniform, $this->employee, 'iban'));
        $this->assertTrue(app(EmployeeChangeAuthorizer::class)->canReview($uniform, $this->employee, 'shirt_size'));
        try {
            $this->service()->approve($uniform, (int) $request->id);
            $this->fail('uniform on phone');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::FORBIDDEN, $exception->error);
        }
        $this->assertSame('600000000', $this->employee->fresh()->phone);
    }

    public function test_sqlite_unique_slot_blocks_a_second_connection(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'change');
        $this->assertNotFalse($path);
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('create table employee_change_requests (id integer primary key, employee_id integer, field_key text, status text, pending_slot integer generated always as (case when status = \'pending\' then 1 else null end) stored)');
        $pdo->exec('create unique index employee_change_requests_one_pending on employee_change_requests (employee_id, field_key, pending_slot)');
        $pdo->exec("insert into employee_change_requests (employee_id, field_key, status) values (5, 'phone', 'pending')");
        $script = tempnam(sys_get_temp_dir(), 'child');
        file_put_contents($script, '<?php $pdo=new PDO("sqlite:'.$path.'"); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_TIMEOUT, 5); try { $pdo->exec("insert into employee_change_requests (employee_id, field_key, status) values (5, \'phone\', \'pending\')"); exit(0);} catch (Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(2);} ');
        $process = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $error = stream_get_contents($pipes[2]);
        $code = proc_close($process);
        @unlink($script);
        @unlink($path);
        $this->assertSame(2, $code, $error);
        $this->assertStringContainsString('UNIQUE', strtoupper($error));
    }

    public function test_web_inbox_permissions_counter_decision_and_mail(): void
    {
        config(['app.url' => 'http://localhost']);
        \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost');
        Mail::fake();
        $companyId = (int) $this->employee->company_id;
        session(['company_id' => 999999]);
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        session(['company_id' => $companyId]);

        $sent = Mail::sent(EmployeeChangeRequestedMail::class);
        $this->assertNotEmpty($sent, 'No se avisó a ningún revisor.');
        $html = $sent[0]->render();
        $this->assertTrue($sent[0]->hasTo('rrhh@example.test'), $sent[0]->reviewUrl);
        $this->assertStringContainsString('/employees/changes/', $sent[0]->reviewUrl);
        $this->assertStringStartsWith('https://localhost/employees/changes/', $sent[0]->reviewUrl);
        $this->assertStringNotContainsString('600111222', $html);
        $this->assertStringNotContainsString('ana.lopez@example.test', $html);
        Mail::assertSent(EmployeeChangeRequestedMail::class, fn (EmployeeChangeRequestedMail $mail) => $mail->hasTo('tienda@example.test'));
        Mail::assertNotSent(EmployeeChangeRequestedMail::class, fn (EmployeeChangeRequestedMail $mail) => $mail->hasTo('acceso@example.test') || $mail->hasTo('finanzas@example.test'));

        $this->assertSame(1, $this->service()->pendingReviewCount($this->personalReviewer, $companyId));
        $this->assertSame(1, $this->service()->pendingReviewCount($this->storeReviewer, $companyId));
        $this->assertSame(0, $this->service()->pendingReviewCount($this->bankReviewer, $companyId));
        $this->assertSame(0, $this->service()->pendingReviewCount($this->admin, $companyId));
        $this->assertSame(0, $this->service()->pendingReviewCount($this->manager, $companyId));
        $self = $this->user($companyId, $this->role('rrhh-propia', [
            EmployeeChangePermissions::PERSONAL_REVIEW => true,
            EmployeeChangePermissions::PERSONAL_COMPANY => true,
        ]), 'rrhh.propia', 'propia@example.test');
        $selfEmployee = Employee::query()->create([
            'company_id' => $companyId,
            'full_name' => 'Revisor Propio',
            'first_name' => 'Revisor',
            'last_name' => 'Propio',
            'phone' => '600000001',
            'position' => 'Responsable',
            'hours' => 40,
            'start_date' => '2020-01-01',
            'user_id' => $self->id,
        ]);
        $this->service()->submit($self, 'phone', '600333444');
        $ownQueue = $this->service()->reviewQueue($self, $companyId);
        $this->assertFalse($ownQueue->contains(fn (EmployeeChangeRequest $row) => (int) $row->employee_id === (int) $selfEmployee->id));
        $this->assertSame(2, $this->service()->pendingReviewCount($this->personalReviewer, $companyId));
        $this->moveToStore($this->storeB);
        $this->assertSame(0, $this->service()->pendingReviewCount($this->storeReviewer, $companyId));
        $this->assertSame(2, $this->service()->pendingReviewCount($this->personalReviewer, $companyId));
        $this->moveToStore($this->storeA);

        $this->flushSession();
        $this->actingAs($this->personalReviewer)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.index'))
            ->assertOk()
            ->assertSee('Solicitudes de empleados')
            ->assertSee('Ana López')
            ->assertSee('Teléfono')
            ->assertSee('Revisar')
            ->assertDontSee('600111222')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('employees.changes.show', $request))
            ->assertOk()
            ->assertSee('600111222')
            ->assertSee('Aprobar')
            ->assertSee('Rechazar');

        $this->flushSession();
        $this->actingAs($this->manager)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.index'))->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->admin)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.index'))->assertForbidden();
        $this->get(route('employees.changes.show', $request))->assertNotFound();

        $this->flushSession();
        $this->actingAs($this->bankReviewer)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.index'))
            ->assertOk()
            ->assertDontSee('Ana López')
            ->assertDontSee('600111222')
            ->assertSee('No hay solicitudes en este filtro.');
        $this->get(route('employees.changes.show', $request))->assertNotFound();

        $uniform = $this->user($companyId, $this->role('uniformes', [
            EmployeeChangePermissions::UNIFORM_REVIEW => true,
            EmployeeChangePermissions::UNIFORM_COMPANY => true,
        ]), 'uniformes', 'uniformes@example.test');
        $iban = $this->service()->submit($this->employeeUser, 'iban', 'GB82WEST12345698765432');
        $this->flushSession();
        $this->actingAs($uniform)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.show', $iban))->assertNotFound();
        $this->get(route('employees.changes.index', ['field' => 'iban']))
            ->assertOk()
            ->assertDontSee('GB82WEST12345698765432');

        $foreign = $this->foreignPortalUser();
        $this->flushSession();
        $this->actingAs($foreign['reviewer'])->withSession(['company_id' => $foreign['company']]);
        $this->get(route('employees.changes.show', $request))->assertNotFound();

        $this->flushSession();
        $this->actingAs($this->personalReviewer)->withSession(['company_id' => $companyId]);
        $this->employee->forceFill(['phone' => '622000000'])->save();
        $this->get(route('employees.changes.show', $request))
            ->assertOk()
            ->assertSee('Los datos oficiales han cambiado desde que se envió la solicitud.')
            ->assertDontSee('Confirmar aprobación');
        $this->post(route('employees.changes.approve', $request))->assertRedirect(route('employees.changes.show', $request));
        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame('622000000', $this->employee->fresh()->phone);
        $this->employee->forceFill(['phone' => '600000000'])->save();

        $this->post(route('employees.changes.reject', $request), ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->assertSame('pending', $request->fresh()->status);
        $this->post(route('employees.changes.reject', $request), ['reason' => '600111222'])
            ->assertSessionHasErrors('reason');
        $this->assertSame('pending', $request->fresh()->status);

        $this->get(route('employees.changes.confirm', $request))->assertOk()->assertSee('Confirmar aprobación');
        $this->post(route('employees.changes.approve', $request))
            ->assertRedirect(route('employees.changes.show', $request))
            ->assertSessionHas('status', 'Solicitud aprobada correctamente');
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame('600111222', $this->employee->fresh()->phone);
        $this->assertNotNull($request->fresh()->employee_notified_at);
        Mail::assertSent(EmployeeChangeDecidedMail::class, function (EmployeeChangeDecidedMail $mail) {
            $html = $mail->render();

            return str_contains($mail->statusUrl, 'https://localhost/mi/perfil/solicitudes')
                && str_contains($html, 'Aprobada')
                && ! str_contains($html, '600111222')
                && ! str_contains($html, 'ana.lopez@example.test');
        });
        $this->post(route('employees.changes.approve', $request))->assertRedirect();
        $this->assertSame('approved', $request->fresh()->status);
        $this->get(route('employees.changes.show', $request))->assertSee('ya está resuelta');

        $second = $this->service()->submit($this->employeeUser, 'phone', '611222333');
        $this->flushSession();
        $this->actingAs($this->personalReviewer)->withSession(['company_id' => $companyId]);
        $this->followingRedirects()
            ->post(route('employees.changes.reject', $second), ['reason' => 'El dato no coincide con la documentación.'])
            ->assertOk()
            ->assertSee('Solicitud rechazada.')
            ->assertSee('bg-rose-50', false)
            ->assertDontSee('id="reject-dialog"', false);
        $this->assertSame('rejected', $second->fresh()->status);
        $this->assertSame('600111222', $this->employee->fresh()->phone);
        $this->assertAuditDoesNotLeak('employee_change.rejected');

        $this->personalReviewer->forceFill(['is_active' => false])->save();
        $this->storeReviewer->forceFill(['is_active' => false])->save();
        $self->forceFill(['is_active' => false])->save();
        $orphan = $this->service()->submit($this->employeeUser, 'email', 'nueva.contacto@example.test');
        $this->flushSession();
        $this->actingAs($this->admin)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.uncovered'))
            ->assertOk()
            ->assertSee('Falta un revisor autorizado')
            ->assertSee('Correo electrónico')
            ->assertSee('Revisor Propio')
            ->assertDontSee('nueva.contacto@example.test')
            ->assertDontSee('600333444');
        $this->flushSession();
        $this->actingAs($uniform)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.uncovered'))->assertForbidden();
        $this->assertSame('pending', $orphan->fresh()->status);
    }

    public function test_mail_failure_does_not_roll_back_or_log_the_value(): void
    {
        $leaked = false;
        Log::listen(function ($event) use (&$leaked) {
            $encoded = $event->message.json_encode($event->context);
            if (str_contains((string) $encoded, '600111222')) {
                $leaked = true;
            }
        });
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp'));
        $request = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $this->assertSame('pending', $request->fresh()->status);
        $approved = $this->service()->approve($this->personalReviewer, (int) $request->id);
        $this->assertSame('approved', $approved->fresh()->status);
        $this->assertNull($approved->fresh()->employee_notified_at);
        $this->assertSame('600111222', $this->employee->fresh()->phone);
        $this->assertFalse($leaked);
        $this->assertAuditDoesNotLeak('employee_change.approved');
    }

    public function test_sensitive_detail_stays_masked_until_revealed(): void
    {
        $request = $this->service()->submit($this->employeeUser, 'dni', 'X1234567L');
        $companyId = (int) $this->employee->company_id;
        $this->flushSession();
        $this->actingAs($this->personalReviewer)->withSession(['company_id' => $companyId]);

        $this->get(route('employees.changes.show', $request))
            ->assertOk()
            ->assertDontSee('X1234567L')
            ->assertDontSee('12345678Z')
            ->assertSee('Mostrar valores protegidos')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson(route('employees.changes.reveal', $request))
            ->assertOk()
            ->assertJsonPath('proposed', 'X1234567L')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_portal_approvals_reuse_the_same_service(): void
    {
        Mail::fake();
        $this->reviewerFicha($this->personalReviewer, 'Nuria Revisor');
        $this->reviewerFicha($this->storeReviewer, 'Leo Tienda');
        $phone = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $foreign = $this->foreignPortalUser();
        $foreignRequest = $this->service()->submit($foreign['user'], 'phone', '600222333');

        $this->flushSession();
        $this->actingAs($this->employeeUser)
            ->get(route('portal.perfil'))
            ->assertOk()
            ->assertDontSee('Solicitudes por aprobar');
        $this->flushSession();
        $this->actingAs($this->admin)
            ->get(route('portal.perfil'))
            ->assertForbidden();

        $this->flushSession();
        $this->actingAs($this->personalReviewer)
            ->get(route('portal.perfil'))
            ->assertOk()
            ->assertSee('Solicitudes por aprobar')
            ->assertSee('Revisa las solicitudes de tu equipo')
            ->assertSee('>1<', false);
        $this->get(route('portal.approvals.index'))
            ->assertOk()
            ->assertSee('Ana López')
            ->assertSee('Teléfono')
            ->assertDontSee('600111222')
            ->assertDontSee('Nuria Revisor')
            ->assertDontSee('Otra Persona')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('portal.approvals.show', ['change' => $foreignRequest->id, 'company_id' => $foreign['company']]))
            ->assertNotFound();

        $this->flushSession();
        $this->actingAs($this->storeReviewer)
            ->get(route('portal.approvals.show', $phone))
            ->assertOk()
            ->assertSee('Ana López')
            ->assertSee('600111222')
            ->assertSee('¿Quieres aprobar este cambio de Teléfono para Ana López?')
            ->assertSee('Cancelar')
            ->assertSee('Aprobar');
        $this->moveToStore($this->storeB);
        $this->get(route('portal.approvals.show', $phone))->assertNotFound();
        $this->get(route('portal.perfil'))
            ->assertOk()
            ->assertSee('Solicitudes por aprobar')
            ->assertSee('>0<', false);

        $this->flushSession();
        $this->actingAs($this->personalReviewer)
            ->get(route('portal.approvals.show', $phone))
            ->assertOk();
        $own = $this->service()->submit($this->personalReviewer, 'phone', '611000111');
        $this->get(route('portal.approvals.index'))
            ->assertOk()
            ->assertDontSee('Nuria Revisor');
        $this->get(route('portal.approvals.show', $own))->assertNotFound();

        $uniformRole = $this->role('uniformes', [
            EmployeeChangePermissions::UNIFORM_REVIEW => true,
            EmployeeChangePermissions::UNIFORM_COMPANY => true,
        ]);
        $uniform = $this->user((int) $this->personalReviewer->company_id, $uniformRole, 'uniforme', 'uniforme@example.test');
        $this->reviewerFicha($uniform, 'Iris Uniforme');
        $iban = 'ES9121000418450200051332';
        $bankRequest = $this->service()->submit($this->employeeUser, 'iban', $iban);
        $shirt = $this->service()->submit($this->employeeUser, 'shirt_size', 'L');
        $this->flushSession();
        $this->actingAs($uniform)
            ->get(route('portal.approvals.index'))
            ->assertOk()
            ->assertSee('Camiseta')
            ->assertDontSee('IBAN')
            ->assertDontSee($iban);
        $this->get(route('portal.approvals.show', $bankRequest))->assertNotFound();
        $this->get(route('portal.approvals.show', $shirt))->assertOk()->assertSee('Camiseta');

        $dni = $this->service()->submit($this->employeeUser, 'dni', 'X1234567L');
        $this->flushSession();
        $this->actingAs($this->personalReviewer)
            ->get(route('portal.approvals.show', $dni))
            ->assertOk()
            ->assertDontSee('X1234567L')
            ->assertDontSee('12345678Z')
            ->assertSee('Mostrar valores protegidos')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson(route('portal.approvals.reveal', $dni))
            ->assertOk()
            ->assertJsonPath('proposed', 'X1234567L')
            ->assertHeader('Cache-Control', 'no-store, private');

        $email = $this->service()->submit($this->employeeUser, 'email', 'ana.nueva@example.test');
        $this->employee->forceFill(['email' => 'ana.oficial@example.test'])->save();
        $this->post(route('portal.approvals.approve', $email))
            ->assertRedirect(route('portal.approvals.show', $email));
        $this->assertSame('pending', $email->fresh()->status);
        $this->assertSame('ana.oficial@example.test', $this->employee->fresh()->email);
        $this->get(route('portal.approvals.show', $email))
            ->assertOk()
            ->assertSee('Los datos oficiales han cambiado desde que se envió la solicitud.')
            ->assertDontSee('Confirmar aprobación');

        $this->post(route('portal.approvals.reject', $email), ['reason' => '   '])
            ->assertRedirect(route('portal.approvals.show', $email));
        $this->assertSame('pending', $email->fresh()->status);
        $this->post(route('portal.approvals.reject', $email), ['reason' => 'No corresponde'])
            ->assertRedirect(route('portal.approvals.show', $email));
        $this->assertSame('rejected', $email->fresh()->status);
        $this->assertSame('ana.oficial@example.test', $this->employee->fresh()->email);
        Mail::assertSent(EmployeeChangeDecidedMail::class, function (EmployeeChangeDecidedMail $mail) {
            $html = $mail->render();

            return str_contains($html, 'Rechazada')
                && str_contains($html, '/mi/perfil/solicitudes')
                && ! str_contains($html, 'No corresponde')
                && ! str_contains($html, 'ana.nueva@example.test');
        });

        $this->flushSession();
        $this->actingAs($uniform)
            ->post(route('portal.approvals.approve', $shirt))
            ->assertRedirect(route('portal.approvals.show', $shirt));
        $this->assertSame('approved', $shirt->fresh()->status);
        $this->assertSame('L', $this->employee->fresh()->shirt_size);
        Mail::assertSent(EmployeeChangeDecidedMail::class, 2);
    }

    public function test_baseline_keeps_the_original_value_without_rewriting_old_rows(): void
    {
        Mail::fake();
        $leaked = false;
        Log::listen(function ($event) use (&$leaked) {
            $encoded = json_encode($event);
            if (is_string($encoded) && (str_contains($encoded, '600000000') || str_contains($encoded, '600111222') || str_contains($encoded, '12345678Z'))) {
                $leaked = true;
            }
        });

        $column = collect(Schema::getColumns('employee_change_requests'))->firstWhere('name', 'baseline_encrypted');
        $this->assertIsArray($column);
        $this->assertTrue((bool) $column['nullable']);
        $migration = include database_path('migrations/2026_12_01_180000_add_baseline_encrypted_to_employee_change_requests.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('employee_change_requests', 'baseline_encrypted'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('employee_change_requests', 'baseline_encrypted'));
        $blueprint = new Blueprint('employee_change_requests', function (Blueprint $table) {
            $table->text('baseline_encrypted')->nullable();
        });
        $mysql = strtolower(implode("\n", $blueprint->toSql(DB::connection(), new MySqlGrammar)));
        $this->assertStringContainsString('baseline_encrypted', $mysql);
        $this->assertStringContainsString('null', $mysql);
        $this->assertStringNotContainsString('not null', $mysql);
        $source = strtolower(file_get_contents(database_path('migrations/2026_12_01_180000_add_baseline_encrypted_to_employee_change_requests.php')));
        $this->assertStringNotContainsString('db::table', $source);

        $crypto = app(EmployeeChangeCrypto::class);
        $presenter = app(EmployeeChangePresenter::class);
        $phone = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $this->assertTrue($this->service()->readBaseline($phone)['available']);
        $this->assertSame('600000000', $this->service()->readBaseline($phone)['value']);
        $this->assertSame('600111222', $this->service()->proposedValue($phone));
        $this->assertSame($crypto->hmac('phone', '600000000', 1), $phone->baseline_hmac);
        $this->assertStringNotContainsString('600000000', $phone->baseline_encrypted);
        $this->assertStringNotContainsString('600111222', $phone->proposed_encrypted);
        try {
            $crypto->decrypt(EmployeeChangeCrypto::VALUE, $phone->baseline_encrypted, 1, 'phone');
            $this->fail('baseline kind');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::KEYS, $exception->error);
        }
        $this->assertFalse($leaked);
        $this->assertAuditDoesNotLeak('employee_change.requested');

        $shirt = $this->service()->submit($this->employeeUser, 'shirt_size', 'L');
        $empty = $this->service()->readBaseline($shirt);
        $this->assertTrue($empty['available']);
        $this->assertNull($empty['value']);
        $this->assertSame('Sin dato', $presenter->baseline('shirt_size', true, $empty['value'], false));
        $this->assertSame('Valor anterior no disponible', $presenter->baseline('shirt_size', false, 'L', false));

        $address = $this->service()->submit($this->employeeUser, 'address', [
            'street' => 'Mayor 1',
            'postal_code' => '45001',
            'city' => 'Toledo',
        ]);
        $this->assertSame(
            ['street' => null, 'postal_code' => null, 'city' => null],
            $this->service()->readBaseline($address)['value']
        );
        $this->assertStringNotContainsString('Mayor', $address->baseline_encrypted);
        $this->assertStringNotContainsString('45001', $address->proposed_encrypted);

        $dni = $this->service()->submit($this->employeeUser, 'dni', 'X1234567L');
        $companyId = (int) $this->employee->company_id;
        $this->flushSession();
        $this->actingAs($this->personalReviewer)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.show', $dni))
            ->assertOk()
            ->assertSee('Valor al solicitar')
            ->assertSee('Valor solicitado')
            ->assertSee('Valor oficial actual')
            ->assertDontSee('X1234567L')
            ->assertDontSee('12345678Z')
            ->assertDontSee($dni->baseline_encrypted, false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson(route('employees.changes.reveal', $dni))
            ->assertOk()
            ->assertJsonPath('baseline', '12345678Z')
            ->assertJsonPath('proposed', 'X1234567L')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->reviewerFicha($this->personalReviewer, 'Nuria Revisor');
        $this->flushSession();
        $this->actingAs($this->personalReviewer);
        $this->get(route('portal.approvals.show', $dni))
            ->assertOk()
            ->assertDontSee('12345678Z')
            ->assertDontSee($dni->baseline_encrypted, false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson(route('portal.approvals.reveal', $dni))
            ->assertOk()
            ->assertJsonPath('baseline', '12345678Z')
            ->assertJsonPath('current', '12345678Z')
            ->assertHeader('Cache-Control', 'no-store, private');

        $iban = 'ES9121000418450200051332';
        $bankRequest = $this->service()->submit($this->employeeUser, 'iban', $iban);
        $this->get(route('portal.approvals.show', $bankRequest))->assertNotFound();
        $this->flushSession();
        $this->actingAs($this->bankReviewer)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.show', $bankRequest))
            ->assertOk()
            ->assertSee('Sin dato')
            ->assertDontSee($iban)
            ->assertDontSee($bankRequest->baseline_encrypted, false);

        $this->flushSession();
        $this->actingAs($this->personalReviewer)->withSession(['company_id' => $companyId]);
        $this->service()->approve($this->personalReviewer, (int) $phone->id);
        $this->get(route('employees.changes.show', $phone))
            ->assertOk()
            ->assertSeeInOrder(['Valor al solicitar', '600000000', 'Valor oficial actual', '600111222', 'Valor solicitado', '600111222']);
        $this->assertSame('600000000', $this->service()->readBaseline($phone->fresh())['value']);
        $this->assertSame('600111222', $this->employee->fresh()->phone);

        $email = $this->service()->submit($this->employeeUser, 'email', 'ana.nueva@example.test');
        $this->service()->reject($this->personalReviewer, (int) $email->id, 'No corresponde');
        $this->assertSame('ana.lopez@example.test', $this->service()->readBaseline($email->fresh())['value']);
        $this->assertSame('ana.lopez@example.test', $this->employee->fresh()->email);
        $this->assertSame('rejected', $email->fresh()->status);

        $second = $this->service()->submit($this->employeeUser, 'phone', '600333444');
        $this->employee->forceFill(['phone' => '600999888'])->save();
        try {
            $this->service()->approve($this->personalReviewer, (int) $second->id);
            $this->fail('conflict');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::CONFLICT, $exception->error);
        }
        $this->assertSame('600111222', $this->service()->readBaseline($second->fresh())['value']);
        $this->assertSame('pending', $second->fresh()->status);
        $this->assertSame('600999888', $this->employee->fresh()->phone);

        $birth = $this->service()->submit($this->employeeUser, 'birth_date', '1991-05-13');
        $birth->forceFill(['baseline_encrypted' => null])->save();
        $this->assertFalse($this->service()->readBaseline($birth->fresh())['available']);
        $this->get(route('employees.changes.show', $birth))
            ->assertOk()
            ->assertSee('id="baseline-value">Valor anterior no disponible', false)
            ->assertSee('id="proposed-value">13/05/1991', false);

        config(['employee_changes.cipher_key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
        $this->assertFalse($this->service()->readBaseline($shirt->fresh())['available']);
        try {
            $crypto->decrypt(EmployeeChangeCrypto::BASELINE, $shirt->baseline_encrypted, 1, 'shirt_size');
            $this->fail('wrong key');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::KEYS, $exception->error);
        }
        try {
            $this->service()->approve($this->personalReviewer, (int) $birth->id);
            $this->fail('wrong key');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::KEYS, $exception->error);
        }
        config(['employee_changes.cipher_key' => null]);
        try {
            $this->service()->approve($this->personalReviewer, (int) $birth->id);
            $this->fail('absent key');
        } catch (EmployeeChangeException $exception) {
            $this->assertSame(EmployeeChangeException::KEYS, $exception->error);
        }
        $this->assertNull($this->employee->fresh()->birth_date);
        $this->assertNull($this->employee->fresh()->shirt_size);
        $this->assertSame('pending', $birth->fresh()->status);
        $this->assertSame('pending', $shirt->fresh()->status);
    }

    private function reviewerFicha(User $user, string $name): Employee
    {
        return Employee::query()->create([
            'company_id' => $user->company_id,
            'full_name' => $name,
            'first_name' => $name,
            'last_name' => 'Ficha',
            'position' => 'Encargada',
            'hours' => 40,
            'start_date' => '2020-01-01',
            'user_id' => $user->id,
        ]);
    }

    public function test_detail_screen_covers_status_dialogs_conflict_and_sensitive_values(): void
    {
        $companyId = (int) $this->employee->company_id;
        $pending = $this->service()->submit($this->employeeUser, 'phone', '600111222');
        $approved = $this->service()->submit($this->employeeUser, 'email', 'ana.nueva@example.test');
        $this->service()->approve($this->personalReviewer, (int) $approved->id);
        $rejected = $this->service()->submit($this->employeeUser, 'birth_date', '1991-05-13');
        $this->service()->reject($this->personalReviewer, (int) $rejected->id, 'No coincide con la documentación.');
        $cancelled = $this->service()->submit($this->employeeUser, 'last_name', 'Norte');
        $this->service()->cancel($this->employeeUser, (int) $cancelled->id);
        $conflict = $this->service()->submit($this->employeeUser, 'address', [
            'street' => 'Mayor 1',
            'postal_code' => '45001',
            'city' => 'Toledo',
        ]);
        $this->employee->forceFill(['street' => 'Otra 9'])->save();
        $iban = 'ES9121000418450200051332';
        $bank = $this->service()->submit($this->employeeUser, 'iban', $iban);

        $this->flushSession();
        $this->actingAs($this->personalReviewer)->withSession(['company_id' => $companyId]);

        $this->get(route('employees.changes.show', $pending))
            ->assertOk()
            ->assertSee('Cambio de Teléfono')
            ->assertSee('Pendiente')
            ->assertSee('Ana López')
            ->assertSee('id="approve-dialog"', false)
            ->assertSee('¿Quieres aprobar el cambio de Teléfono de Ana López a 600111222?')
            ->assertSee('id="reject-dialog"', false)
            ->assertSee('name="reason"', false)
            ->assertSee('Confirmar rechazo')
            ->assertSee('Cancelar')
            ->assertSee(route('employees.changes.approve', $pending), false)
            ->assertDontSee('Los datos oficiales han cambiado desde que se envió la solicitud.');

        $this->get(route('employees.changes.show', $approved))
            ->assertOk()
            ->assertSee('Aprobada')
            ->assertSee('Cambio de Correo electrónico')
            ->assertDontSee('id="approve-dialog"', false)
            ->assertDontSee('name="reason"', false)
            ->assertDontSee('Rechazar');

        $this->get(route('employees.changes.show', $rejected))
            ->assertOk()
            ->assertSee('Rechazada')
            ->assertSee('Motivo del rechazo')
            ->assertSee('No coincide con la documentación.')
            ->assertDontSee('name="reason"', false)
            ->assertDontSee('Aprobar');

        $this->get(route('employees.changes.show', $cancelled))
            ->assertOk()
            ->assertSee('Cancelada')
            ->assertDontSee('Aprobar')
            ->assertDontSee('Rechazar')
            ->assertDontSee('Motivo del rechazo');

        $this->get(route('employees.changes.show', $conflict))
            ->assertOk()
            ->assertSee('Los datos oficiales han cambiado desde que se envió la solicitud.')
            ->assertSee('disabled', false)
            ->assertDontSee(route('employees.changes.approve', $conflict), false)
            ->assertDontSee('Confirmar aprobación')
            ->assertSee('Rechazar');

        $this->flushSession();
        $this->actingAs($this->manager)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.show', $rejected))->assertNotFound();

        $this->flushSession();
        $this->actingAs($this->bankReviewer)->withSession(['company_id' => $companyId]);
        $this->get(route('employees.changes.show', $bank))
            ->assertOk()
            ->assertSee('Mostrar valores protegidos')
            ->assertSee('¿Quieres aprobar el cambio de IBAN de Ana López a •••• 1332?')
            ->assertDontSee($iban)
            ->assertDontSee($bank->proposed_encrypted, false)
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->flushSession();
        $this->actingAs($this->personalReviewer)->withSession(['company_id' => $companyId]);
        $this->followingRedirects()
            ->post(route('employees.changes.approve', $pending))
            ->assertOk()
            ->assertSee('Solicitud aprobada correctamente')
            ->assertSee('role="status"', false)
            ->assertDontSee('Solicitud aprobada.')
            ->assertDontSee('id="approve-dialog"', false);
        $this->get(route('employees.changes.show', $pending))
            ->assertOk()
            ->assertDontSee('Solicitud aprobada correctamente');
        $this->assertSame('approved', $pending->fresh()->status);
    }

    private function service(): EmployeeChangeService
    {
        return app(EmployeeChangeService::class);
    }

    private function keys(): void
    {
        config([
            'employee_changes.version' => 1,
            'employee_changes.cipher_key' => 'base64:'.base64_encode(str_repeat('c', 32)),
            'employee_changes.lookup_key' => 'base64:'.base64_encode(str_repeat('d', 32)),
            'employee_changes.previous_version' => null,
            'employee_changes.previous_cipher_key' => null,
            'employee_changes.previous_lookup_key' => null,
        ]);
    }

    private function people(): void
    {
        $company = DB::table('companies')->insertGetId(['name' => 'Miramira', 'created_at' => now(), 'updated_at' => now()]);
        session(['company_id' => $company]);
        $portal = $this->role('portal_employee', []);
        $personal = $this->role('hr', [
            EmployeeChangePermissions::PERSONAL_REVIEW => true,
            EmployeeChangePermissions::PERSONAL_COMPANY => true,
        ]);
        $store = $this->role('lead', [EmployeeChangePermissions::PERSONAL_REVIEW => true]);
        $bank = $this->role('finance', [
            EmployeeChangePermissions::BANK_REVIEW => true,
            EmployeeChangePermissions::BANK_COMPANY => true,
            EmployeeChangePermissions::BANK_VIEW => true,
            EmployeeChangePermissions::BANK_EDIT => true,
            EmployeeChangePermissions::BANK_SCOPE => true,
        ]);
        $admin = $this->role('admin', ['edit' => true, 'admin.roles.edit' => true]);
        $manager = $this->role('manager', ['edit' => true, 'view' => true, 'hr.employees.edit' => true]);

        $this->employeeUser = $this->user($company, $portal, 'ana.lopez', 'acceso@example.test');
        $this->personalReviewer = $this->user($company, $personal, 'rrhh', 'rrhh@example.test');
        $this->storeReviewer = $this->user($company, $store, 'tienda', 'tienda@example.test');
        $this->bankReviewer = $this->user($company, $bank, 'finanzas', 'finanzas@example.test');
        $this->admin = $this->user($company, $admin, 'admin.local', 'admin@example.test');
        $this->manager = $this->user($company, $manager, 'encargada', 'encargada@example.test');

        $this->employee = Employee::query()->create([
            'company_id' => $company,
            'full_name' => 'Ana López',
            'first_name' => 'Ana',
            'last_name' => 'López',
            'email' => 'ana.lopez@example.test',
            'phone' => '600000000',
            'dni' => '12345678Z',
            'position' => 'Dependienta',
            'hours' => 40,
            'gross_salary' => 1800,
            'start_date' => '2020-01-01',
            'user_id' => $this->employeeUser->id,
        ]);
        $this->storeA = DB::table('stores')->insertGetId(['company_id' => $company, 'name' => 'A', 'created_at' => now(), 'updated_at' => now()]);
        $this->storeB = DB::table('stores')->insertGetId(['company_id' => $company, 'name' => 'B', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employee_store')->insert(['employee_id' => $this->employee->id, 'store_id' => $this->storeA, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_store')->insert(['user_id' => $this->storeReviewer->id, 'store_id' => $this->storeA, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('workforce_employee_pins')->insert([
            'employee_id' => $this->employee->id,
            'store_id' => $this->storeA,
            'pin_hash' => 'hash-fijo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function role(string $key, array $permissions): Role
    {
        return Role::query()->create([
            'key' => $key,
            'name' => $key,
            'level' => 3,
            'permissions' => $permissions,
        ]);
    }

    private function user(int $company, Role $role, string $username, string $email): User
    {
        return User::query()->create([
            'company_id' => $company,
            'username' => $username,
            'name' => $username,
            'email' => $email,
            'password' => 'Una-clave-de-prueba',
            'role_id' => $role->id,
            'is_active' => true,
            'activated_at' => now(),
        ]);
    }

    private function moveToStore(int $storeId): void
    {
        DB::table('employee_store')->where('employee_id', $this->employee->id)->delete();
        DB::table('employee_store')->insert([
            'employee_id' => $this->employee->id,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->employee = $this->employee->fresh();
    }

    /**
     * @return array{company: int, user: User, reviewer: User, employee: int}
     */
    private function foreignPortalUser(): array
    {
        $company = DB::table('companies')->insertGetId(['name' => 'Otra', 'created_at' => now(), 'updated_at' => now()]);
        $portal = Role::query()->where('key', 'portal_employee')->firstOrFail();
        $reviewerRole = $this->role('hr-otra', [
            EmployeeChangePermissions::PERSONAL_REVIEW => true,
            EmployeeChangePermissions::PERSONAL_COMPANY => true,
        ]);
        $user = $this->user($company, $portal, 'otra.portal', 'otra.portal@example.test');
        $reviewer = $this->user($company, $reviewerRole, 'otra.rrhh', 'otra.rrhh@example.test');
        $employee = Employee::withoutGlobalScopes()->create([
            'company_id' => $company,
            'full_name' => 'Otra Persona',
            'first_name' => 'Otra',
            'last_name' => 'Persona',
            'phone' => '600000000',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2020-01-01',
            'user_id' => $user->id,
        ]);

        return [
            'company' => $company,
            'user' => $user,
            'reviewer' => $reviewer,
            'employee' => (int) $employee->id,
        ];
    }

    private function otherCompanyEmployee(): Employee
    {
        $company = DB::table('companies')->insertGetId(['name' => 'Otra', 'created_at' => now(), 'updated_at' => now()]);

        return Employee::withoutGlobalScopes()->create([
            'company_id' => $company,
            'full_name' => 'Otra Persona',
            'first_name' => 'Otra',
            'last_name' => 'Persona',
            'position' => 'Dependienta',
            'user_id' => null,
        ]);
    }

    private function assertAuditDoesNotLeak(string $action): void
    {
        $log = WorkforceAuditLog::query()->where('action', $action)->latest('id')->first();
        $encoded = json_encode($log?->toArray());
        foreach (['600111222', '600000000', 'ana.lopez@example.test', '12345678Z', 'documentación', 'Mayor'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $encoded);
        }
        $this->assertSame($action, $log?->action);
        $this->assertNotNull($log?->created_at);
    }

    private function schema(): void
    {
        Schema::dropAllTables();
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('key');
            $table->string('name');
            $table->integer('level')->default(0);
            $table->json('permissions')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('username');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('activated_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('company_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('role_id');
            $table->json('permissions')->nullable();
            $table->timestamps();
        });
        Schema::create('company_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('full_name');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('dni')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('street')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('city')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('position')->nullable();
            $table->decimal('hours', 8, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('social_security')->nullable();
            $table->string('iban')->nullable();
            $table->decimal('gross_salary', 10, 2)->nullable();
            $table->decimal('net_salary', 10, 2)->nullable();
            $table->decimal('additional_hour_rate', 10, 2)->nullable();
            $table->string('shirt_size')->nullable();
            $table->string('blazer_size')->nullable();
            $table->string('pants_size')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('employee_store', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });
        Schema::create('user_store', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });
        Schema::create('workforce_employee_pins', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('store_id');
            $table->string('pin_hash');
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
        (include database_path('migrations/2026_12_01_150000_create_employee_change_requests_table.php'))->up();
        (include database_path('migrations/2026_12_01_180000_add_baseline_encrypted_to_employee_change_requests.php'))->up();
    }
}

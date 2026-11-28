<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\PunchExportService;
use App\Services\Workforce\PunchTimesheetPdf;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class PunchTimesheetExportTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Employee $employee;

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

        $role = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 90,
            'permissions' => [
                'hr.workforce_reports.export' => true,
                'hr.workforce_validations.view' => true,
                'hr.workforce_punches.view' => true,
            ],
        ]);

        $this->company = Company::create([
            'name' => 'Fintrax Demo SL',
            'cif' => 'B12345678',
        ]);
        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Establecimiento Centro',
            'slug' => 'centro',
        ]);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Ejemplo García',
            'dni' => '12345678Z',
            'social_security' => '281234567890',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employee->stores()->attach($this->store->id);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'export_admin',
            'name' => 'Export Admin',
            'email' => 'export-pdf@test.com',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->admin->setRelation('role', $role);
    }

    public function test_pdf_includes_employee_id_fields_and_only_validated_columns(): void
    {
        $opened = CarbonImmutable::parse('2026-11-10 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($opened, 8);
        $this->makeEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->makeEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        WorkforceWorkdayValidation::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-10',
            'workday_id' => $workday->id,
            'status' => ValidationStatus::RECONCILED,
            'match_status' => ValidationMatchStatus::MATCHED,
            'proposal_intervals' => [[
                'start' => $opened->utc()->toIso8601String(),
                'end' => $opened->addHours(8)->utc()->toIso8601String(),
                'source' => 'punched',
            ]],
            'proposal_breaks' => [['minutes' => 30]],
            'reconciled_by' => $this->admin->id,
            'reconciled_at' => now(),
        ]);

        $service = app(PunchExportService::class);
        $bundle = $service->buildPdfBundle(
            $this->store,
            CarbonImmutable::parse('2026-11-10', 'Europe/Madrid'),
            CarbonImmutable::parse('2026-11-10', 'Europe/Madrid'),
            [$this->employee->id],
        );

        $this->assertCount(1, $bundle['files']);
        $this->assertFalse($bundle['provisional']);
        $pdf = $bundle['files'][0]['content'];
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringNotContainsString('_PROVISIONAL', $bundle['files'][0]['name']);

        $this->assertStringContainsString('DATOS DE LA EMPRESA', $pdf);
        $this->assertStringContainsString('DATOS DEL EMPLEADO', $pdf);
        $this->assertStringContainsString('CIF/NIF', $pdf);
        $this->assertStringContainsString('B12345678', $pdf);
        $this->assertStringContainsString('DNI/NIE', $pdf);
        $this->assertStringContainsString('12345678Z', $pdf);
        $this->assertStringContainsString('281234567890', $pdf);
        $this->assertStringContainsString('Ana Ejemplo', $pdf);
        $periodLabel = @iconv('UTF-8', 'Windows-1252//TRANSLIT', 'Período: 10/11/2026');
        $this->assertNotFalse($periodLabel);
        $this->assertStringContainsString($periodLabel, $pdf);
        $this->assertStringContainsString('/F1 11.00 Tf', $pdf); // Helvetica-Bold 11 (período)
        $this->assertStringContainsString('Helvetica-Bold', $pdf);
        $totalLabel = @iconv('UTF-8', 'Windows-1252//TRANSLIT', 'Total del período');
        $this->assertNotFalse($totalLabel);
        $this->assertStringContainsString($totalLabel, $pdf);
        $this->assertStringContainsString('Entrada validada', $pdf);
        $this->assertStringContainsString('Salida validada', $pdf);
        $this->assertStringContainsString('Descanso validado', $pdf);
        $this->assertStringContainsString('Firma del empleado', $pdf);
        $this->assertStringContainsString('Firma del responsable', $pdf);

        $this->assertStringNotContainsString('Planificado', $pdf);
        $this->assertStringNotContainsString('Fichado', $pdf);
        $this->assertStringNotContainsString('Computable', $pdf);
        $this->assertStringNotContainsString('(punched)', $pdf);
        $this->assertStringNotContainsString('secuencia efectiva', $pdf);
        $this->assertStringNotContainsString('horas validadas confirmadas', $pdf);
        $this->assertStringNotContainsString('No constituye c', $pdf);
    }

    public function test_pdf_marks_provisional_when_day_not_reconciled(): void
    {
        $opened = CarbonImmutable::parse('2026-11-11 10:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($opened, 4);
        $this->makeEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->makeEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(4));

        $service = app(PunchExportService::class);
        $bundle = $service->buildPdfBundle(
            $this->store,
            CarbonImmutable::parse('2026-11-11', 'Europe/Madrid'),
            CarbonImmutable::parse('2026-11-11', 'Europe/Madrid'),
            [$this->employee->id],
        );

        $this->assertTrue($bundle['provisional']);
        $pdf = $bundle['files'][0]['content'];
        $this->assertStringContainsString('DOCUMENTO PROVISIONAL', $pdf);
        $this->assertStringContainsString('Pendiente', $pdf);
        $this->assertStringContainsString('_PROVISIONAL', $bundle['files'][0]['name']);
    }

    public function test_pdf_uses_no_informado_when_cif_dni_or_nss_missing(): void
    {
        $this->company->update(['cif' => null]);
        $this->employee->update(['dni' => null, 'social_security' => '']);

        $opened = CarbonImmutable::parse('2026-11-12 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($opened, 8);
        $this->makeEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->makeEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        WorkforceWorkdayValidation::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-12',
            'workday_id' => $workday->id,
            'status' => ValidationStatus::RECONCILED,
            'match_status' => ValidationMatchStatus::MATCHED,
            'proposal_intervals' => [[
                'start' => $opened->utc()->toIso8601String(),
                'end' => $opened->addHours(8)->utc()->toIso8601String(),
            ]],
            'reconciled_by' => $this->admin->id,
            'reconciled_at' => now(),
        ]);

        $bundle = app(PunchExportService::class)->buildPdfBundle(
            $this->store,
            CarbonImmutable::parse('2026-11-12', 'Europe/Madrid'),
            CarbonImmutable::parse('2026-11-12', 'Europe/Madrid'),
            [$this->employee->id],
        );

        $pdf = $bundle['files'][0]['content'];
        $this->assertStringContainsString('No informado', $pdf);
        $this->assertStringNotContainsString('12345678Z', $pdf);
        $this->assertStringNotContainsString('B12345678', $pdf);
        $this->assertGreaterThanOrEqual(3, substr_count($pdf, 'No informado'));
    }

    public function test_pdf_split_shift_renders_multiple_validated_intervals(): void
    {
        $pdf = new PunchTimesheetPdf([
            'company' => 'Fintrax Demo SL',
            'company_cif' => 'B12345678',
            'store' => 'Centro',
            'employee' => 'Ana Ejemplo García',
            'dni' => '12345678Z',
            'social_security' => '281234567890',
            'period' => '01/11/2026 – 30/11/2026',
            'issued_at' => '16/11/2026 12:00',
        ], [
            [
                'date' => '2026-11-10',
                'date_label' => '10/11/2026',
                'intervals' => [
                    ['entrada' => '10:00', 'salida' => '14:00'],
                    ['entrada' => '15:00', 'salida' => '19:00'],
                ],
                'break_label' => '60 min',
                'day_total_seconds' => 8 * 3600,
                'day_total_label' => '8:00',
                'provisional' => false,
            ],
        ], false);
        $pdf->render();
        $bytes = $pdf->Output('S');

        $this->assertStringContainsString('10:00', $bytes);
        $this->assertStringContainsString('14:00', $bytes);
        $this->assertStringContainsString('15:00', $bytes);
        $this->assertStringContainsString('19:00', $bytes);
        $this->assertStringContainsString('60 min', $bytes);
        $this->assertStringContainsString('8:00', $bytes);
        $this->assertStringNotContainsString('Planificado', $bytes);
    }

    public function test_csv_export_still_available(): void
    {
        $opened = CarbonImmutable::parse('2026-11-13 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($opened, 8);
        $this->makeEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->makeEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        $csv = app(PunchExportService::class)->buildCsv(
            $this->store,
            CarbonImmutable::parse('2026-11-13', 'Europe/Madrid'),
            CarbonImmutable::parse('2026-11-13', 'Europe/Madrid'),
            [$this->employee->id],
        );

        $this->assertStringContainsString('"empleado";"fecha";"planificado"', $csv);
        $this->assertStringContainsString('Ana Ejemplo García', $csv);
    }

    public function test_zip_bundle_for_multiple_employees(): void
    {
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Bruno Ficticio',
            'dni' => '87654321X',
            'social_security' => '289876543210',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $other->stores()->attach($this->store->id);

        foreach ([$this->employee, $other] as $emp) {
            $opened = CarbonImmutable::parse('2026-11-14 09:00:00', 'Europe/Madrid');
            $workday = WorkforceWorkday::create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $emp->id,
                'status' => WorkdayStatus::CLOSED,
                'timezone' => 'Europe/Madrid',
                'opened_at' => $opened,
                'closed_at' => $opened->addHours(8),
            ]);
            $this->makeEvent($workday, PunchType::CLOCK_IN, $opened);
            $this->makeEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));
        }

        $service = app(PunchExportService::class);
        $bundle = $service->buildPdfBundle(
            $this->store,
            CarbonImmutable::parse('2026-11-14', 'Europe/Madrid'),
            CarbonImmutable::parse('2026-11-14', 'Europe/Madrid'),
            [$this->employee->id, $other->id],
        );

        $this->assertCount(2, $bundle['files']);
        $zip = $service->zipFiles($bundle['files']);
        $this->assertNotSame('', $zip);
        $this->assertGreaterThan(100, strlen($zip));
    }

    private function makeClosedWorkday(CarbonImmutable $opened, int $hours): WorkforceWorkday
    {
        return WorkforceWorkday::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'timezone' => 'Europe/Madrid',
            'opened_at' => $opened,
            'closed_at' => $opened->addHours($hours),
        ]);
    }

    private function makeEvent(WorkforceWorkday $workday, string $type, CarbonImmutable $at): WorkforcePunchEvent
    {
        return WorkforcePunchEvent::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $workday->company_id,
            'store_id' => $workday->store_id,
            'employee_id' => $workday->employee_id,
            'workday_id' => $workday->id,
            'type' => $type,
            'source' => 'online',
            'sync_status' => PunchSyncStatus::ACCEPTED,
            'idempotency_key' => (string) Str::uuid(),
            'origin_recorded_at' => $at,
            'origin_timezone' => 'Europe/Madrid',
            'server_received_at' => $at,
            'server_accepted_at' => $at,
            'clock_anomaly' => false,
        ]);
    }
}

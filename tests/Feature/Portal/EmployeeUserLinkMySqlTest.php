<?php

namespace Tests\Feature\Portal;

use App\Portal\EmployeeUserLinkCheck;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Índice UNIQUE(company_id, user_id) contra un MySQL 8.4 desechable.
 *
 * Solo se ejecuta con un servidor aislado arrancado por scripts/mysql-isolated-employee-links.sh.
 * Exige socket local, base fintrax_isolated_* y un datadir temporal propio.
 * Nunca debe apuntar a producción ni a la base restaurada de staging.
 */
class EmployeeUserLinkMySqlTest extends TestCase
{
    private const MIGRATION = 'migrations/2026_11_28_210300_add_unique_employee_user_id_when_safe.php';

    protected function setUp(): void
    {
        parent::setUp();

        $socket = (string) getenv('FINTRAX_ISOLATED_MYSQL_SOCKET');
        $database = (string) getenv('FINTRAX_ISOLATED_MYSQL_DATABASE');
        if ($socket === '' || $database === '') {
            $this->markTestSkipped('MySQL aislado no configurado.');
        }
        if (! preg_match('/^fintrax_isolated_[a-z0-9_]+$/', $database) || ! str_contains($socket, 'fintrax-mysql-isolated')) {
            $this->fail('Solo se admite una base fintrax_isolated_* en un socket fintrax-mysql-isolated.');
        }

        config([
            'database.connections.mysql_isolated' => [
                'driver' => 'mysql',
                'unix_socket' => $socket,
                'host' => 'localhost',
                'database' => $database,
                'username' => 'root',
                'password' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
            ],
            'database.default' => 'mysql_isolated',
        ]);
        DB::purge('mysql_isolated');

        $server = DB::selectOne('select version() as version, @@datadir as datadir, database() as db');
        if (! str_starts_with($server->version, '8.4.') || ! str_contains($server->datadir, 'fintrax-mysql-isolated') || $server->db !== $database) {
            $this->fail('El servidor no es el MySQL 8.4 aislado esperado.');
        }

        Schema::dropIfExists('employees');
        Schema::dropIfExists('users');
        Schema::dropIfExists('companies');
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username');
        });
        $this->createEmployees(true);

        foreach ([1, 2, 3] as $id) {
            DB::table('companies')->insert(['id' => $id, 'name' => 'Empresa '.$id]);
        }
        foreach ([5, 6] as $id) {
            DB::table('users')->insert(['id' => $id, 'username' => 'u'.$id]);
        }
    }

    protected function tearDown(): void
    {
        if (config('database.default') === 'mysql_isolated') {
            Schema::dropIfExists('employees');
            Schema::dropIfExists('users');
            Schema::dropIfExists('companies');
        }

        parent::tearDown();
    }

    public function test_user_five_keeps_files_21_and_28_and_the_index_rejects_same_company(): void
    {
        $this->employee(21, 2, 5);
        $this->employee(28, 3, 5);
        $this->employee(30, 2, null);
        $this->employee(31, 2, null);
        $this->employee(32, null, 6);
        $before = $this->snapshot();

        $migration = include database_path(self::MIGRATION);
        $migration->up();

        $index = collect(DB::select("show index from employees where Key_name = 'employees_company_id_user_id_unique'"))
            ->sortBy('Seq_in_index')->values();
        $this->assertSame(['company_id', 'user_id'], $index->pluck('Column_name')->all());
        $this->assertSame([0, 0], $index->pluck('Non_unique')->map(fn ($v) => (int) $v)->all());
        $this->assertTrue(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertFalse(EmployeeUserLinkCheck::globalUniqueIndexExists());
        $this->assertSame($before, $this->snapshot());

        $this->assertDuplicateRejected(fn () => $this->employee(40, 2, 5));
        $this->assertDuplicateRejected(fn () => $this->employee(41, 3, 5, now()));

        $this->employee(42, 1, 5);
        $this->employee(43, 2, null);
        $this->employee(44, null, 6);
        $this->assertSame(2, DB::table('employees')->whereNull('company_id')->where('user_id', 6)->count());

        DB::table('employees')->where('id', 28)->update(['deleted_at' => now()]);
        $this->assertDuplicateRejected(fn () => $this->employee(45, 3, 5));

        $migration->down();
        $this->assertFalse(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertSame([21, 28, 42], DB::table('employees')->where('user_id', 5)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_migration_aborts_without_touching_rows_when_a_company_has_two_files_of_one_account(): void
    {
        $this->employee(21, 2, 5);
        $this->employee(28, 3, 5);
        $this->employee(29, 2, 5, now());
        $before = $this->snapshot();

        $migration = include database_path(self::MIGRATION);
        try {
            $migration->up();
            $this->fail('La migración debía abortar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No se ha modificado ningún dato', $e->getMessage());
            $this->assertStringContainsString('user_id 5 en empresa 2: fichas 21, 29', $e->getMessage());
        }

        $this->assertFalse(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_rollback_keeps_the_company_foreign_key_indexed_without_an_explicit_index(): void
    {
        Schema::drop('employees');
        $this->createEmployees(false);
        $this->employee(21, 2, 5);
        $this->employee(28, 3, 5);

        $migration = include database_path(self::MIGRATION);
        $migration->up();
        $migration->down();

        $this->assertFalse(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertTrue(collect(Schema::getIndexes('employees'))->contains(fn ($index) => $index['columns'][0] === 'company_id'));
        $this->assertSame(1, collect(Schema::getForeignKeys('employees'))->where('columns', ['company_id'])->count());

        $migration->up();
        $this->assertTrue(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertDuplicateRejected(fn () => $this->employee(40, 3, 5));
    }

    /**
     * Producción: foreignId + index('company_id') explícito (2026_02_04_000002) y FK de user_id.
     */
    private function createEmployees(bool $explicitCompanyIndex): void
    {
        Schema::create('employees', function (Blueprint $table) use ($explicitCompanyIndex) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies');
            if ($explicitCompanyIndex) {
                $table->index('company_id');
            }
            $table->string('full_name');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    private function employee(int $id, ?int $companyId, ?int $userId, $deletedAt = null): void
    {
        DB::table('employees')->insert([
            'id' => $id,
            'company_id' => $companyId,
            'full_name' => 'Ficha '.$id,
            'user_id' => $userId,
            'deleted_at' => $deletedAt,
        ]);
    }

    private function assertDuplicateRejected(callable $insert): void
    {
        try {
            $insert();
            $this->fail('MySQL debía rechazar la ficha duplicada.');
        } catch (QueryException $e) {
            $this->assertSame(1062, (int) ($e->errorInfo[1] ?? 0));
        }
    }

    private function snapshot(): array
    {
        return DB::table('employees')->orderBy('id')->get(['id', 'company_id', 'user_id', 'deleted_at'])
            ->map(fn ($row) => (array) $row)->all();
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workforce_employee_pins')) {
            return;
        }

        Schema::table('workforce_employee_pins', function (Blueprint $table) {
            if (! Schema::hasColumn('workforce_employee_pins', 'pin_encrypted')) {
                $table->text('pin_encrypted')->nullable()->after('pin_hash');
            }
            if (! Schema::hasColumn('workforce_employee_pins', 'pin_lookup')) {
                $table->char('pin_lookup', 64)->nullable()->after('pin_encrypted');
            }
            if (! Schema::hasColumn('workforce_employee_pins', 'pin_key_version')) {
                $table->unsignedSmallInteger('pin_key_version')->nullable()->after('pin_lookup');
            }
        });

        Schema::table('workforce_employee_pins', function (Blueprint $table) {
            $table->unique(['store_id', 'pin_lookup'], 'workforce_employee_pins_store_lookup_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('workforce_employee_pins')) {
            return;
        }

        Schema::table('workforce_employee_pins', function (Blueprint $table) {
            $table->dropUnique('workforce_employee_pins_store_lookup_unique');
        });

        Schema::table('workforce_employee_pins', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['pin_encrypted', 'pin_lookup', 'pin_key_version'],
                fn (string $column) => Schema::hasColumn('workforce_employee_pins', $column),
            ));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};

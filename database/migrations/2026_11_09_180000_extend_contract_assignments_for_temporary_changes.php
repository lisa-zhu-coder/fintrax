<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workforce_employee_contract_assignments')) {
            return;
        }

        Schema::table('workforce_employee_contract_assignments', function (Blueprint $table) {
            if (! Schema::hasColumn('workforce_employee_contract_assignments', 'assignment_kind')) {
                $table->string('assignment_kind', 20)->default('standard')->after('contract_profile_id');
            }
            if (! Schema::hasColumn('workforce_employee_contract_assignments', 'change_group')) {
                $table->uuid('change_group')->nullable()->after('assignment_kind');
                $table->index(['employee_id', 'change_group'], 'wf_emp_contract_assign_group_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('workforce_employee_contract_assignments')) {
            return;
        }

        Schema::table('workforce_employee_contract_assignments', function (Blueprint $table) {
            if (Schema::hasColumn('workforce_employee_contract_assignments', 'change_group')) {
                $table->dropIndex('wf_emp_contract_assign_group_idx');
                $table->dropColumn('change_group');
            }
            if (Schema::hasColumn('workforce_employee_contract_assignments', 'assignment_kind')) {
                $table->dropColumn('assignment_kind');
            }
        });
    }
};

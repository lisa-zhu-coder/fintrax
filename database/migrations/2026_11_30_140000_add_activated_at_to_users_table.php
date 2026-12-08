<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'activated_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('activated_at')->nullable();
            });
        }

        if (! Schema::hasColumn('users', 'must_change_password')) {
            return;
        }

        $roleId = DB::table('roles')->where('key', 'portal_employee')->value('id');
        if ($roleId === null) {
            return;
        }

        DB::table('users')
            ->where('role_id', $roleId)
            ->where('must_change_password', false)
            ->whereNull('activated_at')
            ->update(['activated_at' => now()]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'activated_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('activated_at');
            });
        }
    }
};

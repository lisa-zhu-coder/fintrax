<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        $exists = DB::table('roles')->where('key', 'portal_employee')->exists();
        if ($exists) {
            return;
        }

        DB::table('roles')->insert([
            'key' => 'portal_employee',
            'name' => 'Portal empleada',
            'description' => 'Acceso exclusivo al portal móvil /mi. Sin backoffice ni módulos administrativos.',
            'level' => 5,
            'permissions' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        $roleId = DB::table('roles')->where('key', 'portal_employee')->value('id');
        if (! $roleId) {
            return;
        }

        $inUse = DB::table('users')->where('role_id', $roleId)->exists();
        if ($inUse) {
            return;
        }

        DB::table('roles')->where('id', $roleId)->delete();
    }
};

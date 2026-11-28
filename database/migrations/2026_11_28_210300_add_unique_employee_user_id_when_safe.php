<?php

use App\Portal\EmployeeUserLinkCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        EmployeeUserLinkCheck::addUniqueIndex();
    }

    public function down(): void
    {
        if (! EmployeeUserLinkCheck::uniqueIndexExists()) {
            return;
        }

        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['user_id']);
        });
    }
};

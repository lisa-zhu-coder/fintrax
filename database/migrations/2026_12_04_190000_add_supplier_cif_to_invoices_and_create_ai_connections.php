<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('supplier_cif', 32)->nullable()->after('supplier_name');
        });

        Schema::create('ai_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('provider');
            $table->string('model');
            $table->text('api_key')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();

            $table->unique('company_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_connections');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('supplier_cif');
        });
    }
};

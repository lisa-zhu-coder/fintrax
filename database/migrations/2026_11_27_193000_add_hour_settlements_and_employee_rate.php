<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employees') && ! Schema::hasColumn('employees', 'additional_hour_rate')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->decimal('additional_hour_rate', 10, 2)->nullable()->after('net_salary');
            });
        }

        if (! Schema::hasTable('workforce_hour_settlements')) {
            Schema::create('workforce_hour_settlements', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('employee_id')->index()->constrained('employees')->restrictOnDelete();
                $table->unsignedBigInteger('store_id')->nullable()->index();
                $table->unsignedInteger('seconds');
                $table->decimal('hourly_rate', 10, 2);
                $table->decimal('amount', 10, 2);
                $table->string('payment_method', 16);
                $table->date('paid_on');
                $table->unsignedBigInteger('financial_entry_id')->nullable()->unique();
                $table->unsignedBigInteger('cash_wallet_id')->nullable()->index();
                $table->unsignedBigInteger('bank_account_id')->nullable()->index();
                $table->string('idempotency_key', 80);
                $table->string('request_hash', 64);
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('actor_user_id')->nullable()->index();
                $table->timestamps();
                $table->unique(['company_id', 'idempotency_key'], 'wf_hour_settlements_idempotency');
            });
        }

        if (! Schema::hasTable('workforce_hour_settlement_lines')) {
            Schema::create('workforce_hour_settlement_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('settlement_id')->index()->constrained('workforce_hour_settlements')->cascadeOnDelete();
                $table->unsignedBigInteger('decision_id')->index();
                $table->unsignedInteger('seconds');
                $table->string('origin', 32);
                $table->unsignedBigInteger('labor_period_id')->nullable()->index();
                $table->string('period_key', 16)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_hour_settlement_lines');
        Schema::dropIfExists('workforce_hour_settlements');

        if (Schema::hasTable('employees') && Schema::hasColumn('employees', 'additional_hour_rate')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->dropColumn('additional_hour_rate');
            });
        }
    }
};

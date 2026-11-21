<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_profiles') && ! Schema::hasColumn('payroll_profiles', 'payment_method')) {
            Schema::table('payroll_profiles', function (Blueprint $table): void {
                $table->string('payment_method', 8)->default('bank');
                $table->string('bank_name', 120)->nullable();
                $table->string('account_name', 160)->nullable();
                $table->text('account_number')->nullable();
            });
        }

        if (Schema::hasTable('payroll_runs') && ! Schema::hasColumn('payroll_runs', 'journal_id')) {
            Schema::table('payroll_runs', function (Blueprint $table): void {
                $table->unsignedBigInteger('journal_id')->nullable();
                $table->unsignedBigInteger('payment_journal_id')->nullable();
            });
        }

        if (! Schema::hasTable('payroll_settings')) {
            Schema::create('payroll_settings', function (Blueprint $table): void {
                $table->id();
                $table->uuid('tenant_id')->unique();
                $table->unsignedBigInteger('expense_account_id')->nullable();
                $table->unsignedBigInteger('net_pay_account_id')->nullable();
                $table->unsignedBigInteger('deductions_account_id')->nullable();
                $table->unsignedBigInteger('employer_expense_account_id')->nullable();
                $table->unsignedBigInteger('employer_payable_account_id')->nullable();
                $table->unsignedBigInteger('bank_account_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_settings');
        if (Schema::hasColumn('payroll_runs', 'journal_id')) {
            Schema::table('payroll_runs', function (Blueprint $table): void {
                $table->dropColumn(['journal_id', 'payment_journal_id']);
            });
        }
        if (Schema::hasColumn('payroll_profiles', 'payment_method')) {
            Schema::table('payroll_profiles', function (Blueprint $table): void {
                $table->dropColumn(['payment_method', 'bank_name', 'account_name', 'account_number']);
            });
        }
    }
};

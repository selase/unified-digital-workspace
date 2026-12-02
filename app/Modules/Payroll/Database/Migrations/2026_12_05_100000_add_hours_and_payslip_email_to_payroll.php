<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_run_line_items') && ! Schema::hasColumn('payroll_run_line_items', 'minutes')) {
            Schema::table('payroll_run_line_items', function (Blueprint $table): void {
                $table->unsignedInteger('minutes')->nullable();
            });
        }

        if (Schema::hasTable('payroll_run_lines') && ! Schema::hasColumn('payroll_run_lines', 'payslip_emailed_at')) {
            Schema::table('payroll_run_lines', function (Blueprint $table): void {
                $table->timestamp('payslip_emailed_at')->nullable();
            });
        }

        if (Schema::hasTable('payroll_settings') && ! Schema::hasColumn('payroll_settings', 'email_payslips')) {
            Schema::table('payroll_settings', function (Blueprint $table): void {
                $table->boolean('email_payslips')->default(true);
            });
        }
    }

    public function down(): void
    {
        //
    }
};

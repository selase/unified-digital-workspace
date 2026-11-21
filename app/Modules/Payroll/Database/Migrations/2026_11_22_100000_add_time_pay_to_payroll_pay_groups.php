<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_pay_groups') && ! Schema::hasColumn('payroll_pay_groups', 'basis')) {
            Schema::table('payroll_pay_groups', function (Blueprint $table): void {
                $table->string('basis', 16)->default('salaried');
                $table->unsignedInteger('overtime_after_minutes')->nullable();
                $table->unsignedInteger('overtime_rate')->default(15000);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payroll_pay_groups', 'basis')) {
            Schema::table('payroll_pay_groups', function (Blueprint $table): void {
                $table->dropColumn(['basis', 'overtime_after_minutes', 'overtime_rate']);
            });
        }
    }
};

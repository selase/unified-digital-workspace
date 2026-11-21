<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payroll_pay_groups')) {
            Schema::create('payroll_pay_groups', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('name', 120);
                $table->string('currency', 3)->default('GHS');
                $table->string('rule_pack', 32)->default('manual');
                $table->boolean('separate_approver')->default(true);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'name']);
            });
        }

        if (! Schema::hasTable('payroll_items')) {
            Schema::create('payroll_items', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('code', 32);
                $table->string('name', 120);
                $table->string('kind', 24);
                $table->string('calc', 16)->default('fixed');
                $table->string('base', 16)->default('basic');
                $table->bigInteger('value')->default(0);
                $table->boolean('is_taxable')->default(true);
                $table->boolean('is_pensionable')->default(false);
                $table->boolean('auto_apply')->default(false);
                $table->unsignedBigInteger('pay_group_id')->nullable()->index();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'code']);
            });
        }

        if (! Schema::hasTable('payroll_profiles')) {
            Schema::create('payroll_profiles', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('employee_id');
                $table->unsignedBigInteger('pay_group_id')->index();
                $table->bigInteger('basic_override')->nullable();
                $table->bigInteger('hourly_rate')->nullable();
                $table->boolean('is_payable')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'employee_id']);
            });
        }

        if (! Schema::hasTable('payroll_employee_items')) {
            Schema::create('payroll_employee_items', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->unsignedBigInteger('item_id');
                $table->bigInteger('value')->nullable();
                $table->date('effective_from')->nullable();
                $table->date('effective_to')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('payroll_runs')) {
            Schema::create('payroll_runs', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('pay_group_id')->index();
                $table->string('kind', 16)->default('regular');
                $table->unsignedBigInteger('adjusts_run_id')->nullable();
                $table->date('period_start');
                $table->date('period_end');
                $table->date('pay_date');
                $table->string('status', 16)->default('draft')->index();
                $table->string('currency', 3);
                $table->string('rule_pack', 32);
                $table->bigInteger('total_gross')->default(0);
                $table->bigInteger('total_deductions')->default(0);
                $table->bigInteger('total_net')->default(0);
                $table->bigInteger('total_employer')->default(0);
                $table->uuid('created_by')->nullable();
                $table->uuid('calculated_by')->nullable();
                $table->timestamp('calculated_at')->nullable();
                $table->uuid('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('locked_at')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'pay_group_id', 'period_start']);
            });
        }

        if (! Schema::hasTable('payroll_run_lines')) {
            Schema::create('payroll_run_lines', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('run_id')->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->string('employee_name');
                $table->string('employee_staff_id', 64)->nullable();
                $table->bigInteger('gross')->default(0);
                $table->bigInteger('deductions')->default(0);
                $table->bigInteger('net')->default(0);
                $table->bigInteger('employer')->default(0);
                $table->string('warning')->nullable();
                $table->timestamps();

                $table->unique(['run_id', 'employee_id']);
            });
        }

        if (! Schema::hasTable('payroll_run_line_items')) {
            Schema::create('payroll_run_line_items', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('line_id')->index();
                $table->string('code', 32);
                $table->string('name', 120);
                $table->string('kind', 24);
                $table->string('source', 16);
                $table->bigInteger('amount');
                $table->boolean('is_taxable')->default(false);
                $table->boolean('is_pensionable')->default(false);
            });
        }

        if (! Schema::hasTable('payroll_adjustments')) {
            Schema::create('payroll_adjustments', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('run_id')->index();
                $table->unsignedBigInteger('employee_id');
                $table->string('name', 120);
                $table->string('kind', 24);
                $table->bigInteger('amount');
                $table->boolean('is_taxable')->default(true);
                $table->uuid('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('payroll_run_events')) {
            Schema::create('payroll_run_events', function (Blueprint $table): void {
                $table->id();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('run_id')->index();
                $table->uuid('actor_id')->nullable();
                $table->string('action', 32);
                $table->string('detail')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        foreach (['payroll_run_events', 'payroll_adjustments', 'payroll_run_line_items', 'payroll_run_lines', 'payroll_runs', 'payroll_employee_items', 'payroll_profiles', 'payroll_items', 'payroll_pay_groups'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

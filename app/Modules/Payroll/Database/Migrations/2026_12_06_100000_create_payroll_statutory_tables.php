<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payroll_tax_tables')) {
            Schema::create('payroll_tax_tables', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('code', 24)->default('TAX');
                $table->string('name');
                $table->string('period', 12);
                $table->date('effective_from');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('payroll_tax_bands')) {
            Schema::create('payroll_tax_bands', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('table_id')->index();
                $table->unsignedSmallInteger('position');
                $table->unsignedBigInteger('width')->nullable();
                $table->unsignedSmallInteger('rate_bp');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('payroll_contribution_rules')) {
            Schema::create('payroll_contribution_rules', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('code', 24);
                $table->string('name');
                $table->string('party', 10);
                $table->unsignedSmallInteger('rate_bp');
                $table->string('base', 12);
                $table->unsignedBigInteger('ceiling')->nullable();
                $table->boolean('pre_tax')->default(false);
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['tenant_id', 'code']);
            });
        }
    }

    public function down(): void
    {
        foreach (['payroll_contribution_rules', 'payroll_tax_bands', 'payroll_tax_tables'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

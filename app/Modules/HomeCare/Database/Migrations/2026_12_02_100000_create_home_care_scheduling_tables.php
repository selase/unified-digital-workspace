<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hc_settings')) {
            Schema::create('hc_settings', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->unique();
                $table->string('timezone', 64)->nullable();
                $table->unsignedInteger('weekly_overtime_minutes')->nullable()->default(2400);
                $table->unsignedSmallInteger('window_weeks')->default(8);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hc_skills')) {
            Schema::create('hc_skills', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('name');
                $table->timestamps();

                $table->unique(['tenant_id', 'name']);
            });
        }

        if (! Schema::hasTable('hc_visit_types')) {
            Schema::create('hc_visit_types', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('name');
                $table->unsignedSmallInteger('default_minutes')->default(60);
                $table->unsignedBigInteger('required_skill_id')->nullable();
                $table->unsignedBigInteger('required_credential_type_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'name']);
            });
        }

        if (! Schema::hasTable('hc_caregivers')) {
            Schema::create('hc_caregivers', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('employee_id');
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'employee_id']);
            });
        }

        if (! Schema::hasTable('hc_employee_skills')) {
            Schema::create('hc_employee_skills', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('employee_id');
                $table->unsignedBigInteger('skill_id');
                $table->timestamps();

                $table->unique(['employee_id', 'skill_id']);
            });
        }

        if (! Schema::hasTable('hc_availability')) {
            Schema::create('hc_availability', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->unsignedTinyInteger('weekday');
                $table->time('starts_at');
                $table->time('ends_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hc_availability_exceptions')) {
            Schema::create('hc_availability_exceptions', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->date('on_date');
                $table->boolean('is_available')->default(false);
                $table->time('starts_at')->nullable();
                $table->time('ends_at')->nullable();
                $table->string('reason')->nullable();
                $table->timestamps();

                $table->index(['employee_id', 'on_date']);
            });
        }

        if (! Schema::hasTable('hc_client_preferences')) {
            Schema::create('hc_client_preferences', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedBigInteger('employee_id');
                $table->string('kind', 12);
                $table->timestamps();

                $table->unique(['client_id', 'employee_id']);
            });
        }

        if (! Schema::hasTable('hc_client_scheduling')) {
            Schema::create('hc_client_scheduling', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('client_id')->unique();
                $table->string('preferred_caregiver_gender', 16)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hc_visit_templates')) {
            Schema::create('hc_visit_templates', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedBigInteger('visit_type_id');
                $table->json('weekdays');
                $table->time('starts_at');
                $table->unsignedSmallInteger('duration_minutes');
                $table->unsignedTinyInteger('interval_weeks')->default(1);
                $table->date('starts_on');
                $table->date('ends_on')->nullable();
                $table->unsignedBigInteger('default_employee_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->date('generated_until')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hc_visits')) {
            Schema::create('hc_visits', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedBigInteger('visit_type_id');
                $table->unsignedBigInteger('template_id')->nullable();
                $table->date('original_local_date')->nullable();
                $table->timestamp('starts_at');
                $table->timestamp('ends_at');
                $table->string('status', 12)->default('open');
                $table->unsignedBigInteger('employee_id')->nullable();
                $table->boolean('edited_by_hand')->default(false);
                $table->boolean('differs_from_template')->default(false);
                $table->text('needs_attention')->nullable();
                $table->string('cancel_reason', 32)->nullable();
                $table->uuid('cancelled_by')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('care_plan_id')->nullable();
                $table->json('override_warnings')->nullable();
                $table->text('override_reason')->nullable();
                $table->uuid('overridden_by')->nullable();
                $table->timestamp('overridden_at')->nullable();
                $table->boolean('entered_late')->default(false);
                $table->timestamps();

                $table->unique(['template_id', 'original_local_date']);
                $table->index(['tenant_id', 'starts_at']);
                $table->index(['employee_id', 'starts_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['hc_visits', 'hc_visit_templates', 'hc_client_scheduling', 'hc_client_preferences', 'hc_availability_exceptions', 'hc_availability', 'hc_employee_skills', 'hc_caregivers', 'hc_visit_types', 'hc_skills', 'hc_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

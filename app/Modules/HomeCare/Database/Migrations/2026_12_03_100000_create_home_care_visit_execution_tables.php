<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hc_settings') && ! Schema::hasColumn('hc_settings', 'location_mode')) {
            Schema::table('hc_settings', function (Blueprint $table): void {
                $table->string('location_mode', 12)->default('off');
                $table->unsignedSmallInteger('late_after_minutes')->default(15);
                $table->unsignedSmallInteger('missed_after_minutes')->default(60);
                $table->unsignedSmallInteger('duration_tolerance_percent')->default(20);
                $table->unsignedSmallInteger('early_checkin_minutes')->default(30);
                $table->unsignedSmallInteger('checkout_grace_minutes')->default(30);
                $table->unsignedSmallInteger('location_retention_days')->default(365);
            });
        }

        if (Schema::hasTable('hc_visits') && ! Schema::hasColumn('hc_visits', 'outcome')) {
            Schema::table('hc_visits', function (Blueprint $table): void {
                $table->string('outcome', 16)->nullable()->index();
                $table->timestamp('checked_in_at')->nullable();
                $table->timestamp('checked_out_at')->nullable();
                $table->decimal('check_in_lat', 10, 7)->nullable();
                $table->decimal('check_in_lng', 10, 7)->nullable();
                $table->unsignedInteger('check_in_accuracy_m')->nullable();
                $table->decimal('check_out_lat', 10, 7)->nullable();
                $table->decimal('check_out_lng', 10, 7)->nullable();
                $table->unsignedInteger('check_out_accuracy_m')->nullable();
                $table->boolean('recorded_offline')->default(false);
                $table->string('not_delivered_reason', 24)->nullable();
                $table->text('care_note')->nullable();
                $table->unsignedInteger('worked_minutes')->nullable();
                $table->unsignedInteger('approved_minutes')->nullable();
                $table->string('review_status', 16)->nullable()->index();
                $table->json('review_reasons')->nullable();
                $table->uuid('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_note')->nullable();
                $table->timestamp('late_alerted_at')->nullable();
                $table->timestamp('missed_alerted_at')->nullable();
                $table->timestamp('unclosed_alerted_at')->nullable();
                $table->boolean('manual_entry')->default(false);
            });
        }

        if (! Schema::hasTable('hc_visit_tasks')) {
            Schema::create('hc_visit_tasks', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('visit_id')->index();
                $table->unsignedBigInteger('plan_task_id')->nullable();
                $table->string('category', 24)->nullable();
                $table->string('title');
                $table->text('instructions')->nullable();
                $table->boolean('done')->default(false);
                $table->text('note')->nullable();
                $table->timestamp('done_at')->nullable();
                $table->timestamps();

                $table->unique(['visit_id', 'plan_task_id']);
            });
        }

        if (! Schema::hasTable('hc_visit_incidents')) {
            Schema::create('hc_visit_incidents', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('visit_id')->index();
                $table->string('kind', 24);
                $table->text('note');
                $table->timestamp('reported_at');
                $table->unsignedBigInteger('reported_by_employee_id');
                $table->string('status', 14)->default('open')->index();
                $table->uuid('acknowledged_by')->nullable();
                $table->timestamp('acknowledged_at')->nullable();
                $table->text('resolution_note')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hc_visit_events')) {
            Schema::create('hc_visit_events', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('visit_id')->nullable()->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->string('client_event_id', 64);
                $table->string('kind', 16);
                $table->timestamp('occurred_at');
                $table->timestamp('received_at');
                $table->string('source', 8)->default('online');
                $table->json('payload')->nullable();
                $table->boolean('accepted')->default(true)->index();
                $table->string('message')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'client_event_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['hc_visit_events', 'hc_visit_incidents', 'hc_visit_tasks'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

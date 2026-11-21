<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hc_clients')) {
            Schema::create('hc_clients', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('beneficiary_id');
                $table->string('address_line1')->nullable();
                $table->string('address_line2')->nullable();
                $table->string('area')->nullable();
                $table->string('city')->nullable();
                $table->text('directions')->nullable();
                $table->text('access_instructions')->nullable();
                $table->string('language', 64)->nullable();
                $table->text('care_needs')->nullable();
                $table->json('hazards')->nullable();
                $table->string('status', 16)->default('enquiry')->index();
                $table->timestamps();

                $table->unique(['tenant_id', 'beneficiary_id']);
            });
        }

        if (! Schema::hasTable('hc_contacts')) {
            Schema::create('hc_contacts', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('client_id')->index();
                $table->string('name');
                $table->string('relationship', 80)->nullable();
                $table->string('phone', 64)->nullable();
                $table->string('email')->nullable();
                $table->boolean('is_emergency')->default(false);
                $table->boolean('may_receive_updates')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hc_assessments')) {
            Schema::create('hc_assessments', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedInteger('version');
                $table->string('type', 16)->default('initial');
                $table->date('assessed_on');
                $table->unsignedBigInteger('assessor_id')->nullable();
                $table->json('answers')->nullable();
                $table->text('summary')->nullable();
                $table->date('next_review_on')->nullable()->index();
                $table->timestamp('finalised_at')->nullable();
                $table->uuid('finalised_by')->nullable();
                $table->timestamps();

                $table->unique(['client_id', 'version']);
            });
        }

        if (! Schema::hasTable('hc_care_plans')) {
            Schema::create('hc_care_plans', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedInteger('version');
                $table->string('status', 16)->default('draft')->index();
                $table->text('goals')->nullable();
                $table->date('start_on')->nullable();
                $table->date('review_on')->nullable()->index();
                $table->uuid('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();

                $table->unique(['client_id', 'version']);
            });
        }

        if (! Schema::hasTable('hc_care_plan_tasks')) {
            Schema::create('hc_care_plan_tasks', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('plan_id')->index();
                $table->string('category', 24);
                $table->string('title');
                $table->text('instructions')->nullable();
                $table->string('frequency', 80)->default('Every visit');
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['hc_care_plan_tasks', 'hc_care_plans', 'hc_assessments', 'hc_contacts', 'hc_clients'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

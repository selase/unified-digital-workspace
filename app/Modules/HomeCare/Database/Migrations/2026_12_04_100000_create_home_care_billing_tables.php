<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hc_settings') && ! Schema::hasColumn('hc_settings', 'billing_increment_minutes')) {
            Schema::table('hc_settings', function (Blueprint $table): void {
                $table->unsignedSmallInteger('billing_increment_minutes')->default(1);
            });
        }

        if (! Schema::hasTable('hc_service_rates')) {
            Schema::create('hc_service_rates', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('visit_type_id')->index();
                $table->unsignedBigInteger('client_id')->nullable()->index();
                $table->string('unit', 8);
                $table->unsignedBigInteger('bill_rate');
                $table->date('effective_from');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hc_client_billing')) {
            Schema::create('hc_client_billing', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('client_id')->unique();
                $table->unsignedBigInteger('contact_id');
                $table->string('reference')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hc_visit_billing')) {
            Schema::create('hc_visit_billing', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('visit_id')->index();
                $table->unsignedBigInteger('invoice_id')->index();
                $table->unsignedBigInteger('rate_id')->nullable();
                $table->integer('quantity_thousandths');
                $table->unsignedBigInteger('unit_price');
                $table->bigInteger('amount');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['hc_visit_billing', 'hc_client_billing', 'hc_service_rates'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

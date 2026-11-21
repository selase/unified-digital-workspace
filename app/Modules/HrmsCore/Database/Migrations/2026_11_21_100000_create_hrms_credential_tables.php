<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hrms_credential_types')) {
            Schema::create('hrms_credential_types', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('name', 120);
                $table->string('category', 24)->default('licence');
                $table->boolean('requires_expiry')->default(true);
                $table->boolean('is_required')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'name']);
            });
        }

        if (! Schema::hasTable('hrms_employee_credentials')) {
            Schema::create('hrms_employee_credentials', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->unsignedBigInteger('credential_type_id')->index();
                $table->string('reference_number', 120)->nullable();
                $table->date('issued_on')->nullable();
                $table->date('expires_on')->nullable()->index();
                $table->string('document_path')->nullable();
                $table->string('document_name')->nullable();
                $table->uuid('verified_by')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'employee_id', 'credential_type_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hrms_employee_credentials');
        Schema::dropIfExists('hrms_credential_types');
    }
};

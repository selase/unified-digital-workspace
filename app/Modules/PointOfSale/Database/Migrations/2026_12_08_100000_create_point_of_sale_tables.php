<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_settings')) {
            Schema::create('pos_settings', function (Blueprint $table): void {
                $table->id();
                $table->uuid('tenant_id')->unique();
                $table->string('preset', 24)->default('shop');
                $table->json('features');
                $table->boolean('prices_include_tax')->default(true);
                $table->string('cash_rounding', 16)->default('none');
                $table->unsignedInteger('discount_limit_bp')->default(1000);
                $table->boolean('refunds_need_approval')->default(true);
                $table->text('receipt_header')->nullable();
                $table->text('receipt_footer')->nullable();
                $table->unsignedSmallInteger('receipt_width')->default(80);
                $table->boolean('auto_print')->default(false);
                $table->unsignedBigInteger('difference_alert')->default(1000);
                $table->json('accounts')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_registers')) {
            Schema::create('pos_registers', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('name', 80);
                $table->string('receipt_prefix', 12);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['tenant_id', 'name']);
            });
        }

        if (! Schema::hasTable('pos_shifts')) {
            Schema::create('pos_shifts', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
                $table->uuid('opened_by');
                $table->timestamp('opened_at');
                $table->bigInteger('opening_float')->default(0);
                $table->uuid('closed_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->bigInteger('counted_cash')->nullable();
                $table->bigInteger('expected_cash')->nullable();
                $table->bigInteger('difference')->nullable();
                $table->string('status', 12)->default('open')->index();
                $table->uuid('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->unsignedBigInteger('journal_id')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('difference_alerted_at')->nullable();
                $table->timestamp('open_alerted_at')->nullable();
                $table->timestamps();
            });
            DB::connection($this->getConnection())->statement("CREATE UNIQUE INDEX pos_shifts_one_open_per_register ON pos_shifts (register_id) WHERE status = 'open'");
        }

        if (! Schema::hasTable('pos_cash_movements')) {
            Schema::create('pos_cash_movements', function (Blueprint $table): void {
                $table->id();
                $table->uuid('tenant_id')->index();
                $table->foreignId('shift_id')->constrained('pos_shifts')->cascadeOnDelete();
                $table->string('kind', 12);
                $table->bigInteger('amount');
                $table->string('reason');
                $table->unsignedBigInteger('account_id')->nullable();
                $table->uuid('user_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_categories')) {
            Schema::create('pos_categories', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->string('name', 80);
                $table->string('colour', 16)->nullable();
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestamps();
                $table->unique(['tenant_id', 'name']);
            });
        }

        if (! Schema::hasTable('pos_items')) {
            Schema::create('pos_items', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->unsignedBigInteger('fin_item_id')->index();
                $table->bigInteger('shelf_price')->default(0);
                $table->foreignId('category_id')->nullable()->constrained('pos_categories')->nullOnDelete();
                $table->boolean('is_visible')->default(true);
                $table->unsignedSmallInteger('quick_key_position')->nullable();
                $table->boolean('sold_by_weight')->default(false);
                $table->boolean('prescription_only')->default(false);
                $table->string('image_path')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'fin_item_id']);
            });
        }

        if (! Schema::hasTable('pos_barcodes')) {
            Schema::create('pos_barcodes', function (Blueprint $table): void {
                $table->id();
                $table->uuid('tenant_id')->index();
                $table->foreignId('pos_item_id')->constrained('pos_items')->cascadeOnDelete();
                $table->string('code', 64);
                $table->timestamps();
                $table->unique(['tenant_id', 'code']);
            });
        }

        if (! Schema::hasTable('pos_sales')) {
            Schema::create('pos_sales', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
                $table->foreignId('shift_id')->constrained('pos_shifts')->restrictOnDelete();
                $table->string('number', 32);
                $table->string('status', 20)->index();
                $table->unsignedBigInteger('contact_id')->nullable();
                $table->uuid('cashier_id');
                $table->bigInteger('subtotal')->default(0);
                $table->bigInteger('discount_total')->default(0);
                $table->bigInteger('tax_total')->default(0);
                $table->bigInteger('tip')->default(0);
                $table->bigInteger('total')->default(0);
                $table->bigInteger('rounding')->default(0);
                $table->bigInteger('paid_total')->default(0);
                $table->bigInteger('change_given')->default(0);
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('voided_at')->nullable();
                $table->uuid('voided_by')->nullable();
                $table->string('void_reason')->nullable();
                $table->uuid('client_reference');
                $table->foreignId('refund_of_sale_id')->nullable()->constrained('pos_sales')->nullOnDelete();
                $table->uuid('approved_by')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'client_reference']);
                $table->unique(['tenant_id', 'number']);
            });
        }

        if (! Schema::hasTable('pos_sale_lines')) {
            Schema::create('pos_sale_lines', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('sale_id')->constrained('pos_sales')->cascadeOnDelete();
                $table->unsignedSmallInteger('position')->default(0);
                $table->unsignedBigInteger('pos_item_id')->nullable();
                $table->unsignedBigInteger('fin_item_id')->nullable();
                $table->string('description');
                $table->bigInteger('quantity_thousandths');
                $table->bigInteger('returned_thousandths')->default(0);
                $table->bigInteger('unit_price');
                $table->bigInteger('discount')->default(0);
                $table->unsignedBigInteger('tax_id')->nullable();
                $table->bigInteger('tax_amount')->default(0);
                $table->bigInteger('net_amount')->default(0);
                $table->bigInteger('line_total')->default(0);
                $table->unsignedBigInteger('income_account_id')->nullable();
                $table->unsignedBigInteger('return_of_line_id')->nullable();
                $table->boolean('restock')->default(true);
                $table->uuid('staff_member_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_payments')) {
            Schema::create('pos_payments', function (Blueprint $table): void {
                $table->id();
                $table->uuid('tenant_id')->index();
                $table->foreignId('sale_id')->constrained('pos_sales')->cascadeOnDelete();
                $table->string('method', 16);
                $table->bigInteger('amount');
                $table->bigInteger('tendered')->nullable();
                $table->string('reference', 120)->nullable();
                $table->string('status', 12)->default('paid');
                $table->string('gateway_reference', 120)->nullable()->unique();
                $table->string('phone', 32)->nullable();
                $table->string('provider', 8)->nullable();
                $table->uuid('received_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_held_baskets')) {
            Schema::create('pos_held_baskets', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->uuid('tenant_id')->index();
                $table->foreignId('register_id')->constrained('pos_registers')->cascadeOnDelete();
                $table->uuid('user_id');
                $table->string('label', 80);
                $table->json('payload');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_staff_pins')) {
            Schema::create('pos_staff_pins', function (Blueprint $table): void {
                $table->id();
                $table->uuid('tenant_id')->index();
                $table->uuid('user_id');
                $table->string('pin_hash');
                $table->unsignedSmallInteger('failed_attempts')->default(0);
                $table->timestamp('locked_until')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['pos_staff_pins', 'pos_held_baskets', 'pos_payments', 'pos_sale_lines', 'pos_sales', 'pos_barcodes', 'pos_items', 'pos_categories', 'pos_cash_movements', 'pos_shifts', 'pos_registers', 'pos_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

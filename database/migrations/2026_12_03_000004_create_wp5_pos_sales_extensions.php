<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('shift_number', 50);
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->decimal('expected_cash', 15, 2)->default(0);
            $table->decimal('closing_cash', 15, 2)->nullable();
            $table->decimal('cash_variance', 15, 2)->default(0);
            $table->decimal('total_sales', 15, 2)->default(0);
            $table->string('status', 30)->default('open');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['team_id', 'shift_number'], 'pos_shifts_team_number_unique');
            $table->index(['team_id', 'status']);
        });

        Schema::create('pos_cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('pos_shift_id')->constrained('pos_shifts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('movement_type', 30); // opening, sale_cash, cash_in, cash_out, refund
            $table->decimal('amount', 15, 2);
            $table->string('reason', 255)->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->timestamps();

            $table->index(['team_id', 'pos_shift_id']);
        });

        Schema::create('tax_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('code', 40);
            $table->decimal('rate_percentage', 6, 3)->default(0);
            $table->boolean('is_inclusive')->default(false);
            $table->boolean('is_default')->default(false);
            $table->string('mushak_category', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['team_id', 'code'], 'tax_rules_team_code_unique');
            $table->index(['team_id', 'is_active']);
        });

        Schema::create('sales_order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('pos_shift_id')->nullable()->constrained('pos_shifts')->nullOnDelete();
            $table->foreignId('financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $table->string('receipt_number', 50);
            $table->string('payment_method', 50);
            $table->decimal('amount', 15, 2);
            $table->string('reference', 100)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'receipt_number'], 'so_payments_team_receipt_unique');
            $table->index(['team_id', 'sales_order_id']);
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->foreignId('pos_shift_id')->nullable()->after('warehouse_id')->constrained('pos_shifts')->nullOnDelete();
            $table->foreignId('tax_rule_id')->nullable()->after('pos_shift_id')->constrained('tax_rules')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tax_rule_id');
            $table->dropConstrainedForeignId('pos_shift_id');
        });

        Schema::dropIfExists('sales_order_payments');
        Schema::dropIfExists('tax_rules');
        Schema::dropIfExists('pos_cash_movements');
        Schema::dropIfExists('pos_shifts');
    }
};

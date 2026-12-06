<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('posting_event', 80)->nullable()->after('reference_id');
            $table->foreignId('reversed_entry_id')->nullable()->after('is_posted')->constrained('journal_entries')->nullOnDelete();
            $table->string('reversal_reason', 255)->nullable()->after('reversed_entry_id');
            $table->string('party_type', 40)->nullable()->after('reversal_reason');
            $table->unsignedBigInteger('party_id')->nullable()->after('party_type');

            $table->index(['team_id', 'party_type', 'party_id'], 'je_team_party_idx');
            $table->unique(['team_id', 'reference_type', 'reference_id', 'posting_event'], 'je_idempotent_posting_uq');
        });

        Schema::create('accounting_vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('voucher_number', 50);
            $table->string('voucher_type', 30); // payment, receipt, contra
            $table->date('voucher_date');
            $table->foreignId('financial_account_id')->constrained('financial_accounts')->cascadeOnDelete();
            $table->foreignId('target_financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $table->foreignId('chart_of_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->string('counterparty_type', 40)->nullable(); // customer, supplier, employee, other
            $table->unsignedBigInteger('counterparty_id')->nullable();
            $table->string('payee_name')->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('reference_number', 100)->nullable();
            $table->string('narration', 500)->nullable();
            $table->string('status', 30)->default('posted');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'voucher_number']);
            $table->index(['team_id', 'voucher_type', 'voucher_date'], 'av_team_type_date_idx');
        });

        Schema::create('income_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('income_number', 50);
            $table->string('title');
            $table->string('income_category', 100)->nullable();
            $table->date('income_date');
            $table->decimal('amount', 14, 2);
            $table->foreignId('financial_account_id')->constrained('financial_accounts')->cascadeOnDelete();
            $table->foreignId('chart_of_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->string('payer_name')->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'income_number']);
            $table->index(['team_id', 'income_date'], 'ir_team_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('income_records');
        Schema::dropIfExists('accounting_vouchers');

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropUnique('je_idempotent_posting_uq');
            $table->dropIndex('je_team_party_idx');
            $table->dropForeign(['reversed_entry_id']);
            $table->dropColumn(['posting_event', 'reversed_entry_id', 'reversal_reason', 'party_type', 'party_id']);
        });
    }
};

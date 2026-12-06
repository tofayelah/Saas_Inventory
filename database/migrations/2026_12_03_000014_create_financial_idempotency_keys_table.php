<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive migration for tenant-scoped financial request idempotency (WP3 / C-03).
     * Preserves all historical vouchers, journal entries, and financial transactions.
     */
    public function up(): void
    {
        Schema::create('financial_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('operation_type', 80);
            $table->string('idempotency_key', 128);
            $table->string('request_hash', 64);
            $table->string('status', 30)->default('processing'); // processing, completed, failed
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('response_type', 20)->nullable(); // json, redirect
            $table->json('response_payload')->nullable();
            $table->string('reference_type', 120)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['team_id', 'operation_type', 'idempotency_key'], 'fik_team_op_key_uq');
            $table->index(['team_id', 'status', 'created_at'], 'fik_team_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_idempotency_keys');
    }
};

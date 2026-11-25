<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Creates tenant_settings table for tenant-scoped module and platform configuration.
     */
    public function up(): void
    {
        if (!Schema::hasTable('tenant_settings')) {
            Schema::create('tenant_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
                $table->string('module_code', 50)->default('core');
                $table->string('key', 100);
                $table->json('value')->nullable();
                $table->timestamps();

                $table->unique(['team_id', 'module_code', 'key'], 'uq_tenant_settings_team_module_key');
                $table->index(['team_id', 'module_code'], 'idx_tenant_settings_team_module');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_settings');
    }
};

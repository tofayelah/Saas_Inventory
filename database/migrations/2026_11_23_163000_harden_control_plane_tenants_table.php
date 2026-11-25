<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Non-destructive schema expansion of teams table for Control Plane Tenancy.
     * Preserves all existing team rows, relationships, and foreign keys.
     */
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            if (!Schema::hasColumn('teams', 'uuid')) {
                $table->uuid('uuid')->nullable()->after('id');
            }
            if (!Schema::hasColumn('teams', 'slug')) {
                $table->string('slug', 100)->nullable()->after('name');
            }
            if (!Schema::hasColumn('teams', 'database_type')) {
                $table->string('database_type', 30)->default('shared')->after('slug'); // 'shared', 'dedicated'
            }
            if (!Schema::hasColumn('teams', 'vat_bin')) {
                $table->string('vat_bin', 50)->nullable()->after('tax_id'); // Bangladesh VAT Registration / BIN
            }
            if (!Schema::hasColumn('teams', 'suspended_at')) {
                $table->timestamp('suspended_at')->nullable()->after('subscription_expires_at');
            }
            if (!Schema::hasColumn('teams', 'suspension_reason')) {
                $table->text('suspension_reason')->nullable()->after('suspended_at');
            }
            if (!Schema::hasColumn('teams', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('suspension_reason');
            }
        });

        // Backfill UUID and Slug for existing teams safely
        $teams = DB::table('teams')->select('id', 'name', 'uuid', 'slug')->get();
        foreach ($teams as $team) {
            $updates = [];
            if (empty($team->uuid)) {
                $updates['uuid'] = (string) Str::uuid();
            }
            if (empty($team->slug)) {
                $baseSlug = Str::slug($team->name ?: 'tenant');
                if (empty($baseSlug)) {
                    $baseSlug = 'tenant-' . $team->id;
                }
                $slug = $baseSlug;
                $counter = 1;
                while (DB::table('teams')->where('slug', $slug)->where('id', '!=', $team->id)->exists()) {
                    $slug = "{$baseSlug}-{$counter}";
                    $counter++;
                }
                $updates['slug'] = $slug;
            }

            if (!empty($updates)) {
                DB::table('teams')->where('id', $team->id)->update($updates);
            }
        }

        // Add unique constraints and performance indexes
        Schema::table('teams', function (Blueprint $table) {
            $table->unique('uuid', 'uq_teams_uuid');
            $table->unique('slug', 'uq_teams_slug');
            $table->index('database_type', 'idx_teams_database_type');
            $table->index('status', 'idx_teams_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // 1. Drop unique and performance indexes first
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS uq_teams_uuid;');
            DB::statement('DROP INDEX IF EXISTS uq_teams_slug;');
            DB::statement('DROP INDEX IF EXISTS idx_teams_database_type;');
            DB::statement('DROP INDEX IF EXISTS idx_teams_status;');
        } else {
            Schema::table('teams', function (Blueprint $table) {
                $table->dropUnique('uq_teams_uuid');
                $table->dropUnique('uq_teams_slug');
                $table->dropIndex('idx_teams_database_type');
                $table->dropIndex('idx_teams_status');
            });
        }

        // 2. Drop columns cleanly
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn([
                'uuid',
                'slug',
                'database_type',
                'vat_bin',
                'suspended_at',
                'suspension_reason',
                'cancelled_at',
            ]);
        });
    }
};

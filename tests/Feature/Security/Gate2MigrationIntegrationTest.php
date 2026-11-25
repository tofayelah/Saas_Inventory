<?php

namespace Tests\Feature\Security;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantLifecycleService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Gate2MigrationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected TenantLifecycleService $lifecycleService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lifecycleService = app(TenantLifecycleService::class);
    }

    /**
     * Requirement 1: Verify existing columns remain unchanged and new columns exist.
     */
    public function test_teams_table_structure_and_column_integrity(): void
    {
        $expectedColumns = [
            'id', 'user_id', 'name', 'personal_team', 'status',
            'uuid', 'slug', 'database_type', 'vat_bin',
            'suspended_at', 'suspension_reason', 'cancelled_at',
            'created_at', 'updated_at'
        ];

        foreach ($expectedColumns as $col) {
            $this->assertTrue(
                Schema::hasColumn('teams', $col),
                "Failed asserting that teams table has column [{$col}]."
            );
        }
    }

    /**
     * Requirement 1 & 4: Verify UUID and Slug generation and collision safety.
     */
    public function test_uuid_and_slug_generation_and_uniqueness(): void
    {
        $user = User::factory()->create();

        // Create 3 tenants with identical names to verify slug collision handling
        $tenant1 = Tenant::create([
            'user_id' => $user->id,
            'name' => 'Dhaka Enterprise',
            'personal_team' => false,
        ]);

        $tenant2 = Tenant::create([
            'user_id' => $user->id,
            'name' => 'Dhaka Enterprise',
            'personal_team' => false,
        ]);

        $tenant3 = Tenant::create([
            'user_id' => $user->id,
            'name' => 'Dhaka Enterprise',
            'personal_team' => false,
        ]);

        // Assert UUIDs are present and distinct
        $this->assertNotEmpty($tenant1->uuid);
        $this->assertNotEmpty($tenant2->uuid);
        $this->assertNotEmpty($tenant3->uuid);
        $this->assertNotEquals($tenant1->uuid, $tenant2->uuid);
        $this->assertNotEquals($tenant2->uuid, $tenant3->uuid);

        // Assert slugs are generated with collision suffix
        $this->assertEquals('dhaka-enterprise', $tenant1->slug);
        $this->assertEquals('dhaka-enterprise-1', $tenant2->slug);
        $this->assertEquals('dhaka-enterprise-2', $tenant3->slug);
    }

    /**
     * Requirement 1: Duplicate UUID rejected by unique constraint.
     */
    public function test_duplicate_uuid_throws_query_exception(): void
    {
        $user = User::factory()->create();

        $tenant1 = Tenant::create([
            'user_id' => $user->id,
            'name' => 'First Corp',
            'personal_team' => false,
        ]);

        $this->expectException(QueryException::class);
        DB::table('teams')->insert([
            'user_id' => $user->id,
            'name' => 'Duplicate UUID Test',
            'personal_team' => 0,
            'uuid' => $tenant1->uuid, // Duplicate UUID
            'slug' => 'unique-slug-test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Requirement 2: Verify tenant lifecycle persistence for all 5 states.
     */
    public function test_tenant_lifecycle_persistence_across_all_states(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_super_admin' => true]);

        // State 1: provisioning
        $tenant = $this->lifecycleService->provision([
            'user_id' => $user->id,
            'name' => 'Chittagong Shipping',
            'personal_team' => false,
        ]);

        $this->assertEquals('provisioning', DB::table('teams')->where('id', $tenant->id)->value('status'));
        $this->assertFalse($tenant->fresh()->canOperate());

        // State 2: active
        $this->lifecycleService->activate($tenant, $admin);
        $this->assertEquals('active', DB::table('teams')->where('id', $tenant->id)->value('status'));
        $this->assertTrue($tenant->fresh()->canOperate());

        // State 3: suspended
        $this->lifecycleService->suspend($tenant, 'Regulatory compliance freeze', $admin);
        $record = DB::table('teams')->where('id', $tenant->id)->first();
        $this->assertEquals('suspended', $record->status);
        $this->assertEquals('Regulatory compliance freeze', $record->suspension_reason);
        $this->assertNotNull($record->suspended_at);
        $this->assertFalse($tenant->fresh()->canOperate());

        // State 2 (Restored): reinstate
        $this->lifecycleService->reinstate($tenant, $admin);
        $record = DB::table('teams')->where('id', $tenant->id)->first();
        $this->assertEquals('active', $record->status);
        $this->assertNull($record->suspended_at);
        $this->assertNull($record->suspension_reason);
        $this->assertTrue($tenant->fresh()->canOperate());

        // State 4: cancelled
        $this->lifecycleService->cancel($tenant, 'Contract lapsed', $admin);
        $record = DB::table('teams')->where('id', $tenant->id)->first();
        $this->assertEquals('cancelled', $record->status);
        $this->assertEquals('Contract lapsed', $record->suspension_reason);
        $this->assertNotNull($record->cancelled_at);
        $this->assertFalse($tenant->fresh()->canOperate());

        // State 5: archived
        $this->lifecycleService->archive($tenant, $admin);
        $this->assertEquals('archived', DB::table('teams')->where('id', $tenant->id)->value('status'));
        $this->assertFalse($tenant->fresh()->canOperate());
    }

    /**
     * Requirement 3: Verify tenant_settings composite uniqueness.
     */
    public function test_tenant_settings_composite_uniqueness(): void
    {
        $user = User::factory()->create();
        $tenant = Tenant::create([
            'user_id' => $user->id,
            'name' => 'Rajshahi Silk Corp',
            'personal_team' => false,
        ]);

        DB::table('tenant_settings')->insert([
            'team_id' => $tenant->id,
            'module_code' => 'pos',
            'key' => 'receipt_printer',
            'value' => json_encode(['printer' => 'thermal_80mm']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Duplicate insert with same team_id + module_code + key must throw QueryException
        $this->expectException(QueryException::class);
        DB::table('tenant_settings')->insert([
            'team_id' => $tenant->id,
            'module_code' => 'pos',
            'key' => 'receipt_printer',
            'value' => json_encode(['printer' => 'laser_a4']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Requirement 4: Verify rollback behavior drops new columns and tables.
     */
    public function test_gate_2_migration_rollback_and_reapplication(): void
    {
        $this->assertTrue(Schema::hasTable('tenant_settings'));
        $this->assertTrue(Schema::hasColumn('teams', 'uuid'));

        // Rollback tenant_settings
        $migrationSettings = require database_path('migrations/2026_11_23_164000_create_tenant_settings_table.php');
        $migrationSettings->down();
        $this->assertFalse(Schema::hasTable('tenant_settings'));

        // Rollback teams hardening
        $migrationTeams = require database_path('migrations/2026_11_23_163000_harden_control_plane_tenants_table.php');
        $migrationTeams->down();
        $this->assertFalse(Schema::hasColumn('teams', 'uuid'));
        $this->assertFalse(Schema::hasColumn('teams', 'slug'));
        $this->assertTrue(Schema::hasTable('teams')); // Teams table itself remains!

        // Re-apply teams hardening
        $migrationTeams->up();
        $this->assertTrue(Schema::hasColumn('teams', 'uuid'));
        $this->assertTrue(Schema::hasColumn('teams', 'slug'));

        // Re-apply tenant_settings
        $migrationSettings->up();
        $this->assertTrue(Schema::hasTable('tenant_settings'));
    }
}

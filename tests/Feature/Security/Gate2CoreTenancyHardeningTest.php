<?php

namespace Tests\Feature\Security;

use App\Models\SecurityAuditLog;
use App\Models\Team;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\TenantContext;
use App\Services\TenantContextResolver;
use App\Services\TenantLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class Gate2CoreTenancyHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Team $team;
    protected TenantLifecycleService $lifecycleService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->withPersonalTeam()->create();
        $this->team = $this->user->personalTeam();
        $this->lifecycleService = app(TenantLifecycleService::class);
    }

    public function test_tenant_model_inherits_team_and_generates_uuid_and_slug(): void
    {
        $tenant = Tenant::create([
            'name' => 'Acme Corporation BD',
            'user_id' => $this->user->id,
            'personal_team' => false,
        ]);

        $this->assertNotEmpty($tenant->uuid);
        $this->assertNotEmpty($tenant->slug);
        $this->assertStringContainsString('acme-corporation-bd', $tenant->slug);
        $this->assertEquals('shared', $tenant->database_type);
        $this->assertTrue($tenant->isActive());
        $this->assertTrue($tenant->canOperate());
    }

    public function test_tenant_lifecycle_state_transitions(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        // 1. Provision
        $tenant = $this->lifecycleService->provision([
            'name' => 'Beta Logistics',
            'user_id' => $this->user->id,
            'personal_team' => false,
        ]);

        $this->assertEquals('provisioning', $tenant->status);
        $this->assertFalse($tenant->canOperate());

        // 2. Activate
        $this->lifecycleService->activate($tenant, $admin);
        $tenant->refresh();
        $this->assertEquals('active', $tenant->status);
        $this->assertTrue($tenant->canOperate());

        // 3. Suspend
        $this->lifecycleService->suspend($tenant, 'Non-payment of subscription dues', $admin);
        $tenant->refresh();
        $this->assertEquals('suspended', $tenant->status);
        $this->assertTrue($tenant->isSuspended());
        $this->assertFalse($tenant->canOperate());
        $this->assertEquals('Non-payment of subscription dues', $tenant->suspension_reason);
        $this->assertNotNull($tenant->suspended_at);

        // 4. Reinstate
        $this->lifecycleService->reinstate($tenant, $admin);
        $tenant->refresh();
        $this->assertEquals('active', $tenant->status);
        $this->assertNull($tenant->suspended_at);
        $this->assertTrue($tenant->canOperate());

        // 5. Cancel
        $this->lifecycleService->cancel($tenant, 'Customer requested contract termination', $admin);
        $tenant->refresh();
        $this->assertEquals('cancelled', $tenant->status);
        $this->assertTrue($tenant->isCancelled());
        $this->assertTrue($tenant->isSuspended()); // Cancelled is treated as suspended
        $this->assertFalse($tenant->canOperate());

        // 6. Archive
        $this->lifecycleService->archive($tenant, $admin);
        $tenant->refresh();
        $this->assertEquals('archived', $tenant->status);
        $this->assertTrue($tenant->isArchived());
        $this->assertFalse($tenant->canOperate());
    }

    public function test_suspended_and_cancelled_tenants_blocked_on_web(): void
    {
        $this->actingAs($this->user);

        // Active state permits dashboard view
        $response = $this->get('/dashboard');
        $response->assertStatus(200);

        // Suspend tenant
        $this->lifecycleService->suspend($this->team, 'Billing freeze');
        $this->team->refresh();
        $this->user->unsetRelation('currentTeam');

        $response = $this->get('/dashboard');
        $response->assertRedirect(route('tenant.suspended'));

        // Cancel tenant
        $this->lifecycleService->cancel($this->team, 'Terminated');
        $this->team->refresh();
        $this->user->unsetRelation('currentTeam');

        $response = $this->get('/dashboard');
        $response->assertRedirect(route('tenant.suspended'));
    }

    public function test_suspended_and_cancelled_tenants_blocked_on_api(): void
    {
        $token = $this->user->createTenantToken($this->team->id, 'test-token')->plainTextToken;

        // Active state permits API access
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/context');
        $response->assertStatus(200);

        // Suspend tenant
        $this->lifecycleService->suspend($this->team, 'Security compliance audit');
        $this->team->refresh();

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/context');
        $response->assertStatus(403);
        $response->assertJson(['error' => 'TenantSuspended']);

        // Cancel tenant
        $this->lifecycleService->cancel($this->team, 'Account closed');
        $this->team->refresh();

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/context');
        $response->assertStatus(403);
        $response->assertJson(['error' => 'TenantSuspended']);
    }

    public function test_tenant_context_resolver_refuses_suspended_or_cancelled_tenant(): void
    {
        $resolver = app(TenantContextResolver::class);
        $request = Request::create('/dashboard', 'GET');
        $request->setUserResolver(fn () => $this->user);

        // Active tenant resolves correctly
        $resolved = $resolver->resolve($request);
        $this->assertNotNull($resolved);
        $this->assertEquals($this->team->id, $resolved->id);

        // Suspend tenant
        $this->lifecycleService->suspend($this->team, 'Manual hold');
        $this->team->refresh();
        $this->user->unsetRelation('currentTeam');

        $resolved = $resolver->resolve($request);
        $this->assertNull($resolved);

        // Cancel tenant
        $this->lifecycleService->cancel($this->team, 'Contract end');
        $this->team->refresh();
        $this->user->unsetRelation('currentTeam');

        $resolved = $resolver->resolve($request);
        $this->assertNull($resolved);
    }

    public function test_tenant_settings_isolated_by_tenant(): void
    {
        $otherUser = User::factory()->withPersonalTeam()->create();
        $otherTeam = $otherUser->personalTeam();

        $context = app(TenantContext::class);

        // Tenant A sets setting
        $context->executeAsTenant($this->team, function () {
            TenantSetting::set('invoice_color', '#1E40AF', 'core');
            $this->assertEquals('#1E40AF', TenantSetting::get('invoice_color', null, 'core'));
        });

        // Tenant B reads setting - should be null
        $context->executeAsTenant($otherTeam, function () {
            $this->assertNull(TenantSetting::get('invoice_color', null, 'core'));
            TenantSetting::set('invoice_color', '#DC2626', 'core');
            $this->assertEquals('#DC2626', TenantSetting::get('invoice_color', null, 'core'));
        });

        // Tenant A reads again - should still be #1E40AF
        $context->executeAsTenant($this->team, function () {
            $this->assertEquals('#1E40AF', TenantSetting::get('invoice_color', null, 'core'));
        });
    }

    public function test_audit_log_captures_lifecycle_transitions(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->lifecycleService->suspend($this->team, 'Audit trial check', $admin);

        $log = SecurityAuditLog::where('target_team_id', $this->team->id)
            ->where('event_type', 'tenant_suspended')
            ->first();

        $this->assertNotNull($log);
        $this->assertEquals($admin->id, $log->user_id);
        $this->assertEquals('Audit trial check', $log->reason);
    }
}

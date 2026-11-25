<?php

namespace App\Services;

use App\Models\SecurityAuditLog;
use App\Models\Team;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class TenantLifecycleService
{
    /**
     * Resolve a Team/Tenant instance from ID or object.
     */
    protected function resolveTenant(Team|Tenant|int $tenant): Tenant
    {
        if (is_numeric($tenant)) {
            $resolved = Tenant::withoutGlobalScopes()->find($tenant);
            if (!$resolved) {
                throw new InvalidArgumentException("Tenant with ID [{$tenant}] does not exist.");
            }
            return $resolved;
        }

        if ($tenant instanceof Tenant) {
            return $tenant;
        }

        // If instance of Team, re-wrap into Tenant
        return Tenant::withoutGlobalScopes()->find($tenant->id);
    }

    /**
     * Provision a new tenant in provisioning state.
     */
    public function provision(array $attributes): Tenant
    {
        return DB::transaction(function () use ($attributes) {
            $attributes['status'] = $attributes['status'] ?? 'provisioning';
            $attributes['database_type'] = $attributes['database_type'] ?? 'shared';
            
            $tenant = Tenant::create($attributes);

            Log::info("TENANT_LIFECYCLE: Tenant provisioned", [
                'tenant_id' => $tenant->id,
                'name' => $tenant->name,
                'status' => $tenant->status,
            ]);

            return $tenant;
        });
    }

    /**
     * Activate a provisioned or reinstated tenant.
     */
    public function activate(Team|Tenant|int $tenant, ?User $actor = null): void
    {
        $tenantModel = $this->resolveTenant($tenant);

        DB::transaction(function () use ($tenantModel, $actor) {
            $previousStatus = $tenantModel->status;
            $tenantModel->status = 'active';
            $tenantModel->suspended_at = null;
            $tenantModel->suspension_reason = null;
            $tenantModel->cancelled_at = null;
            $tenantModel->save();

            $this->logTransition($tenantModel, 'tenant_activated', "Transitioned from [{$previousStatus}] to [active]", $actor);
        });
    }

    /**
     * Suspend an active tenant workspace.
     */
    public function suspend(Team|Tenant|int $tenant, string $reason, ?User $actor = null): void
    {
        $tenantModel = $this->resolveTenant($tenant);

        DB::transaction(function () use ($tenantModel, $reason, $actor) {
            $previousStatus = $tenantModel->status;
            $tenantModel->status = 'suspended';
            $tenantModel->suspended_at = now();
            $tenantModel->suspension_reason = $reason;
            $tenantModel->save();

            $this->logTransition($tenantModel, 'tenant_suspended', $reason, $actor, [
                'previous_status' => $previousStatus,
                'suspension_reason' => $reason,
                'suspended_at' => now()->toIso8601String(),
            ]);
        });
    }

    /**
     * Cancel a tenant organization subscription/contract.
     */
    public function cancel(Team|Tenant|int $tenant, string $reason, ?User $actor = null): void
    {
        $tenantModel = $this->resolveTenant($tenant);

        DB::transaction(function () use ($tenantModel, $reason, $actor) {
            $previousStatus = $tenantModel->status;
            $tenantModel->status = 'cancelled';
            $tenantModel->cancelled_at = now();
            $tenantModel->suspension_reason = $reason;
            $tenantModel->save();

            $this->logTransition($tenantModel, 'tenant_cancelled', $reason, $actor, [
                'previous_status' => $previousStatus,
                'cancellation_reason' => $reason,
                'cancelled_at' => now()->toIso8601String(),
            ]);
        });
    }

    /**
     * Reinstate a suspended or cancelled tenant back to active state.
     */
    public function reinstate(Team|Tenant|int $tenant, ?User $actor = null): void
    {
        $tenantModel = $this->resolveTenant($tenant);

        DB::transaction(function () use ($tenantModel, $actor) {
            $previousStatus = $tenantModel->status;
            $tenantModel->status = 'active';
            $tenantModel->suspended_at = null;
            $tenantModel->suspension_reason = null;
            $tenantModel->cancelled_at = null;
            $tenantModel->save();

            $this->logTransition($tenantModel, 'tenant_reinstated', "Reinstated from [{$previousStatus}] to [active]", $actor);
        });
    }

    /**
     * Archive a cancelled tenant.
     */
    public function archive(Team|Tenant|int $tenant, ?User $actor = null): void
    {
        $tenantModel = $this->resolveTenant($tenant);

        DB::transaction(function () use ($tenantModel, $actor) {
            $previousStatus = $tenantModel->status;
            $tenantModel->status = 'archived';
            $tenantModel->save();

            $this->logTransition($tenantModel, 'tenant_archived', "Archived from [{$previousStatus}]", $actor);
        });
    }

    /**
     * Record transition in SecurityAuditLog if user is present.
     */
    protected function logTransition(Tenant $tenant, string $eventType, string $reason, ?User $actor = null, array $extraContext = []): void
    {
        Log::info("TENANT_LIFECYCLE: {$eventType}", array_merge([
            'tenant_id' => $tenant->id,
            'name' => $tenant->name,
            'status' => $tenant->status,
            'actor_id' => $actor?->id,
            'reason' => $reason,
        ], $extraContext));

        if ($actor) {
            SecurityAuditLog::create([
                'user_id' => $actor->id,
                'target_team_id' => $tenant->id,
                'event_type' => $eventType,
                'reason' => $reason,
                'context' => array_merge([
                    'tenant_name' => $tenant->name,
                    'tenant_slug' => $tenant->slug,
                    'tenant_status' => $tenant->status,
                ], $extraContext),
                'created_at' => now(),
            ]);
        }
    }
}

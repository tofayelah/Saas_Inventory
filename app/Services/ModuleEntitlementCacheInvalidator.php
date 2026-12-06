<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class ModuleEntitlementCacheInvalidator
{
    public const KEY_PREFIX = 'module_entitlements';
    protected const VERSION_TTL_SECONDS = 2592000; // 30 days

    /**
     * Get the current global module registry cache version.
     */
    public function getRegistryVersion(): int
    {
        return (int) Cache::get($this->registryVersionKey(), 1);
    }

    /**
     * Get the current cache version for a specific subscription plan.
     */
    public function getPlanVersion(int $planId): int
    {
        return (int) Cache::get($this->planVersionKey($planId), 1);
    }

    /**
     * Get the current cache version for a specific tenant team.
     */
    public function getTeamVersion(int $teamId): int
    {
        return (int) Cache::get($this->teamVersionKey($teamId), 1);
    }

    /**
     * Build a deterministic, tenant-scoped composite cache key.
     */
    public function buildTeamCacheKey(int $teamId, int $planId): string
    {
        $regVer = $this->getRegistryVersion();
        $planVer = $this->getPlanVersion($planId);
        $teamVer = $this->getTeamVersion($teamId);

        return sprintf(
            '%s:t:%d:p:%d:rv:%d:pv:%d:tv:%d',
            self::KEY_PREFIX,
            $teamId,
            $planId,
            $regVer,
            $planVer,
            $teamVer
        );
    }

    /**
     * Invalidate cached entitlements globally across all tenants (e.g. kill switch change).
     */
    public function invalidateRegistry(): void
    {
        $this->bumpVersion($this->registryVersionKey());
    }

    /**
     * Invalidate cached entitlements for all tenants subscribed to a plan.
     */
    public function invalidatePlan(int $planId): void
    {
        if ($planId <= 0) {
            return;
        }

        $this->bumpVersion($this->planVersionKey($planId));
    }

    /**
     * Invalidate cached entitlements for a specific tenant team.
     */
    public function invalidateTeam(int $teamId): void
    {
        if ($teamId <= 0) {
            return;
        }

        $this->bumpVersion($this->teamVersionKey($teamId));
    }

    protected function registryVersionKey(): string
    {
        return self::KEY_PREFIX . ':reg_ver';
    }

    protected function planVersionKey(int $planId): string
    {
        return self::KEY_PREFIX . ':plan_ver:' . $planId;
    }

    protected function teamVersionKey(int $teamId): string
    {
        return self::KEY_PREFIX . ':team_ver:' . $teamId;
    }

    /**
     * Atomically bump a version counter without using cache tags or full cache flushes.
     */
    protected function bumpVersion(string $key): int
    {
        if (!Cache::has($key)) {
            Cache::add($key, 1, self::VERSION_TTL_SECONDS);
        }

        $next = Cache::increment($key);
        if ($next === false || $next === null) {
            $next = ((int) Cache::get($key, 1)) + 1;
            Cache::put($key, $next, self::VERSION_TTL_SECONDS);
        }

        return (int) $next;
    }
}

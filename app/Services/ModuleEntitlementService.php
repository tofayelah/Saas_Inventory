<?php

namespace App\Services;

use App\Models\Module;
use App\Models\Plan;
use App\Models\PlanModule;
use App\Models\Team;
use App\Models\TenantModuleOverride;
use App\Models\TenantSubscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

class ModuleEntitlementService
{
    public const DEFAULT_CACHE_TTL_SECONDS = 300;

    /**
     * Canonical InoManage ERP module codes.
     *
     * @var array<int, string>
     */
    public const CANONICAL_CODES = [
        'core',
        'pos',
        'crm',
        'inventory',
        'purchase',
        'accounting',
        'hrm',
        'warranties',
        'services',
        'projects',
        'reports',
    ];

    /**
     * Strictly approved legacy feature key -> canonical module mapping.
     * Only evaluated when a plan has ZERO rows in plan_modules.
     *
     * @var array<string, string>
     */
    public const LEGACY_FEATURE_MAP = [
        'pos_billing' => 'pos',
        'accounting' => 'accounting',
        'inventory_tracking' => 'inventory',
        'purchase_management' => 'purchase',
        'payroll' => 'hrm',
        'warranties_rma' => 'warranties',
        'service_workshop' => 'services',
        'projects_costing' => 'projects',
    ];

    public function __construct(
        protected ModuleEntitlementCacheInvalidator $invalidator
    ) {}

    /**
     * Evaluate whether a specific module is enabled for the given tenant team.
     */
    public function evaluate(Team $team, string $moduleCode): bool
    {
        if (!$this->isValidCanonicalCode($moduleCode)) {
            return false;
        }

        $effective = $this->getEffectiveModulesForTeam($team);

        return (bool) ($effective[$moduleCode] ?? false);
    }

    /**
     * Alias for evaluate().
     */
    public function isEnabled(Team $team, string $moduleCode): bool
    {
        return $this->evaluate($team, $moduleCode);
    }

    /**
     * Resolve and return the complete map of canonical module codes => bool for a team.
     *
     * @return array<string, bool>
     */
    public function getEffectiveModulesForTeam(Team $team): array
    {
        $teamId = (int) $team->id;
        if ($teamId <= 0) {
            return $this->allDeniedMap();
        }

        // Resolve subscription directly using canonical team_id to determine plan cache key cleanly
        $subscription = TenantSubscription::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->first();

        $planId = $subscription ? (int) $subscription->plan_id : 0;
        $cacheKey = $this->invalidator->buildTeamCacheKey($teamId, $planId);

        $snapshot = Cache::get($cacheKey);
        if (!is_array($snapshot) || ($snapshot['team_id'] ?? null) !== $teamId) {
            $snapshot = $this->buildTeamSnapshot($teamId, $subscription);
            $ttlSeconds = $this->computeBoundedTtlSeconds($snapshot);
            if ($ttlSeconds > 0) {
                Cache::put($cacheKey, $snapshot, $ttlSeconds);
            }
        }

        return $this->resolveMapFromSnapshot($snapshot);
    }

    /**
     * Build an uncached, batched snapshot of all module decisions for the given team.
     *
     * @return array<string, mixed>
     */
    protected function buildTeamSnapshot(int $teamId, ?TenantSubscription $subscription): array
    {
        $freshTeam = Team::withoutGlobalScopes()->find($teamId);
        $teamOperational = $freshTeam !== null && $freshTeam->canOperate();

        $plan = null;
        $subscriptionValid = false;
        $subscriptionExpiresAt = null;

        if ($subscription) {
            $subscriptionValid = $subscription->isActive();
            if ($subscriptionValid) {
                $targetExpiry = $subscription->status === 'trialing'
                    ? ($subscription->trial_ends_at ?: $subscription->ends_at)
                    : $subscription->ends_at;
                $subscriptionExpiresAt = $targetExpiry?->toIso8601String();
            }

            if ($subscription->plan_id) {
                $plan = Plan::find($subscription->plan_id);
                if (!$plan) {
                    $subscriptionValid = false;
                }
            } else {
                $subscriptionValid = false;
            }
        }

        $modulesByCode = Module::whereIn('code', self::CANONICAL_CODES)
            ->get()
            ->keyBy('code');

        $planModulesByModuleId = collect();
        $hasAnyPlanModuleRows = false;
        if ($plan) {
            $planModulesByModuleId = PlanModule::where('plan_id', $plan->id)
                ->get()
                ->keyBy('module_id');
            $hasAnyPlanModuleRows = $planModulesByModuleId->isNotEmpty();
        }

        $overridesByModuleId = TenantModuleOverride::where('team_id', $teamId)
            ->get()
            ->keyBy('module_id');

        $reverseLegacyMap = array_flip(self::LEGACY_FEATURE_MAP);
        $legacyFeatures = ($plan && is_array($plan->features)) ? $plan->features : null;

        $moduleEntries = [];

        foreach (self::CANONICAL_CODES as $code) {
            /** @var Module|null $module */
            $module = $modulesByCode->get($code);

            // Rule 1 & Rule 2: Unknown/unregistered or globally disabled modules fail closed
            if (!$module || !$module->is_active) {
                $moduleEntries[$code] = [
                    'active_in_registry' => false,
                    'is_core' => false,
                    'fallback_enabled' => false,
                    'has_override' => false,
                    'override_enabled' => false,
                    'override_expires_at' => null,
                ];
                continue;
            }

            $isCore = $code === 'core' || (bool) $module->is_core;

            // Rule 8 & Rule 9: Plan assignment or strict zero-row legacy fallback
            $fallbackEnabled = false;
            if ($isCore) {
                // Rule 3: Core cannot be disabled by missing plan assignment or override
                $fallbackEnabled = true;
            } elseif ($plan) {
                $planModule = $planModulesByModuleId->get($module->id);
                if ($planModule !== null) {
                    $fallbackEnabled = (bool) $planModule->is_enabled;
                } elseif (!$hasAnyPlanModuleRows && !empty($legacyFeatures)) {
                    $legacyKey = $reverseLegacyMap[$code] ?? null;
                    if ($legacyKey !== null && array_key_exists($legacyKey, $legacyFeatures)) {
                        $fallbackEnabled = (bool) $legacyFeatures[$legacyKey];
                    }
                }
            }

            // Rule 6 & Rule 7: Tenant override (non-core only; core cannot be disabled by override)
            $override = $overridesByModuleId->get($module->id);
            $hasOverride = false;
            $overrideEnabled = false;
            $overrideExpiresAt = null;

            if ($override !== null && !$isCore) {
                $hasOverride = true;
                $overrideEnabled = (bool) $override->is_enabled;
                $overrideExpiresAt = $override->expires_at?->toIso8601String();
            }

            $moduleEntries[$code] = [
                'active_in_registry' => true,
                'is_core' => $isCore,
                'fallback_enabled' => $fallbackEnabled,
                'has_override' => $hasOverride,
                'override_enabled' => $overrideEnabled,
                'override_expires_at' => $overrideExpiresAt,
            ];
        }

        return [
            'team_id' => $teamId,
            'team_operational' => $teamOperational,
            'subscription_valid' => $subscriptionValid,
            'subscription_expires_at' => $subscriptionExpiresAt,
            'modules' => $moduleEntries,
        ];
    }

    /**
     * Evaluate effective booleans from a cached or freshly built snapshot,
     * rechecking wall-clock expiry timestamps on every read.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, bool>
     */
    protected function resolveMapFromSnapshot(array $snapshot): array
    {
        $now = now();
        $teamOperational = (bool) ($snapshot['team_operational'] ?? false);
        $subscriptionValid = (bool) ($snapshot['subscription_valid'] ?? false);

        if ($subscriptionValid && !empty($snapshot['subscription_expires_at'])) {
            $subExpires = Carbon::parse($snapshot['subscription_expires_at']);
            if ($subExpires->lte($now)) {
                $subscriptionValid = false;
            }
        }

        $lifecycleAllowed = $teamOperational && $subscriptionValid;
        $resolved = [];

        foreach (self::CANONICAL_CODES as $code) {
            $entry = $snapshot['modules'][$code] ?? null;

            if (!$entry || empty($entry['active_in_registry']) || !$lifecycleAllowed) {
                $resolved[$code] = false;
                continue;
            }

            if (!empty($entry['is_core'])) {
                $resolved[$code] = true;
                continue;
            }

            if (!empty($entry['has_override'])) {
                $expiresAtRaw = $entry['override_expires_at'] ?? null;
                $isExpired = $expiresAtRaw !== null && Carbon::parse($expiresAtRaw)->lte($now);

                if (!$isExpired) {
                    $resolved[$code] = (bool) ($entry['override_enabled'] ?? false);
                    continue;
                }
            }

            $resolved[$code] = (bool) ($entry['fallback_enabled'] ?? false);
        }

        return $resolved;
    }

    /**
     * Cap cache TTL to the earliest future expiration timestamp across subscription and overrides.
     *
     * @param  array<string, mixed>  $snapshot
     */
    protected function computeBoundedTtlSeconds(array $snapshot): int
    {
        $now = now();
        $ttl = self::DEFAULT_CACHE_TTL_SECONDS;

        $candidateTimestamps = [];
        if (!empty($snapshot['subscription_expires_at'])) {
            $candidateTimestamps[] = $snapshot['subscription_expires_at'];
        }

        foreach (($snapshot['modules'] ?? []) as $entry) {
            if (!empty($entry['override_expires_at'])) {
                $candidateTimestamps[] = $entry['override_expires_at'];
            }
        }

        foreach ($candidateTimestamps as $isoTimestamp) {
            $target = Carbon::parse($isoTimestamp);
            if ($target->gt($now)) {
                $diff = (int) $now->diffInSeconds($target, false);
                if ($diff > 0 && $diff < $ttl) {
                    $ttl = $diff;
                }
            }
        }

        return max(1, $ttl);
    }

    protected function isValidCanonicalCode(string $moduleCode): bool
    {
        if ($moduleCode === '' || !preg_match('/^[a-z0-9_]{1,64}$/', $moduleCode)) {
            return false;
        }

        return in_array($moduleCode, self::CANONICAL_CODES, true);
    }

    /**
     * @return array<string, bool>
     */
    protected function allDeniedMap(): array
    {
        return array_fill_keys(self::CANONICAL_CODES, false);
    }
}

<?php

namespace App\Http\Middleware;

use App\Services\ModuleEntitlementService;
use App\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Narrowly scoped Stage C2 middleware for approved shared read-only product,
 * catalog, and barcode routes. Permits access only when an active tenant
 * workspace exists and is entitled to at least one approved dependent module.
 */
class EnsureSharedProductReadEntitled
{
    /**
     * Exact approved module codes permitted to read shared product/barcode endpoints.
     *
     * @var array<int, string>
     */
    public const APPROVED_MODULES = [
        'inventory',
        'pos',
        'purchase',
        'services',
        'warranties',
    ];

    public function __construct(
        protected TenantContext $tenantContext,
        protected ModuleEntitlementService $entitlementService
    ) {}

    /**
     * Enforce shared read entitlement strictly without Super Admin or generic wildcard bypass.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $this->tenantContext->getTenant();

        if (!$tenant) {
            return $this->deny($request);
        }

        $effective = $this->entitlementService->getEffectiveModulesForTeam($tenant);

        foreach (self::APPROVED_MODULES as $moduleCode) {
            if (!empty($effective[$moduleCode])) {
                return $next($request);
            }
        }

        return $this->deny($request);
    }

    protected function deny(Request $request): Response
    {
        if ($request->expectsJson() || $request->wantsJson() || $request->is('api/*')) {
            return response()->json([
                'error' => 'ModuleNotEntitled',
                'message' => 'Access to the requested module is not enabled for this workspace.',
            ], 403);
        }

        abort(403, 'Access to the requested module is not enabled for this workspace.');
    }
}

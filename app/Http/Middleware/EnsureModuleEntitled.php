<?php

namespace App\Http\Middleware;

use App\Services\ModuleEntitlementService;
use App\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureModuleEntitled
{
    public function __construct(
        protected TenantContext $tenantContext,
        protected ModuleEntitlementService $entitlementService
    ) {}

    /**
     * Enforce tenant-level module entitlement strictly without Super Admin bypass.
     */
    public function handle(Request $request, Closure $next, string $moduleCode): Response
    {
        $tenant = $this->tenantContext->getTenant();

        if (!$tenant || !$this->entitlementService->isEnabled($tenant, $moduleCode)) {
            if ($request->expectsJson() || $request->wantsJson() || $request->is('api/*')) {
                return response()->json([
                    'error' => 'ModuleNotEntitled',
                    'message' => 'Access to the requested module is not enabled for this workspace.',
                ], 403);
            }

            abort(403, 'Access to the requested module is not enabled for this workspace.');
        }

        return $next($request);
    }
}

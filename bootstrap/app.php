<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(
            prepend: [
                \App\Http\Middleware\SetTenantContext::class,
            ],
            append: [
                \App\Http\Middleware\SecurityHeaders::class,
                \App\Http\Middleware\CheckTenantStatus::class,
                \App\Http\Middleware\HandleInertiaRequests::class,
            ]
        );

        $middleware->api(prepend: [
            \App\Http\Middleware\SetTenantContext::class,
        ]);

        $middleware->priority([
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            'super_admin',
            \App\Http\Middleware\EnsureSuperAdmin::class,
            \App\Http\Middleware\SetTenantContext::class,
            \App\Http\Middleware\EnsureModuleEntitled::class,
            \App\Http\Middleware\EnsureSharedProductReadEntitled::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'sslcommerz/*',
        ]);

        $middleware->alias([
            'super_admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'module' => \App\Http\Middleware\EnsureModuleEntitled::class,
            'module.product_read' => \App\Http\Middleware\EnsureSharedProductReadEntitled::class,
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'tenant.api' => \App\Http\Middleware\EnsureTenantApiContext::class,
            'token.ability' => \App\Http\Middleware\CheckTenantTokenAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\App\Exceptions\IdempotencyConflictException $e, $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->errorCode,
                'operation_type' => $e->operationType,
            ], 409);
        });

        $exceptions->render(function (\App\Exceptions\InvalidIdempotencyKeyException $e, $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->reason,
                'errors' => [
                    'idempotency_key' => [$e->getMessage()],
                ],
            ], 422);
        });

        $exceptions->render(function (\Spatie\Permission\Exceptions\UnauthorizedException $e, $request) {
            if ($request->wantsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'Unauthorized. This action is unauthorized for your role in this tenant.',
                ], 403);
            }
            abort(403, 'Unauthorized. You do not have the required permissions for this action.');
        });
    })->create();

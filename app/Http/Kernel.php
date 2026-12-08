<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \App\Http\Middleware\AssignRequestId::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],

        'api' => [
            \App\Http\Middleware\LogFailedApiRequests::class,
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            'throttle:api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            // \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array<string, class-string|string>
     */
    protected $routeMiddleware = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'isAPIAdmin'=> \App\Http\Middleware\ApiAdminMiddleware::class,
        'isAPIVendor'=> \App\Http\Middleware\ApiVendorMiddleware::class,
        'isAPIaffiliator'=> \App\Http\Middleware\ApiAffiliatorMiddleware::class,
        'userOnline'=> \App\Http\Middleware\UserOnlineMiddleware::class,
        'isUser'=> \App\Http\Middleware\UserMiddleware::class,
        'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
        'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
        'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        'employee' => \App\Http\Middleware\VendorEmployeeMiddleware::class,
        'tenantAuth' => \App\Http\Middleware\TenantMiddleware::class,
        'preventCentralAccess' => \Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains::class,
        'initializeTenancy' => \Stancl\Tenancy\Middleware\InitializeTenancyByDomain::class,
        'initializeTenancyFromRoute' => \App\Http\Middleware\InitializeTenancyFromRoute::class,
        'initializeTenancyFromRequest' => \App\Http\Middleware\InitializeTenancyFromRequest::class,
        'identifyCentralTenant' => \App\Http\Middleware\IdentifyCentralTenant::class,
        'preventTenancyOnAdmin' => \App\Http\Middleware\PreventTenancyOnAdminRoutes::class,
        'adminDatabase' => \App\Http\Middleware\ForceAdminBaseDatabase::class,
        'adminAuth' => \App\Http\Middleware\SimpleSanctumMiddleware::class,
        'assign.request.id' => \App\Http\Middleware\AssignRequestId::class,
    ];
}

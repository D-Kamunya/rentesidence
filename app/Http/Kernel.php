<?php

namespace App\Http;

use App\Http\Middleware\Admin;
use App\Http\Middleware\CommonMiddleware;
use App\Http\Middleware\IsDemo;
use App\Http\Middleware\IsFrontend;
use App\Http\Middleware\Maintainer;
use App\Http\Middleware\Owner;
use App\Http\Middleware\TenancyMiddleware;
use App\Http\Middleware\Tenant;
use App\Http\Middleware\Affiliate;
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
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        \App\Http\Middleware\SecurityHeaders::class,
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
            \App\Http\Middleware\EnsureAccountOpen::class,
            \App\Http\Middleware\ForcePasswordChange::class,
            \App\Http\Middleware\DemoReadonly::class,
            \App\Http\Middleware\CaptureAffiliateReferral::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            'throttle:api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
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
        'academy.completed' => \App\Http\Middleware\EnsureAcademyCompleted::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'owner.active' => \App\Http\Middleware\CheckOwnerActive::class,
        'infra.standing' => \App\Http\Middleware\EnforceInfraStanding::class,
        'owner.standing' => \App\Http\Middleware\EnforceOwnerStanding::class,
        'terms.accepted' => \App\Http\Middleware\EnsureTermsAccepted::class,
        'admin' => Admin::class,
        'isDemo' => IsDemo::class,
        'owner' => Owner::class,
        'tenant' => Tenant::class,
        'tenant.owned' => \App\Http\Middleware\BlockOwnerlessTenant::class,
        'tenancy' => TenancyMiddleware::class,
        'maintainer' => Maintainer::class,
        'common' => CommonMiddleware::class,
        'isFrontend' => IsFrontend::class,
        'affiliate' => Affiliate::class,
        'finance_partner' => \App\Http\Middleware\FinancePartner::class,
    ];
}

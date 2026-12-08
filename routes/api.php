<?php

// Test route to verify API routes are working
Route::get( '/test-api', function () {
    return response()->json( [
        'message'   => 'API routes are working!',
        'timestamp' => now(),
    ] );
} );

use App\Http\Controllers\AamarpayController;
use App\Http\Controllers\PublicEpsController;
use App\Http\Controllers\PublicPathaoWebhookController;
use App\Http\Controllers\PublicRedxWebhookController;
use App\Http\Controllers\PublicSteadfastWebhookController;
use App\Http\Controllers\Tenant\AamarpayController as TenantAamarpayController;
use App\Http\Controllers\Tenant\UddoktaPayController as TenantUddoktaPayController;
use App\Http\Controllers\AdvertiseController;
use App\Http\Controllers\API\Admin\AdminAdvertiseController;
use App\Http\Controllers\API\Admin\TenantMaterialController;
use App\Http\Controllers\API\Admin\SupportBoxCategoryController;
use App\Http\Controllers\API\Affiliate\BankController;
use App\Http\Controllers\API\Affiliate\WithdrawController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\ConversationController;
use App\Http\Controllers\API\CouponListController;
use App\Http\Controllers\API\CouponRequestController;
use App\Http\Controllers\API\ForgotPasswordController;
use App\Http\Controllers\API\MessageController;
use App\Http\Controllers\API\ProfileDataController;
use App\Http\Controllers\API\RechargeController;
use App\Http\Controllers\API\ResetPasswordController;
use App\Http\Controllers\API\ServiceBuyStatusController;
use App\Http\Controllers\API\ServiceOrderController;
use App\Http\Controllers\API\ServiceRatingController;
use App\Http\Controllers\API\SubscriptionAlertController;
use App\Http\Controllers\API\SupportBoxCloseController;
use App\Http\Controllers\API\SupportBoxController;
use App\Http\Controllers\API\User\ContactController;
use App\Http\Controllers\API\User\ContactPageController;
use App\Http\Controllers\API\User\EmailSubscribeController;
use App\Http\Controllers\API\User\SettingsController;
use App\Http\Controllers\API\Vendor\OrderDeliveryController;
use App\Http\Controllers\API\Vendor\ServiceCategoryController;
use App\Http\Controllers\API\Vendor\VendorServiceController;
use App\Http\Controllers\BuySubscription;
use App\Http\Controllers\CountryController;
use App\Http\Controllers\CpanelController;
use App\Http\Controllers\DollerRateController;
use App\Http\Controllers\RenewController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\TenantPortalLoginController;
use App\Http\Controllers\TenantRegistrationController;
use App\Http\Controllers\TenantVerificationController;
use App\Http\Controllers\Tenant\AdvertiseController as TenantAdvertiseController;
use App\Http\Controllers\Tenant\CustomDomainController;
use App\Http\Controllers\Tenant\ProfileController as TenantProfileController;
use App\Http\Controllers\Tenant\ServiceController as TenantServiceController;
use App\Http\Controllers\Tenant\ServiceOrderController as TenantServiceOrderController;
use App\Http\Controllers\Tenant\SubscriptionPackageController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\HistoryController;

// Public EPS return completer (no auth) — credits then redirects to tenant dashboard
Route::match( ['get', 'post'], 'public/eps/complete', [PublicEpsController::class, 'complete'] );
// Background poller — completes payment instantly without artisan/cron
Route::match( ['get', 'post'], 'public/eps/poll-complete', [PublicEpsController::class, 'pollComplete'] );

// Pathao courier webhook (Pathao only) — delivered → order delivered, returned → order return
Route::post( 'public/pathao/webhook/{tenant?}', PublicPathaoWebhookController::class );
// Steadfast courier webhook — delivered → order delivered, cancelled → order return
Route::match( ['get', 'post'], 'public/steadfast/webhook/{tenant?}', PublicSteadfastWebhookController::class );
// RedX courier webhook — delivered → order delivered, returned → order return
Route::match( ['get', 'post'], 'public/redx/webhook/{tenant?}', PublicRedxWebhookController::class );
//register
Route::post( 'register', [AuthController::class, 'Register'] );
Route::post( 'verify', [AuthController::class, 'verify'] );
Route::post( 'resend/verify/code', [AuthController::class, 'resendVerifyCode'] );

//login
Route::post( 'login', [AuthController::class, 'login'] );
Route::post( 'logout', [AuthController::class, 'logout'] );

Route::post( 'forgot/password', [ForgotPasswordController::class, 'sendResetLinkEmail'] );
Route::post( 'password/reset', [ResetPasswordController::class, 'reset'] );
Route::middleware( [
    'adminDatabase',
    // 'auth:sanctum',
    'isUser',
    ] )->group( function () {

    Route::get( 'user/transition-history', [HistoryController::class, 'index'] );
    Route::resource( 'main-services', VendorServiceController::class );
    Route::get( 'main-service-count', [VendorServiceController::class, 'serviceCount'] );
    Route::get( 'service/orders', [VendorServiceController::class, 'serviceorders'] );
    Route::get( 'service/order-count', [VendorServiceController::class, 'serviceOrderCount'] );
    Route::post( 'service/status', [VendorServiceController::class, 'statusChange'] );

    Route::get( 'service/myorders/{id}', [VendorServiceController::class, 'singlemyorder'] );

    Route::get( 'service/orders/view/{id}', [VendorServiceController::class, 'ordersview'] );

    Route::get( 'service-category-subcategory', [VendorServiceController::class, 'categorysubcategory'] );
    Route::resource( 'service/delivery-to-customer', OrderDeliveryController::class );

    Route::resource( 'user/supportbox', SupportBoxController::class );
    Route::post( 'user/ticket-review', [SupportBoxController::class, 'review'] );
    Route::get( 'user/support-count', [SupportBoxController::class, 'supportCount'] );

    Route::post( 'user/ticket-replay', [SupportBoxController::class, 'supportreplay'] );
    Route::get( 'user/ticket-replay-count', [SupportBoxController::class, 'supportReplyCount'] );

    Route::apiResource( 'service/order', ServiceOrderController::class );
    Route::get( 'service-buy-count', [ServiceOrderController::class, 'serviceOrderCount'] );
    Route::post( 'service/order/status', [ServiceOrderController::class, 'status'] );
    // Route::apiResource('coupon-list', CouponUsedController::class);
    Route::get( 'user/all-ticket-category', [SupportBoxCategoryController::class, 'index'] );
    Route::get( 'user/ticket-category-to-problem/{id}', [SupportBoxCategoryController::class, 'ticketcategorytoproblem'] );

    // Route::get( 'buy/subscription/{id}', [BuySubscription::class, 'buy'] );
    // Route::post( 'apply/coupon', [BuySubscription::class, 'coupon'] );
    // Route::post( 'buy-subscription', [BuySubscription::class, 'buysubscription'] );

    Route::post( 'user/create-advertise', [AdminAdvertiseController::class, 'store'] );
    // advertise-success

    Route::get( 'user/all-advertise', [AdvertiseController::class, 'index'] );
    Route::get( 'user/advertise-count', [AdvertiseController::class, 'advertiseCount'] );
    Route::get( 'user/advertise/{id}', [AdvertiseController::class, 'show'] );

    Route::get( 'coupon-lists', [CouponListController::class, 'index'] );
    Route::post( 'renew-subscription', [RenewController::class, 'store'] );

    Route::post( 'user/recharge', [RechargeController::class, 'recharge'] );

    Route::post( 'service-rating', [ServiceRatingController::class, 'store'] );
    Route::post( 'user/withdraw-money', [WithdrawController::class, 'withdraw'] );
    Route::get( 'user/all-withdraw/history/{status?}', [WithdrawController::class, 'index'] );

    Route::post( 'coupon-request-send', [CouponRequestController::class, 'store'] );
    Route::get( 'get-coupon-request', [CouponRequestController::class, 'getcouponrequest'] );

    Route::get( 'user/all/banks', [BankController::class, 'index'] );

    Route::post( 'user/supportbox-close/{id}', [SupportBoxCloseController::class, 'index'] );

    Route::get( 'user/profile-data', [ProfileDataController::class, 'profile'] );
    Route::post( 'profile-data-update', [ProfileDataController::class, 'profileupdate'] );

    Route::get( 'subscription-notification', [SubscriptionAlertController::class, 'index'] );
    Route::post( 'service-buy-status', [ServiceBuyStatusController::class, 'index'] );
    Route::post( 'cancel-own-serviceorder-request', [ServiceBuyStatusController::class, 'cancelownserviceorderrequest'] );
    Route::post( 'cancel-other-serviceorder-request', [ServiceBuyStatusController::class, 'cancelotherserviceorderrequest'] );

    //Conversation
    Route::get( 'conversation', [ConversationController::class, 'index'] );
    Route::post( '/messages/send', [MessageController::class, 'sendMessage'] );
    Route::get( '/messages/{vendorId}', [MessageController::class, 'getMessages'] );

    Route::post( 'chat-report/{id}', [MessageController::class, 'chatReport'] );

    Route::get( 'get-category', [SettingsController::class, 'getCategory'] );

} );

Route::prefix( 'user/aaparpay' )->group( function () {

    Route::match( ['get', 'post'], 'advertise-success', [AamarpayController::class, 'advertisesuccess'] );
    Route::match( ['get', 'post'], 'service-success', [AamarpayController::class, 'servicesuccess'] );
    Route::match( ['get', 'post'], 'renew-success', [AamarpayController::class, 'renewsuccess'] );
    Route::match( ['get', 'post'], 'recharge-success', [AamarpayController::class, 'rechargesuccess'] );

    Route::match( ['get', 'post'], 'subscription-success', [AamarpayController::class, 'subscriptionsuccess'] );
    Route::match( ['get', 'post'], 'product-checkout-success', [AamarpayController::class, 'productcheckoutsuccess'] );

    Route::match( ['get', 'post'], 'fail', [AamarpayController::class, 'fail'] );
    Route::match( ['get', 'post'], 'cancel', [AamarpayController::class, 'cancel'] );
} );

// EPS live only allows callbacks on the merchant BaseUrl (affsell.com). Tenant
// payments therefore hit central routes that initialize tenancy by path.
Route::prefix( 'eps/{tenant}' )->middleware( 'initializeTenancyFromRoute' )->group( function () {
    Route::prefix( 'aaparpay' )->group( function () {
        Route::match( ['get', 'post'], 'advertise-success', [TenantAamarpayController::class, 'advertisesuccess'] );
        Route::match( ['get', 'post'], 'service-success', [TenantAamarpayController::class, 'servicesuccess'] );
        Route::match( ['get', 'post'], 'renew-success', [TenantAamarpayController::class, 'renewsuccess'] );
        Route::match( ['get', 'post'], 'recharge-success-for-us', [TenantAamarpayController::class, 'rechargesuccess'] );
        Route::match( ['get', 'post'], 'subscription-success', [TenantAamarpayController::class, 'subscriptionsuccess'] );
        Route::match( ['get', 'post'], 'product-checkout-success', [TenantAamarpayController::class, 'productcheckoutsuccess'] );
        Route::match( ['get', 'post'], 'fail', [TenantAamarpayController::class, 'fail'] );
        Route::match( ['get', 'post'], 'cancel', [TenantAamarpayController::class, 'cancel'] );
    } );
} );

// UddoktaPay storefront product checkout callbacks (path tenancy like EPS).
// Docs: https://uddoktapay.readme.io/reference/overview
Route::prefix( 'uddoktapay/{tenant}' )->middleware( 'initializeTenancyFromRoute' )->group( function () {
    Route::match( ['get', 'post'], 'product-checkout-success', [TenantUddoktaPayController::class, 'productCheckoutSuccess'] );
    Route::match( ['get', 'post'], 'product-checkout-cancel', [TenantUddoktaPayController::class, 'productCheckoutCancel'] );
    Route::post( 'product-checkout-webhook', [TenantUddoktaPayController::class, 'productCheckoutWebhook'] );
} );

Route::post( '/contact-store', [ContactController::class, 'store'] );
Route::get( 'all-services', [VendorServiceController::class, 'allservice'] );
Route::get( 'services-view/{id}', [VendorServiceController::class, 'serviceshow'] );
Route::get( 'services-rating/{id}', [VendorServiceController::class, 'servicerating'] );

Route::get( 'doller-rate', [DollerRateController::class, 'index'] );
Route::get( '/settings', [SettingsController::class, 'index'] );
Route::get( '/seo', [SettingsController::class, 'seo'] );

Route::get( '/companions', [SettingsController::class, 'companion'] );

Route::get( '/faqs', [SettingsController::class, 'faq'] );

Route::get( '/footer-medias', [SettingsController::class, 'fottermedia'] );

Route::get( '/members', [SettingsController::class, 'members'] );

Route::get( '/missions', [SettingsController::class, 'mission'] );

Route::get( '/org-one', [SettingsController::class, 'orgOne'] );

Route::get( '/org-two', [SettingsController::class, 'orgTwo'] );

Route::get( '/services', [SettingsController::class, 'service'] );

Route::get( '/it-services', [SettingsController::class, 'Itservice'] );

Route::get( '/partners', [SettingsController::class, 'partner'] );

Route::get( '/testimonials', [SettingsController::class, 'testimonial'] );

Route::get( 'front-campaign-category', [SettingsController::class, 'campaignCategory'] );
Route::get( 'front-campaign-converstion-location/{id}', [SettingsController::class, 'campaignConverstionLocation'] );
Route::get( 'front-campaign-performance-goal/{id}', [SettingsController::class, 'campaignPerformanceGoal'] );
Route::get( 'front-dynamic-data/{colum}/{id?}', [SettingsController::class, 'campaignDynamicData'] );
Route::get( 'front-tenant-materials', [TenantMaterialController::class, 'index'] );

Route::get( '/subscriptions', [SubscriptionController::class, 'index'] );

Route::get( 'contact-page-data', [ContactPageController::class, 'index'] );
Route::post( 'email-subscribe', [EmailSubscribeController::class, 'store'] );

Route::get( 'service-category', [ServiceCategoryController::class, 'index'] );

Route::get( 'countries', [CountryController::class, 'country'] );
Route::get( 'cities/{id}', [CountryController::class, 'cities'] );

Route::middleware( 'auth:sanctum' )->get( '/user', function () {
    return isactivemembership();
} );

// Tenant Registration API Routes (these don't need tenancy context as they manage tenants from central)
Route::prefix( 'tenants/verification' )->group( function () {
    Route::post( 'send', [TenantVerificationController::class, 'send'] );
    Route::post( 'verify', [TenantVerificationController::class, 'verify'] );
    Route::post( 'resend', [TenantVerificationController::class, 'resend'] );
} );
Route::post( '/tenants/register/validate', [TenantRegistrationController::class, 'validateRegistration'] );
Route::post( '/tenants/register', [TenantRegistrationController::class, 'register'] );
Route::post( '/tenants/portal/login', [TenantPortalLoginController::class, 'login'] );

// Central-host portal APIs (affsell.online / localhost). Main DB only —
// no domain tenant resolution and no tenant DB bootstrap.
// Auth: portal Bearer token from POST /api/tenants/portal/login (+ optional tenant_id).
$centralDomains = array_values( array_filter( config( 'tenancy.central_domains', [] ) ) );
$registerCentralTenantApis = function () {
    Route::prefix( 'tenant-profile' )->group( function () {
        Route::get( '/', [TenantProfileController::class, 'TenantProfile'] );
        Route::post( 'update', [TenantProfileController::class, 'TenantUpdateProfile'] );
    } );
    Route::get( 'shop-info', [TenantProfileController::class, 'shopInfo'] );
    Route::post( 'shop-info-update', [TenantProfileController::class, 'shopInfoUpdate'] );

    Route::prefix( 'tenant-subscription' )->group( function () {
        Route::get( 'custom-package', [SubscriptionPackageController::class, 'index'] );
        Route::get( 'custom-package/{id}', [SubscriptionPackageController::class, 'show'] );
        Route::get( 'buy/subscription/{id}', [BuySubscription::class, 'buy'] );
        Route::post( 'apply/coupon', [BuySubscription::class, 'coupon'] );
        Route::post( 'buy-subscription', [BuySubscription::class, 'buysubscription'] );
        Route::post( 'renew-subscription', [RenewController::class, 'store'] );
    } );

    Route::prefix( 'tenant-advertise' )->group( function () {
        Route::get( '/', [TenantAdvertiseController::class, 'index'] );
        Route::get( 'count', [TenantAdvertiseController::class, 'advertiseCount'] );
        Route::get( '/{id}', [TenantAdvertiseController::class, 'show'] );
    } );
    Route::post( 'tenant/create-advertise', [TenantAdvertiseController::class, 'store'] );

    Route::prefix( 'tenant-service' )->group( function () {
        Route::apiResource( '/order', ServiceOrderController::class );

        Route::resource( '/', TenantServiceController::class );
        Route::get( '/view/{id}', [TenantServiceController::class, 'view'] );
        Route::post( '/edit/{id}', [TenantServiceController::class, 'edit'] );
        Route::delete( '/delete/{id}', [TenantServiceController::class, 'delete'] );

        Route::get( '/count', [TenantServiceController::class, 'serviceCount'] );
        Route::get( 'buy-count', [TenantServiceController::class, 'serviceBuyCount'] );
        Route::get( 'order/count', [TenantServiceOrderController::class, 'serviceOrderCount'] );

        Route::get( '/orders', [TenantServiceController::class, 'serviceorders'] );
        Route::post( '/status', [TenantServiceController::class, 'statusChange'] );
        Route::get( '/orders/view/{id}', [TenantServiceController::class, 'ordersview'] );
        Route::get( '/myorders/{id}', [TenantServiceController::class, 'singlemyorder'] );
        Route::get( '/category-subcategory', [TenantServiceController::class, 'categorysubcategory'] );
    } );
};

if ( $centralDomains === [] ) {
    Route::middleware( ['identifyCentralTenant'] )->group( $registerCentralTenantApis );
} else {
    foreach ( $centralDomains as $centralDomain ) {
        Route::domain( $centralDomain )
            ->middleware( ['identifyCentralTenant'] )
            ->group( $registerCentralTenantApis );
    }
}

Route::get( 'have/tenant/{tenant}', [TenantRegistrationController::class, 'haveTenant'] )
    ->where( 'tenant', '.*' );

Route::post( 'custom-domain/status/{tenant}', [CustomDomainController::class, 'updateStatus'] )
    ->where( 'tenant', '.*' );

Route::post( 'domain/resolve', [CustomDomainController::class, 'resolve'] );
Route::match( ['get', 'post'], 'domain/lookup', [CustomDomainController::class, 'lookup'] );

// cPanel API Routes (environment-based subdomain and database creation)
Route::prefix( 'cpanel' )->group( function () {
    Route::post( '/subdomain', [CpanelController::class, 'createSubdomain'] );
    Route::post( '/database', [CpanelController::class, 'createDatabase'] );
    Route::post( '/infrastructure', [CpanelController::class, 'createTenantInfrastructure'] );
    Route::get( '/environment-info', [CpanelController::class, 'getEnvironmentInfo'] );
} );


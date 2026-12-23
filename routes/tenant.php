<?php

declare ( strict_types = 1 );

use App\Http\Controllers\API\Affiliate\BalanceController;
use App\Http\Controllers\API\Affiliate\CartController;
use App\Http\Controllers\API\Affiliate\DashboardController as AffiliateDashboardController;
use App\Http\Controllers\API\Affiliate\OrderController;
use App\Http\Controllers\API\Affiliate\ProductRatingController;
use App\Http\Controllers\API\Affiliate\ProductStatusController as AffiliateProductStatusController;
use App\Http\Controllers\API\Affiliate\SingleProductController;
use App\Http\Controllers\API\ColorController;
use App\Http\Controllers\API\CouponListController;
use App\Http\Controllers\Tenant\HistoryController;
use App\Http\Controllers\API\ServiceOrderController;
use App\Http\Controllers\API\SizeController;
use App\Http\Controllers\API\VariantAttributeController;
use App\Http\Controllers\API\ShippingBoxSizeController;
use App\Http\Controllers\API\Vendor\BarcodeController;
use App\Http\Controllers\API\Vendor\BrandController as VendorBrandController;
use App\Http\Controllers\API\Vendor\CategoryController;
use App\Http\Controllers\API\Vendor\CourierCredentialController;
use App\Http\Controllers\API\Vendor\CustomerController;
use App\Http\Controllers\API\Vendor\AbandonedCartController;
use App\Http\Controllers\API\FraudCheckController;
use App\Http\Controllers\API\Vendor\DamageController;
use App\Http\Controllers\API\Vendor\DashboardController as VendorDashboardController;
use App\Http\Controllers\API\Vendor\DeliveryAndPickupAddressController;
use App\Http\Controllers\API\Vendor\DeliveryChargeController;
use App\Http\Controllers\Tenant\DeliveryChargeController as TenantDeliveryChargeController;
use App\Http\Controllers\API\Vendor\DeliveryCompanyController;
use App\Http\Controllers\API\Vendor\OrderController as VendorOrderController;
use App\Http\Controllers\API\Vendor\PaymentMethodController;
use App\Http\Controllers\API\Vendor\PosSaleReturnController;
use App\Http\Controllers\API\Vendor\ProductManageController;
use App\Http\Controllers\API\Vendor\ProductTabController;
use App\Http\Controllers\API\Vendor\MediaController;
use App\Http\Controllers\API\Vendor\PageBuilderController;
use App\Http\Controllers\API\Vendor\ProductPreOrderController;
use App\Http\Controllers\API\Vendor\ProductBundleController;
use App\Http\Controllers\API\Vendor\ProductPosSaleController;
use App\Http\Controllers\API\Vendor\PosInstallmentController;
use App\Http\Controllers\API\Vendor\ProductPurchaseController;
use App\Http\Controllers\API\Vendor\ProductStatusController;
use App\Http\Controllers\API\Vendor\ReportController;
use App\Http\Controllers\API\Vendor\SaleOrderResourceController;
use App\Http\Controllers\API\Vendor\SubCategoryController;
use App\Http\Controllers\API\Vendor\SubUnitController;
use App\Http\Controllers\API\Vendor\SupplierController;
use App\Http\Controllers\API\Vendor\SupplierProductReturnController;
use App\Http\Controllers\API\Vendor\UnitController;
use App\Http\Controllers\API\Vendor\VendorController;
use App\Http\Controllers\API\Vendor\WarehouseController;
use App\Http\Controllers\API\Vendor\WoocommerceCredentialController as WooCommerceCredentialController;
use App\Http\Controllers\API\Vendor\WoocommerceOrderController as WooCommerceOrderController;
use App\Http\Controllers\API\Vendor\WoocommerceProductController as WooCommerceProductController;
use App\Http\Controllers\Tenant\WooCommerceIntegrationController;
use App\Http\Controllers\Tenant\WooCommerceWebhookController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Tenant\AamarpayController;
use App\Http\Controllers\API\Admin\TenantMaterialController;
use App\Http\Controllers\Tenant\AdvertiseController;
use App\Http\Controllers\Tenant\BankController;
use App\Http\Controllers\Tenant\CouponRequestController;
use App\Http\Controllers\Tenant\ProfileController;
use App\Http\Controllers\Tenant\CustomDomainController;
use App\Http\Controllers\Tenant\RechargeController;
use App\Http\Controllers\Tenant\ServiceController as TenantServiceController;
use App\Http\Controllers\Tenant\ServiceOrderController as TenantServiceOrderController;
use App\Http\Controllers\Tenant\SupportBoxCategoryController;
use App\Http\Controllers\Tenant\SupportBoxController;
use App\Http\Controllers\Tenant\TenantAddonController;
use App\Http\Controllers\Tenant\TenantAuthController;
use App\Http\Controllers\Tenant\WithdrawController;
use App\Http\Controllers\Tenant\TenantCouponController;
use App\Http\Controllers\Tenant\WishListController;
use App\Http\Controllers\Tenant\CartController as TenantCartController;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use App\Http\Controllers\Tenant\MerchantFrontendController;
use App\Http\Controllers\Tenant\MessageController as TenantMessageController;
use App\Http\Controllers\Tenant\NoteController;
use App\Http\Controllers\Tenant\RequestProductController;
use App\Http\Controllers\Tenant\DropshipperAssignmentController;
use App\Http\Controllers\API\Vendor\OrderDeliveryController;
use App\Http\Controllers\API\MarketplaceController;
use App\Http\Controllers\Tenant\OrderController as TenantOrderController;
use App\Http\Controllers\Tenant\CmsController;
use App\Http\Controllers\Tenant\PaymentGatewaySettingController;
use App\Http\Controllers\Tenant\BannerController;
use App\Http\Controllers\Tenant\ConversationController as TenantConversationController;
use App\Http\Controllers\Tenant\ContentServiceController;
use App\Http\Controllers\Tenant\OfferController;
use App\Http\Controllers\Tenant\MerchantDashboardController;
use App\Http\Controllers\Tenant\TenantDashboardController;
use App\Http\Controllers\Tenant\TenantEmployeeController;
use App\Http\Controllers\Tenant\ProductReviewController;
use App\Http\Controllers\Tenant\TenantReputationController;
use App\Http\Controllers\BuySubscription;
use App\Http\Controllers\Tenant\SubscriptionPackageController;
use App\Http\Controllers\Tenant\NcategoryController;
use App\Http\Controllers\Tenant\PageController;
use App\Http\Controllers\Tenant\NewsController;
use App\Http\Controllers\Tenant\ForgotPasswordController as TenantForgotPasswordController;
use App\Http\Controllers\Tenant\ResetPasswordController as TenantResetPasswordController;
use App\Http\Controllers\RenewController;
use App\Http\Controllers\Tenant\WebsiteVisitController;
use App\Http\Controllers\Tenant\ThemeImportController;
use Illuminate\Broadcasting\BroadcastController;

Route::middleware( [
    InitializeTenancyByDomain::class,
    // PreventAccessFromCentralDomains::class, // Temporarily disabled for localhost testing
] )->group( function () {
    // Public tenant routes
    Route::post( '/auth/login', [TenantAuthController::class, 'login'] );
    Route::post( '/auth/register', [TenantAuthController::class, 'register'] );


    Route::post( 'forgot/password', [TenantForgotPasswordController::class, 'sendResetLinkEmail'] );
    Route::post( 'password/reset', [TenantResetPasswordController::class, 'reset'] );
    Route::post( 'frontend-order-create/guest', [TenantOrderController::class, 'guestStore'] );

    // WooCommerce webhooks (public on tenant domain; signature verified in controller)
    Route::post( 'woocommerce/webhook', [WooCommerceWebhookController::class, 'handle'] );

    Route::get('tenant-frontend/delivery-charge', [TenantDeliveryChargeController::class, 'index']);

    Route::get( 'website-visit', [WebsiteVisitController::class, 'websiteVisit'] );
    Route::get('import/{theme}', [ThemeImportController::class, 'importThemeContent']);


    // Aamarpay callback routes (public - no auth required)
    Route::prefix( 'aaparpay' )->group( function () {
        Route::match( ['get', 'post'], 'advertise-success', [AamarpayController::class, 'advertisesuccess'] );
        Route::match( ['get', 'post'], 'service-success', [AamarpayController::class, 'servicesuccess'] );
        Route::match( ['get', 'post'], 'renew-success', [AamarpayController::class, 'renewsuccess'] );
        Route::match( ['get', 'post'], 'recharge-success-for-us', [AamarpayController::class, 'rechargesuccess'] );
        Route::match( ['get', 'post'], 'subscription-success', [AamarpayController::class, 'subscriptionsuccess'] );
        Route::match( ['get', 'post'], 'product-checkout-success', [AamarpayController::class, 'productcheckoutsuccess'] );
        Route::match( ['get', 'post'], 'fail', [AamarpayController::class, 'fail'] );
        Route::match( ['get', 'post'], 'cancel', [AamarpayController::class, 'cancel'] );
    } );





    Route::get( 'tenant-materials', [TenantMaterialController::class, 'index'] );

    Route::prefix('tenant-frontend')->group(function () {
        Route::get('products', [MerchantFrontendController::class, 'products']);
        Route::get('product/{slug}', [MerchantFrontendController::class, 'product']);
        Route::get('product/{slug}/reviews', [ProductReviewController::class, 'forProduct']);
        Route::get('bundles', [MerchantFrontendController::class, 'bundles']);
        Route::get('bundle/{id}', [MerchantFrontendController::class, 'bundle']);
        Route::get('categories', [MerchantFrontendController::class, 'categories']);
        Route::get('subcategories', [MerchantFrontendController::class, 'subcategories']);
        Route::get('brands', [MerchantFrontendController::class, 'brands']);
        Route::get('size', [MerchantFrontendController::class, 'size']);
        Route::get('colors', [MerchantFrontendController::class, 'colors']);
        Route::get('cms', [MerchantFrontendController::class, 'cmsFront']);
        Route::get('payment-gateways', [MerchantFrontendController::class, 'paymentGateways']);
        Route::get('news', [MerchantFrontendController::class, 'newsFront']);
        Route::get('news/{slug}', [MerchantFrontendController::class, 'newsDetail']);
        Route::get('news-category', [MerchantFrontendController::class, 'newsCategory']);
        Route::get('pages', [PageController::class, 'index']);
        Route::get('page/{url}', [PageController::class, 'showByUrl'])->where('url', '.*');
        Route::get('page-builder/lookup', [PageBuilderController::class, 'publicLookup']);
        Route::get('page-builder', [PageBuilderController::class, 'publicShow']);
        Route::get('layouts', [PageBuilderController::class, 'publicLayouts']);

        Route::get('search/item/{search}/{category_id?}', [MerchantFrontendController::class, 'searchItem']);

        Route::get('products/{sub_category_id}', [MerchantFrontendController::class, 'productsFilter']);

        Route::post('contact', [MerchantFrontendController::class, 'contact']);
        Route::post('apply-coupon', [TenantCouponController::class, 'apply']);

        // authenticated routes
        Route::middleware('tenantAuth')->group(function () {
            Route::post('add-to-wishlist', [WishListController::class, 'addToWishlist']);
            Route::get('wishlist', [WishListController::class, 'wishlist']);
            Route::delete('wishlist/{id}', [WishListController::class, 'deleteWishlist']);

            Route::post('add-to-cart', [TenantCartController::class, 'addToCart']);
            Route::post('add-bundle-to-cart', [TenantCartController::class, 'addBundleToCart']);
            Route::get('cart', [TenantCartController::class, 'cart']);
            Route::put('cart/{id}/quantity', [TenantCartController::class, 'updateQuantity']);
            Route::delete('cart/{id}', [TenantCartController::class, 'deleteCart']);
            Route::get('dashboard/orders', [MerchantFrontendController::class, 'orders']);
            Route::post('product-review', [ProductReviewController::class, 'store']);
            Route::get('product-review/eligible-orders/{productId}', [ProductReviewController::class, 'eligibleOrders']);
            Route::get('product-review/my-reviews', [ProductReviewController::class, 'myReviews']);
        });
    });
    // Protected tenant routes
    Route::middleware( 'tenantAuth' )->group( function () {

        Route::match( ['get', 'post'], 'broadcasting/auth', [BroadcastController::class, 'authenticate'] );

        Route::prefix( 'tenant-auth' )->group( function () {
            Route::post( '/logout', [TenantAuthController::class, 'logout'] );
            Route::put( '/profile', [TenantAuthController::class, 'updateProfile'] );
            Route::get( '/profile/info', [TenantAuthController::class, 'profileInfo'] );
            Route::get( '/profile-data', [TenantAuthController::class, 'profileData'] );
            Route::put( '/change-password', [TenantAuthController::class, 'changePassword'] );
        } );

        //Vendor Routes
        Route::prefix( 'tenant-profile' )->group( function () {
            Route::get( '/', [ProfileController::class, 'TenantProfile'] );
            Route::post( 'update', [ProfileController::class, 'TenantUpdateProfile'] );
        } );
        Route::get( 'shop-info', [ProfileController::class, 'shopInfo'] );
        Route::post( 'shop-info-update', [ProfileController::class, 'shopInfoUpdate'] );

        Route::prefix( 'tenant-reputation' )->group( function () {
            Route::get( '/', [TenantReputationController::class, 'profile'] );
            Route::get( 'reviews', [TenantReputationController::class, 'reviews'] );
            Route::get( 'order-reviews', [TenantReputationController::class, 'orderReviews'] );
            Route::post( 'order-reviews', [TenantReputationController::class, 'store'] );
            Route::get( 'partner/{tenantId}', [TenantReputationController::class, 'partner'] );
            Route::get( 'partner/{tenantId}/reviews', [TenantReputationController::class, 'partnerReviews'] );
        } );

        Route::get( 'custom-domain/status', [CustomDomainController::class, 'status'] );

        Route::get('tenant/customers', [TenantAuthController::class, 'customers']);

        Route::get( 'tenant-dashboard/statistics', [TenantDashboardController::class, 'statistics'] );

        // Media library (tenant media picker / uploads)
        Route::prefix( 'media' )->group( function () {
            Route::get( '/', [MediaController::class, 'index'] );
            Route::post( 'upload', [MediaController::class, 'upload'] );
            Route::get( '{id}', [MediaController::class, 'show'] );
            Route::delete( '{id}', [MediaController::class, 'destroy'] );
        } );

        // Page builder (block-based pages)
        Route::prefix( 'page-builder' )->group( function () {
            Route::get( '/', [PageBuilderController::class, 'index'] );
            Route::get( 'lookup', [PageBuilderController::class, 'lookup'] );
            Route::post( 'starter', [PageBuilderController::class, 'storeStarter'] );
            Route::post( '/', [PageBuilderController::class, 'store'] );
            Route::get( '{id}', [PageBuilderController::class, 'show'] );
            Route::match( ['PUT', 'PATCH'], '{id}', [PageBuilderController::class, 'update'] );
            Route::match( ['PUT', 'PATCH'], '{id}/status', [PageBuilderController::class, 'updateStatus'] );
            Route::post( '{id}/duplicate', [PageBuilderController::class, 'duplicate'] );
            Route::delete( '{id}', [PageBuilderController::class, 'destroy'] );
        } );

        // Marketplace routes for category, subcategory & brand

        Route::prefix( 'tenant-marketplace' )->group( function () {
            Route::get( 'utilities', [MarketplaceController::class, 'categorySubcategoryBrand'] );
        });

        Route::prefix( 'tenant-news' )->group( function () {
            Route::get( '/', [NewsController::class, 'index'] );
            Route::post( 'store', [NewsController::class, 'store'] );
            Route::get( 'edit/{id}', [NewsController::class, 'edit'] );
            Route::post( 'update/{id}', [NewsController::class, 'update'] );
            Route::delete( 'delete/{id}', [NewsController::class, 'destroy'] );
        });
        Route::prefix( 'tenant-news-category' )->group( function () {
            Route::get( '/', [NcategoryController::class, 'index'] );
            Route::post( 'store', [NcategoryController::class, 'store'] );
            Route::get( 'edit/{id}', [NcategoryController::class, 'edit'] );
            Route::post( 'update/{id}', [NcategoryController::class, 'update'] );
            Route::delete( 'delete/{id}', [NcategoryController::class, 'destroy'] );
        });

        Route::prefix( 'tenant-page' )->group( function () {
            Route::get( '/', [PageController::class, 'index'] );
            Route::post( 'store', [PageController::class, 'store'] );
            Route::get( 'edit/{id}', [PageController::class, 'edit'] );
            Route::post( 'update/{id}', [PageController::class, 'update'] );
            Route::delete( 'delete/{id}', [PageController::class, 'destroy'] );
        });

        //vendor product
        Route::prefix( 'tenant-product' )->group( function () {
            Route::get( '/count-data', [ProductManageController::class, 'VendorProductCount'] );
            Route::get( 'create', [ProductManageController::class, 'create'] );
            Route::post( 'store', [ProductManageController::class, 'VendorProductStore'] );
            Route::get( 'edit-count', [ProductManageController::class, 'vendorProductEditCount'] );
            Route::get( 'edit/{id}', [ProductManageController::class, 'VendorProductEdit'] );
            Route::post( 'update/{id}', [ProductManageController::class, 'VendorUpdateProduct'] );

            // Tab-wise create/update APIs (new UI). Keep monolithic store/update above for compatibility.
            Route::post( 'info', [ProductTabController::class, 'storeInfo'] );
            Route::post( 'info/{id}', [ProductTabController::class, 'updateInfo'] );
            Route::post( 'price/{id}', [ProductTabController::class, 'updatePrice'] );
            Route::post( 'shipping/{id}', [ProductTabController::class, 'updateShipping'] );
            Route::post( 'affiliate/{id}', [ProductTabController::class, 'updateAffiliate'] );
            Route::post( 'options/{id}', [ProductTabController::class, 'updateOptions'] );

            Route::delete( 'delete-image/{id}', [ProductManageController::class, 'VendorDeleteImage'] );
            Route::match( ['POST', 'DELETE'], 'delete-bulk', [ProductManageController::class, 'VendorDeleteBulk'] );
            Route::delete( 'delete/{id}', [ProductManageController::class, 'VendorDelete'] );
            Route::get( '/{status?}', [ProductManageController::class, 'VendorProduct'] );

        } );

        // Product pre-order management
        Route::prefix( 'tenant-product-pre-order' )->group( function () {
            Route::get( '/', [ProductPreOrderController::class, 'index'] );
            Route::get( 'orders', [ProductPreOrderController::class, 'orders'] );
            Route::get( 'product/{product_id}', [ProductPreOrderController::class, 'show'] );
            Route::match( ['POST', 'PUT', 'PATCH'], 'product/{product_id}', [ProductPreOrderController::class, 'updateSettings'] );
            Route::post( 'collect-due/{order_id}', [ProductPreOrderController::class, 'collectDue'] );
        } );

        // Merchant product bundles (combo offers)
        Route::prefix( 'tenant-product-bundle' )->group( function () {
            Route::get( '/', [ProductBundleController::class, 'index'] );
            Route::get( 'create', [ProductBundleController::class, 'create'] );
            Route::post( 'store', [ProductBundleController::class, 'store'] );
            Route::get( 'show/{id}', [ProductBundleController::class, 'show'] );
            Route::get( 'edit/{id}', [ProductBundleController::class, 'edit'] );
            Route::post( 'update/{id}', [ProductBundleController::class, 'update'] );
            Route::delete( 'delete/{id}', [ProductBundleController::class, 'destroy'] );
            Route::get( 'status/{id}', [ProductBundleController::class, 'status'] );
        } );

        Route::prefix( 'tenant-product-order' )->group( function () {
            Route::get( 'all-orders', [VendorOrderController::class, 'AllOrders'] );
            Route::get( 'order/view/{id}', [VendorOrderController::class, 'orderView'] );
            Route::get( 'pending-orders', [VendorOrderController::class, 'pendingOrders'] );
            Route::get( 'progress-orders', [VendorOrderController::class, 'ProgressOrders'] );
            Route::get( 'courier-orders', [VendorOrderController::class, 'CourierOrders'] );
            Route::get( 'product-processing', [VendorOrderController::class, 'ProductProcessing'] );
            Route::get( 'order-ready', [VendorOrderController::class, 'OrderReady'] );
            Route::get( 'received-orders', [VendorOrderController::class, 'receivedOrders'] );
            Route::get( 'delivered-orders', [VendorOrderController::class, 'DeliveredOrders'] );
            Route::get( 'cancel-orders', [VendorOrderController::class, 'CanceldOrders'] );
            Route::get( 'hold-orders', [VendorOrderController::class, 'HoldOrders'] );
            Route::get( 'order-count', [VendorOrderController::class, 'orderCount'] );
            Route::get( 'order-return', [VendorOrderController::class, 'orderReturn'] );
            Route::match( ['POST', 'PUT', 'PATCH'], 'status/{id}', [VendorOrderController::class, 'productorderstatus'] );
            Route::post( 'status-bulk', [VendorOrderController::class, 'productOrderStatusBulk'] );
            Route::post( 'send-to-courier-bulk', [VendorOrderController::class, 'sendToCourierBulk'] );
            Route::post( 'send-to-courier/{id}', [VendorOrderController::class, 'sendToCourier'] );
            Route::get( 'edit/{id}', [VendorOrderController::class, 'editOrder'] );
            Route::match( ['PUT', 'PATCH', 'POST'], 'update/{id}', [VendorOrderController::class, 'updateOrder'] );
            Route::get( 'edit-history/{id}', [VendorOrderController::class, 'editHistory'] );
            Route::get( 'follow-ups/{id}', [VendorOrderController::class, 'followUps'] );
            Route::post( 'follow-ups/{id}', [VendorOrderController::class, 'storeFollowUp'] );
            Route::get( 'assignable-employees', [VendorOrderController::class, 'assignableEmployees'] );
            Route::post( 'assign-employee', [VendorOrderController::class, 'assignEmployee'] );
        } );

        Route::prefix( 'tenant-product-manual-order' )->group( function () {
            Route::get( 'create', [VendorOrderController::class, 'create'] );
            Route::get( 'customer/select/{id}', [VendorOrderController::class, 'customerSelect'] );
            Route::post( 'order/store', [VendorOrderController::class, 'orderStore'] );
            Route::get( 'invoice-show/{id}', [VendorOrderController::class, 'invoiceShow'] );
        } );

        Route::resource( 'tenant-service/delivery-to-customer', OrderDeliveryController::class );

        Route::prefix('tenant-coupon')->group(function () {
            Route::get('/', [TenantCouponController::class, 'index']);
            Route::post('store', [TenantCouponController::class, 'store']);
            Route::get('show/{id}', [TenantCouponController::class, 'show']);
            Route::post('update/{id}', [TenantCouponController::class, 'update']);
            Route::delete('delete/{id}', [TenantCouponController::class, 'destroy']);
        });


        Route::get( 'vendor-all-category', [VendorController::class, 'AllCategory'] );
        Route::get( 'vendor-all-subcategory', [VendorController::class, 'AllSubCategory'] );
        // Route::get('vendor-all/brand', [VendorController::class, 'AllBrand']);
        Route::get( 'vendor-all-color', [VendorController::class, 'AllColor'] );
        Route::get( 'vendor-all-size', [VendorController::class, 'AllSize'] );

        Route::get( 'vendor/balance/request', [ProductStatusController::class, 'VendorBalanceRequest'] );
        Route::post( 'vendor/request/sent', [ProductStatusController::class, 'VendorRequestSent'] );

        Route::get( 'vendor-product-approval/{id}', [ProductStatusController::class, 'approval'] );
        Route::get( 'vendor-product-reject/{id}', [ProductStatusController::class, 'reject'] );
        Route::get( 'vendor-all/product-accepted/{id}', [ProductStatusController::class, 'Accepted'] );
        Route::get( 'vendor-product-status-count', [ProductStatusController::class, 'statusCount'] );

        //tenant Brand
        Route::prefix( 'tenant-brand' )->group( function () {
            Route::get( '/', [VendorBrandController::class, 'index'] );
            Route::get( 'active', [VendorBrandController::class, 'active'] );
            Route::post( 'store', [VendorBrandController::class, 'store'] );
            Route::get( 'edit/{id}', [VendorBrandController::class, 'edit'] );
            Route::post( 'update/{id}', [VendorBrandController::class, 'update'] );
            Route::delete( 'delete/{id}', [VendorBrandController::class, 'destroy'] );
        } );

        // tenant Category
        Route::prefix( 'tenant-category' )->group( function () {
            Route::get( '/', [CategoryController::class, 'index'] );
            Route::get( 'active', [CategoryController::class, 'active'] );
            Route::post( 'store', [CategoryController::class, 'store'] );
            Route::get( 'edit/{id}', [CategoryController::class, 'edit'] );
            Route::put( 'update/{id}', [CategoryController::class, 'update'] );
            Route::put( 'status/{id}', [CategoryController::class, 'status'] );
            Route::delete( 'delete/{id}', [CategoryController::class, 'destroy'] );
        } );

        //tenant Sub Category
        Route::prefix( 'tenant-sub-category' )->group( function () {
            Route::get( '/', [SubCategoryController::class, 'index'] );
            Route::post( 'store', [SubCategoryController::class, 'store'] );
            Route::get( 'edit/{id}', [SubCategoryController::class, 'edit'] );
            Route::put( 'update/{id}', [SubCategoryController::class, 'update'] );
            Route::put( 'status/{id}', [SubCategoryController::class, 'status'] );
            Route::delete( 'delete/{id}', [SubCategoryController::class, 'destroy'] );
        } );

        //color
        Route::prefix( 'tenant-color' )->group( function () {
            Route::get( '/', [ColorController::class, 'index'] );
            Route::post( 'store', [ColorController::class, 'store'] );
            Route::get( 'edit/{id}', [ColorController::class, 'edit'] );
            Route::post( 'update/{id}', [ColorController::class, 'update'] );
            Route::delete( 'delete/{id}', [ColorController::class, 'destroy'] );
        } );

        // Legacy size route (kept for existing Size CRUD consumers)
        Route::prefix( 'tenant-variant' )->group( function () {
            Route::get( '/', [SizeController::class, 'index'] );
            Route::post( 'store', [SizeController::class, 'store'] );
            Route::get( 'edit/{id}', [SizeController::class, 'edit'] );
            Route::post( 'update/{id}', [SizeController::class, 'update'] );
            Route::delete( 'delete/{id}', [SizeController::class, 'destroy'] );
        } );

        // Variant attributes: name + multiple values (e.g. Size => s,m,l,xl)
        Route::prefix( 'tenant-variants' )->group( function () {
            Route::get( '/', [VariantAttributeController::class, 'index'] );
            Route::post( 'store', [VariantAttributeController::class, 'store'] );
            Route::get( 'edit/{id}', [VariantAttributeController::class, 'edit'] );
            Route::post( 'update/{id}', [VariantAttributeController::class, 'update'] );
            Route::delete( 'delete/{id}', [VariantAttributeController::class, 'destroy'] );
            Route::post( '{id}/values', [VariantAttributeController::class, 'addValues'] );
            Route::delete( '{id}/values/{valueId}', [VariantAttributeController::class, 'deleteValue'] );
        } );

        // Shipping box / package sizes
        Route::prefix( 'tenant-shipping-box-size' )->group( function () {
            Route::get( '/', [ShippingBoxSizeController::class, 'index'] );
            Route::post( 'store', [ShippingBoxSizeController::class, 'store'] );
            Route::get( 'edit/{id}', [ShippingBoxSizeController::class, 'edit'] );
            Route::post( 'update/{id}', [ShippingBoxSizeController::class, 'update'] );
            Route::delete( 'delete/{id}', [ShippingBoxSizeController::class, 'destroy'] );
        } );

        //Units Route
        Route::prefix( 'tenant-unit' )->group( function () {
            Route::get( '/', [UnitController::class, 'index'] );
            Route::post( 'store', [UnitController::class, 'store'] );
            Route::get( 'edit/{id}', [UnitController::class, 'edit'] );
            Route::post( 'update/{id}', [UnitController::class, 'update'] );
            Route::delete( 'delete/{id}', [UnitController::class, 'destroy'] );
            Route::get( 'status/{id}', [UnitController::class, 'status'] );
        } );

        //Sub-units Route
        Route::prefix( 'tenant-sub-unit' )->group( function () {
            Route::get( '/', [SubUnitController::class, 'index'] );
            Route::post( 'store', [SubUnitController::class, 'store'] );
            Route::get( 'edit/{id}', [SubUnitController::class, 'edit'] );
            Route::post( 'update/{id}', [SubUnitController::class, 'update'] );
            Route::delete( 'delete/{id}', [SubUnitController::class, 'destroy'] );
            Route::get( 'status/{id}', [SubUnitController::class, 'status'] );
        } );

        //Ware house Route
        Route::prefix( 'tenant-warehouse' )->group( function () {
            Route::get( '/', [WarehouseController::class, 'index'] );
            Route::post( 'store', [WarehouseController::class, 'store'] );
            Route::get( 'edit/{id}', [WarehouseController::class, 'edit'] );
            Route::post( 'update/{id}', [WarehouseController::class, 'update'] );
            Route::delete( 'delete/{id}', [WarehouseController::class, 'destroy'] );
            Route::get( 'status/{id}', [WarehouseController::class, 'status'] );
        } );

        //Suppler Route
        Route::prefix( 'tenant-supplier' )->group( function () {
            Route::get( '/', [SupplierController::class, 'index'] );
            Route::post( 'store', [SupplierController::class, 'store'] );
            Route::get( 'edit/{id}', [SupplierController::class, 'edit'] );
            Route::post( 'update/{id}', [SupplierController::class, 'update'] );
            Route::delete( 'delete/{id}', [SupplierController::class, 'destroy'] );
            Route::get( 'status/{id}', [SupplierController::class, 'status'] );
        } );

        //Customer Route
        Route::prefix( 'tenant-customer' )->group( function () {
            Route::get( '/', [CustomerController::class, 'index'] );
            Route::post( 'store', [CustomerController::class, 'store'] );
            Route::get( 'edit/{id}', [CustomerController::class, 'edit'] );
            Route::post( 'update/{id}', [CustomerController::class, 'update'] );
            Route::delete( 'delete/{id}', [CustomerController::class, 'destroy'] );
            Route::get( 'status/{id}', [CustomerController::class, 'status'] );
        } );

        // Leftover storefront carts (incomplete checkout) for merchant dashboard
        Route::get( 'tenant-abandoned-cart', [AbandonedCartController::class, 'index'] );

        // Courier fraud check by phone (FraudBD)
        Route::post( 'fraud-check', [FraudCheckController::class, 'check'] )
            ->middleware( 'throttle:fraud-check' );

        Route::prefix( 'tenant-order-source' )->group( function () {
            Route::get( '/', [SaleOrderResourceController::class, 'index'] );
            Route::post( 'store', [SaleOrderResourceController::class, 'store'] );
            Route::get( 'edit/{id}', [SaleOrderResourceController::class, 'edit'] );
            Route::post( 'update/{id}', [SaleOrderResourceController::class, 'update'] );
            Route::delete( 'delete/{id}', [SaleOrderResourceController::class, 'destroy'] );
            Route::get( 'status/{id}', [SaleOrderResourceController::class, 'status'] );
        } );

        //Delivery charge Route
        Route::prefix( 'tenant-delivery-charge' )->group( function () {
            Route::get( '/', [DeliveryChargeController::class, 'index'] );
            Route::post( 'store', [DeliveryChargeController::class, 'store'] );
            Route::get( 'edit/{id}', [DeliveryChargeController::class, 'edit'] );
            Route::post( 'update/{id}', [DeliveryChargeController::class, 'update'] );
            Route::delete( 'delete/{id}', [DeliveryChargeController::class, 'destroy'] );
            Route::get( 'status/{id}', [DeliveryChargeController::class, 'status'] );
        } );

        //Delivery company Route
        Route::prefix( 'delivery-company' )->group( function () {
            Route::get( '/', [DeliveryCompanyController::class, 'index'] );
            Route::post( 'store', [DeliveryCompanyController::class, 'store'] );
            Route::get( 'edit/{id}', [DeliveryCompanyController::class, 'edit'] );
            Route::post( 'update/{id}', [DeliveryCompanyController::class, 'update'] );
            Route::delete( 'delete/{id}', [DeliveryCompanyController::class, 'destroy'] );
            Route::get( 'status/{id}', [DeliveryCompanyController::class, 'status'] );
            Route::get( 'list', [DeliveryCompanyController::class, 'companyList'] );
        } );

        //Delivery company Route
        Route::prefix( 'tenant-delivery-and-pickup-address' )->group( function () {
            Route::get( '/', [DeliveryAndPickupAddressController::class, 'index'] );
            Route::post( 'store', [DeliveryAndPickupAddressController::class, 'store'] );
            Route::get( 'edit/{id}', [DeliveryAndPickupAddressController::class, 'edit'] );
            Route::post( 'update/{id}', [DeliveryAndPickupAddressController::class, 'update'] );
            Route::delete( 'delete/{id}', [DeliveryAndPickupAddressController::class, 'destroy'] );
            Route::get( 'status/{id}', [DeliveryAndPickupAddressController::class, 'status'] );
        } );

        //courier-credential Route
        Route::prefix( 'tenant-courier-credential' )->group( function () {
            Route::get( '/', [CourierCredentialController::class, 'index'] );
            Route::post( 'store', [CourierCredentialController::class, 'store'] );
            Route::get( 'edit/{id}', [CourierCredentialController::class, 'edit'] );
            Route::post( 'update/{id}', [CourierCredentialController::class, 'update'] );
            Route::delete( 'delete/{id}', [CourierCredentialController::class, 'destroy'] );
            Route::get( 'status/{id}', [CourierCredentialController::class, 'status'] );
            Route::get( 'default/{id}', [CourierCredentialController::class, 'default'] );
            Route::get( 'steadfast/balance/{id}', [CourierCredentialController::class, 'steadfastBalance'] );
            Route::get( 'steadfast/status/{id}', [CourierCredentialController::class, 'steadfastStatus'] );
            Route::post( 'steadfast/return-request/{id}', [CourierCredentialController::class, 'steadfastReturnRequest'] );
            Route::get( 'steadfast/return-requests/{id?}', [CourierCredentialController::class, 'steadfastReturnRequests'] );
            Route::get( 'steadfast/return-request/{requestId}/{id?}', [CourierCredentialController::class, 'steadfastReturnRequestShow'] );
            Route::get( 'steadfast/payments/{id?}', [CourierCredentialController::class, 'steadfastPayments'] );
            Route::get( 'steadfast/payment/{paymentId}/{id?}', [CourierCredentialController::class, 'steadfastPayment'] );
            Route::get( 'steadfast/police-stations/{id?}', [CourierCredentialController::class, 'steadfastPoliceStations'] );

            // Pathao helpers for tenant (aligned with pathao-courier package)
            Route::match( ['get', 'post'], 'pathao/cities/{id?}', [CourierCredentialController::class, 'pathaoCities'] );
            Route::match( ['get', 'post'], 'pathao/zones/{cityId}/{id?}', [CourierCredentialController::class, 'pathaoZones'] );
            Route::match( ['get', 'post'], 'pathao/areas/{zoneId}/{id?}', [CourierCredentialController::class, 'pathaoAreas'] );
            Route::get( 'pathao/stores/{id?}', [CourierCredentialController::class, 'pathaoStores'] );
            Route::post( 'pathao/stores/{id?}', [CourierCredentialController::class, 'pathaoCreateStore'] );
            Route::get( 'pathao/order/{consignmentId}/{id?}', [CourierCredentialController::class, 'pathaoOrderDetails'] );
            Route::post( 'pathao/price/{id?}', [CourierCredentialController::class, 'pathaoPrice'] );

            Route::match( ['get', 'post'], 'redx/areas/{id?}', [CourierCredentialController::class, 'redxAreas'] );
            Route::get( 'redx/track/{trackingId}/{id?}', [CourierCredentialController::class, 'redxTrack'] );
            Route::get( 'redx/parcel/{trackingId}/{id?}', [CourierCredentialController::class, 'redxParcel'] );
            Route::get( 'redx/pickup-stores/{id?}', [CourierCredentialController::class, 'redxPickupStores'] );
            Route::post( 'redx/pickup-stores/{id?}', [CourierCredentialController::class, 'redxCreatePickupStore'] );
            Route::get( 'redx/pickup-store/{storeId}/{id?}', [CourierCredentialController::class, 'redxPickupStore'] );
            Route::get( 'redx/charge/{id?}', [CourierCredentialController::class, 'redxCharge'] );
            Route::post( 'redx/parcel-update/{id?}', [CourierCredentialController::class, 'redxParcelUpdate'] );
        } );

        // Legacy Pathao helpers for tenant (tenant_id, not vendor_id)
        Route::post( 'get-cities/{tenant_id?}', [VendorDashboardController::class, 'getCity'] );
        Route::post( 'get-zones/{city_id}/{tenant_id?}', [VendorDashboardController::class, 'getZones'] );
        Route::post( 'get-area/{zone_id}/{tenant_id?}', [VendorDashboardController::class, 'getArea'] );
        Route::post( 'new-order/{tenant_id?}', [VendorDashboardController::class, 'newShipmentOrder'] );
        Route::get( 'get-redx-area', [VendorDashboardController::class, 'getRedxArea'] );

        // Legacy WooCommerce credential CRUD (secrets masked in responses)
        Route::prefix( 'tenant-woo-commerce-credential' )->group( function () {
            Route::get( '/', [WooCommerceCredentialController::class, 'index'] );
            Route::post( 'store', [WooCommerceCredentialController::class, 'store'] );
            Route::get( 'edit/{id}', [WooCommerceCredentialController::class, 'edit'] );
            Route::post( 'update/{id}', [WooCommerceCredentialController::class, 'update'] );
            Route::delete( 'delete/{id}', [WooCommerceCredentialController::class, 'destroy'] );
            Route::get( 'status/{id}', [WooCommerceCredentialController::class, 'status'] );
            Route::get( 'default/{id}', [WooCommerceCredentialController::class, 'default'] );
        } );

        // Merchant WooCommerce integration dashboard API
        Route::prefix( 'woocommerce' )->group( function () {
            Route::get( '/', [WooCommerceIntegrationController::class, 'show'] );
            Route::post( 'connect', [WooCommerceIntegrationController::class, 'connect'] );
            Route::post( 'disconnect', [WooCommerceIntegrationController::class, 'disconnect'] );
            Route::post( 'reconnect', [WooCommerceIntegrationController::class, 'reconnect'] );
            Route::post( 'settings', [WooCommerceIntegrationController::class, 'updateSettings'] );
            Route::post( 'sync-now', [WooCommerceIntegrationController::class, 'syncNow'] );
            Route::get( 'history', [WooCommerceIntegrationController::class, 'history'] );
            Route::post( 'history/{id}/retry', [WooCommerceIntegrationController::class, 'retry'] );
        } );

        Route::prefix( 'woo-commerce-order' )->group( function () {
            Route::get( '/', [WooCommerceOrderController::class, 'index'] );
            Route::post( 'store', [WooCommerceOrderController::class, 'store'] );
            Route::post( 'delivery/{id}', [WooCommerceOrderController::class, 'wcOrderDelivery'] );
            Route::get( 'order-status/{id}/{status}', [WooCommerceOrderController::class, 'wcOrderStatusUpdate'] );
        } );

        Route::prefix( 'woo-commerce-product' )->group( function () {
            Route::get( '/', [WooCommerceProductController::class, 'index'] );
            Route::post( 'store', [WooCommerceProductController::class, 'wcProductStore'] );
        } );

        Route::prefix( 'tenant-payment-method' )->group( function () {
            Route::get( '/', [PaymentMethodController::class, 'index'] );
            Route::post( 'store', [PaymentMethodController::class, 'store'] );
            Route::get( 'edit/{id}', [PaymentMethodController::class, 'edit'] );
            Route::post( 'update/{id}', [PaymentMethodController::class, 'update'] );
            Route::delete( 'delete/{id}', [PaymentMethodController::class, 'destroy'] );
            Route::get( 'status/{id}', [PaymentMethodController::class, 'status'] );
        } );

        //Purchase Route
        Route::prefix( 'tenant-product-purchase' )->group( function () {
            Route::get( '/', [ProductPurchaseController::class, 'index'] );
            Route::get( 'create', [ProductPurchaseController::class, 'create'] );
            Route::post( 'store', [ProductPurchaseController::class, 'store'] );
            Route::get( 'show/{id}', [ProductPurchaseController::class, 'show'] );
            Route::get( 'edit/{id}', [ProductPurchaseController::class, 'edit'] );
            Route::post( 'update/{id}', [ProductPurchaseController::class, 'update'] );
            Route::delete( 'delete/{id}', [ProductPurchaseController::class, 'destroy'] );
            Route::get( 'status/{id}', [ProductPurchaseController::class, 'status'] ); //Product receive
            //Partial payment
            Route::post( 'add-payment/{purchase_id}', [ProductPurchaseController::class, 'addPayment'] );
            Route::get( 'payment-history', [ProductPurchaseController::class, 'paymentHistory'] );
            //Get product supplier wise
            Route::get( '/supplier-product/{supplier_id}', [ProductPurchaseController::class, 'supplierProduct'] );
        } );

        //Purchase Return Route
        Route::prefix( 'tenant-product-purchase/return' )->group( function () {
            Route::get( 'list', [SupplierProductReturnController::class, 'returnList'] );
            Route::get( 'list/{id}', [SupplierProductReturnController::class, 'returnListDetails'] );
            Route::post( '/{id}', [SupplierProductReturnController::class, 'returnToSupplier'] );
        } );

        //Pos Sales Route
        Route::prefix( 'tenant-product-pos-sales' )->group( function () {
            Route::get( '/orders', [ProductPosSaleController::class, 'index'] );
            Route::get( 'create', [ProductPosSaleController::class, 'create'] );
            Route::post( 'store', [ProductPosSaleController::class, 'store'] );
            Route::get( 'show/{id}', [ProductPosSaleController::class, 'show'] );
            Route::get( 'edit/{id}', [ProductPosSaleController::class, 'edit'] );
            Route::post( 'exchange/{id}', [ProductPosSaleController::class, 'exchange'] );
            Route::delete( 'delete/{id}', [ProductPosSaleController::class, 'destroy'] );
            Route::get( 'product/select/{barcode}', [ProductPosSaleController::class, 'productSelect'] ); //Product select
            Route::get( 'scan', [ProductPosSaleController::class, 'scan'] ); //Product select
            Route::get( 'bundle/select/{id}', [ProductPosSaleController::class, 'bundleSelect'] );
            //Partial payment
            Route::post( 'add-payment/{sales_id}', [ProductPosSaleController::class, 'addPayment'] );
            Route::match( ['POST', 'PUT', 'PATCH'], 'update-due/{id}', [ProductPosSaleController::class, 'updateDue'] );
            Route::get( 'customer-dues/{customer_id}', [ProductPosSaleController::class, 'customerDues'] );
            Route::get( 'payment-history', [ProductPosSaleController::class, 'paymentHistory'] );

            // Installment management (separate from due management)
            Route::get( 'installments', [PosInstallmentController::class, 'index'] );
            Route::get( 'installments/order/{sale_id}', [PosInstallmentController::class, 'show'] );
            Route::get( 'installments/{installment_id}', [PosInstallmentController::class, 'showInstallment'] );
            Route::post( 'installments/{installment_id}/add-payment', [PosInstallmentController::class, 'addPayment'] );
            Route::get( 'installments/{installment_id}/payment-history', [PosInstallmentController::class, 'paymentHistory'] );
            Route::get( 'customer-installments/{customer_id}', [PosInstallmentController::class, 'customerInstallments'] );
        } );

        Route::prefix( 'tenant-barcode' )->group( function () {
            Route::post( 're-generate', [BarcodeController::class, 'reGenerate'] );
            Route::post( 'generate', [BarcodeController::class, 'generate'] );
            Route::get( 'manage', [BarcodeController::class, 'manage'] );
        } );

        //Pos Sales Return Route
        Route::prefix( 'tenant-product-pos-sales-return' )->group( function () {
            Route::get( '/', [PosSaleReturnController::class, 'returnList'] );
            Route::get( 'details/{id}', [PosSaleReturnController::class, 'returnListDetails'] );
            Route::post( '/{id}', [PosSaleReturnController::class, 'returnPosSaleProduct'] );
        } );
        // Product damage
        Route::prefix( 'tenant-product-damage' )->group( function () {
            Route::get( '/', [DamageController::class, 'index'] );
            Route::post( '/store', [DamageController::class, 'store'] );
        } );

        //Pos Sales wastage Return Route
        Route::prefix( 'tenant-product-wastage' )->group( function () {
            Route::post( '/store', [PosSaleReturnController::class, 'returnPosSaleWastageProduct'] );
            Route::get( 'get-invoice', [PosSaleReturnController::class, 'getInvoice'] );
            Route::get( 'show/{id}', [PosSaleReturnController::class, 'returnListDetails'] );
            Route::get( '/', [PosSaleReturnController::class, 'wastageReturnList'] );
        } );

        Route::prefix( 'tenant-coupons' )->group( function () {
            Route::get( 'list', [CouponListController::class, 'index'] );
            Route::post( 'request-send', [CouponRequestController::class, 'store'] );
            Route::get( 'request-list', [CouponRequestController::class, 'getcouponrequest'] );
        } );

        //Report Route
        Route::prefix( 'tenant-report' )->group( function () {
            Route::get( 'stock', [ReportController::class, 'stockReport'] );
            Route::get( 'stock-shortage', [ReportController::class, 'stockShortageReport'] );
            Route::get( 'sales', [ReportController::class, 'salesReport'] );
            Route::get( 'due-sales', [ReportController::class, 'dueSalesReport'] );
            Route::get( 'purchase', [ReportController::class, 'purchaseReport'] );
            Route::get( 'warehouse', [ReportController::class, 'warehouseReport'] );
            Route::get( 'top-repeat-customer', [ReportController::class, 'topRepeatCustomer'] );
            Route::get( 'sales-report-variant', [ReportController::class, 'salesReportVariant'] );
            Route::get( 'sales-report-product-id', [ReportController::class, 'getProductIdsFromSalesDetails'] );
            Route::get( 'sales-report-daily-product-wise', [ReportController::class, 'salesReportDailyProductWise'] );

        } );

        // Employee & role-permission (merchant and dropshipper tenants)
        Route::prefix( 'tenant-employee' )->group( function () {
            Route::get( 'manage', [TenantEmployeeController::class, 'index'] );
            Route::get( 'create', [TenantEmployeeController::class, 'create'] );
            Route::post( 'store', [TenantEmployeeController::class, 'store'] );
            Route::get( 'show/{id}', [TenantEmployeeController::class, 'show'] );
            Route::post( 'update/{id}', [TenantEmployeeController::class, 'update'] );
            Route::delete( 'delete/{id}', [TenantEmployeeController::class, 'delete'] );
            Route::get( 'status/{id}', [TenantEmployeeController::class, 'status'] );
            Route::get( 'permissions', [TenantEmployeeController::class, 'permissions'] );
        } );

        Route::prefix( 'tenant-role-permission' )->group( function () {
            Route::get( 'manage', [TenantEmployeeController::class, 'indexRole'] );
            Route::post( 'store', [TenantEmployeeController::class, 'storeRole'] );
            Route::get( 'show/{id}', [TenantEmployeeController::class, 'showRole'] );
            Route::post( 'update/{id}', [TenantEmployeeController::class, 'updateRole'] );
            Route::delete( 'delete/{id}', [TenantEmployeeController::class, 'deleteRole'] );
        } );

        Route::prefix( 'tenant-product-review' )->group( function () {
            Route::get( 'manage', [ProductReviewController::class, 'adminIndex'] );
            Route::post( 'status/{id}', [ProductReviewController::class, 'updateStatus'] );
            Route::post( 'approve/{id}', [ProductReviewController::class, 'approve'] );
            Route::post( 'hide/{id}', [ProductReviewController::class, 'hide'] );
            Route::delete( 'delete/{id}', [ProductReviewController::class, 'destroy'] );
        } );


        Route::prefix( 'tenant-subscription' )->group( function () {
            // Same packages admin creates via POST /api/admin/custom-package
            Route::get( 'custom-package', [SubscriptionPackageController::class, 'index'] );
            Route::get( 'custom-package/{id}', [SubscriptionPackageController::class, 'show'] );
            Route::get( 'buy/subscription/{id}', [BuySubscription::class, 'buy'] );
            Route::post( 'apply/coupon', [BuySubscription::class, 'coupon'] );
            Route::post( 'buy-subscription', [BuySubscription::class, 'buysubscription'] );
            Route::post( 'renew-subscription', [RenewController::class, 'store'] );
        } );

        Route::get( 'tenant-addons', [TenantAddonController::class, 'index'] );
        Route::get( 'tenant-addons/installed', [TenantAddonController::class, 'installed'] );
        Route::post( 'tenant-addons/{addon}/activate', [TenantAddonController::class, 'activate'] );
        Route::post( 'tenant-addons/{addon}/deactivate', [TenantAddonController::class, 'deactivate'] );

        Route::prefix( 'tenant-advertise' )->group( function () {
            Route::get( '/', [AdvertiseController::class, 'index'] );
            Route::get( 'count', [AdvertiseController::class, 'advertiseCount'] );
            Route::get( '/{id}', [AdvertiseController::class, 'show'] );
        } );

        Route::prefix( 'tenant-service' )->group( function () {
            Route::apiResource( '/order', ServiceOrderController::class );

            Route::resource( '/', TenantServiceController::class );
            Route::get( '/view/{id}', [TenantServiceController::class, 'view'] );
            Route::post( '/edit/{id}', [TenantServiceController::class, 'edit'] );
            Route::delete( '/delete/{id}', [TenantServiceController::class, 'delete'] );

            Route::get( '/count', [TenantServiceController::class, 'serviceCount'] );
            Route::get('buy-count', [TenantServiceController::class, 'serviceBuyCount'] );
            Route::get( 'order/count', [TenantServiceOrderController::class, 'serviceOrderCount'] );

            Route::get( '/orders', [TenantServiceController::class, 'serviceorders'] );

            Route::post( '/status', [TenantServiceController::class, 'statusChange'] );

            Route::get( '/orders/view/{id}', [TenantServiceController::class, 'ordersview'] );
            Route::get( '/myorders/{id}', [TenantServiceController::class, 'singlemyorder'] );

            Route::get( '/category-subcategory', [TenantServiceController::class, 'categorysubcategory'] );
        } );

        // all sub categories
        Route::get( 'vendor-subcategories', [SubCategoryController::class, 'SubCategoryIndex'] );

        Route::post( 'recharge', [RechargeController::class, 'recharge'] );
        Route::get( 'payment-gateway/status', [RechargeController::class, 'gatewayStatus'] );

        // Per-tenant EPS / UddoktaPay credentials (product checkout).
        Route::prefix( 'tenant/payment-gateways' )->group( function () {
            Route::get( '/', [PaymentGatewaySettingController::class, 'index'] );
            Route::get( '{gateway}', [PaymentGatewaySettingController::class, 'show'] );
            Route::match( ['post', 'put', 'patch'], '{gateway}', [PaymentGatewaySettingController::class, 'upsert'] );
            Route::delete( '{gateway}', [PaymentGatewaySettingController::class, 'destroy'] );
        } );
        Route::get( 'transition-history', [HistoryController::class, 'index'] );

        Route::get( 'tenant-withdraw-history/{status?}', [WithdrawController::class, 'index'] );
        Route::post( 'tenant-withdraw-money', [WithdrawController::class, 'withdraw'] );

        Route::get( 'tenant-all-banks', [BankController::class, 'index'] );


        Route::post( 'frontend-order-create', [TenantOrderController::class, 'store'] );

        Route::prefix( 'dropshipper' )->group( function () {
            Route::get( 'request-count-{status?}', [RequestProductController::class, 'affiliateRequestCount'] );
            Route::get( 'request/product/pending', [RequestProductController::class, 'RequestPending'] );
            Route::get( 'request/product/active', [RequestProductController::class, 'RequestActive'] );
            Route::get( 'request/product/all', [RequestProductController::class, 'RequestAll'] );
            Route::get( 'request/product/rejected', [RequestProductController::class, 'RequestRejected'] );
            Route::get( 'request/product/view/{id}', [RequestProductController::class, 'RequestView'] );
            Route::post( 'request/product-update/{tenant_id}/{id}', [RequestProductController::class, 'RequestUpdate'] );
            Route::get( 'membership-expire-product', [RequestProductController::class, 'membershipexpireactiveproduct'] );
            Route::get( 'membership-expire-product-count', [RequestProductController::class, 'membershipexpireactiveproductCount'] );

            Route::get( 'assignable-dropshippers', [DropshipperAssignmentController::class, 'dropshippers'] );
            Route::get( 'assignable-dropshippers/{tenantId}', [DropshipperAssignmentController::class, 'dropshipper'] );
            Route::get( 'assignments', [DropshipperAssignmentController::class, 'index'] );
            Route::post( 'assignments', [DropshipperAssignmentController::class, 'store'] );
            Route::post( 'assignments/{id}/revoke', [DropshipperAssignmentController::class, 'revoke'] );
            Route::get( 'product-settings/{productId}', [DropshipperAssignmentController::class, 'productSettings'] );
            Route::post( 'product-settings/{productId}', [DropshipperAssignmentController::class, 'updateProductSettings'] );
            Route::post( 'category-settings/{categoryId}', [DropshipperAssignmentController::class, 'updateCategorySettings'] );
            } );

        //supportbox route

        Route::prefix( 'tenant-support' )->group( function () {
            Route::resource( '/', SupportBoxController::class );
            Route::get( 'show/{id}', [SupportBoxController::class, 'show'] );
            Route::post( 'ticket-review', [SupportBoxController::class, 'review'] );
            Route::get( 'count', [SupportBoxController::class, 'supportCount'] );
            Route::post( 'ticket-replay', [SupportBoxController::class, 'supportreplay'] );
            Route::get( 'ticket-replay-count', [SupportBoxController::class, 'supportReplyCount'] );

            Route::get( 'category', [SupportBoxCategoryController::class, 'index'] );
            Route::get( 'sub-category/{id}', [SupportBoxCategoryController::class, 'ticketcategorytoproblem'] );
        } );

        // Merchant ↔ affiliate chat (tenant DB messages; same flow as central API, for tenant-auth users)
        Route::prefix( 'tenant-chat' )->group( function () {
            Route::get( 'conversation', [TenantConversationController::class, 'index'] );
            Route::post( 'messages/send', [TenantMessageController::class, 'sendMessage'] );
            Route::get( 'messages/{tenant_id}', [TenantMessageController::class, 'getMessages'] );
            Route::post( 'chat-report/{id}', [TenantMessageController::class, 'chatReport'] );
        } );

        Route::post( 'tenant/create-advertise', [AdvertiseController::class, 'store'] );
        Route::get( 'all-advertise', [AdvertiseController::class, 'index'] );
        Route::get( 'advertise-count', [AdvertiseController::class, 'advertiseCount'] );
        Route::get( 'advertise/{id}', [AdvertiseController::class, 'show'] );


        Route::prefix( 'notification' )->group( function () {
            Route::get( '/', [NotificationController::class, 'notification'] );
            Route::get( '/mark-as-read/{id}', [NotificationController::class, 'markAsRead'] );
            Route::get( '/mark-as-read-all', [NotificationController::class, 'markAsReadAll'] );
        } );

        Route::get( 'my-note', [NoteController::class, 'myNote'] );

        Route::prefix('tenant')->group(function () {
            Route::get('cms', [CmsController::class, 'index']);
            Route::post('cms', [CmsController::class, 'update']);
            Route::get('cms/header-footer', [CmsController::class, 'headerFooter']);
            Route::post('cms/header-footer', [CmsController::class, 'saveHeaderFooter']);

            Route::get('banner', [BannerController::class, 'index']);
            Route::post('banner', [BannerController::class, 'store']);
            Route::post('banner/{id}', [BannerController::class, 'update']);
            Route::get('banner/{id}', [BannerController::class, 'show']);
            Route::delete('banner/{id}', [BannerController::class, 'destroy']);

            Route::get('content-service', [ContentServiceController::class, 'index']);
            Route::post('content-service', [ContentServiceController::class, 'store']);
            Route::post('content-service/{id}', [ContentServiceController::class, 'update']);
            Route::get('content-service/{id}', [ContentServiceController::class, 'show']);
            Route::delete('content-service/{id}', [ContentServiceController::class, 'destroy']);

            Route::get('offer', [OfferController::class, 'index']);
            Route::post('offer', [OfferController::class, 'store']);
            Route::post('offer/{id}', [OfferController::class, 'update']);
            Route::get('offer/{id}', [OfferController::class, 'show']);
            Route::delete('offer/{id}', [OfferController::class, 'destroy']);
        });

        Route::prefix( 'tenant-dropshipper' )->group( function () {

            Route::get( 'single/product/{tenant_id}/{id}', [SingleProductController::class, 'AffiliatorProductSingle'] );
            Route::post( 'single/product/add-profit/{id}', [SingleProductController::class, 'AffiliatorProductSingleAddProfit'] );
            Route::get( 'single/active/product/{id}', [SingleProductController::class, 'AffiliatoractiveProduct'] );
            Route::post( 'request/product/{tenant_id}/{id?}', [AffiliateProductStatusController::class, 'AffiliatorProductRequest'] );
            Route::get( 'single/page/{id}', [SingleProductController::class, 'AffiliatorProductSinglePage'] );
            Route::post( 'add-to-cart', [CartController::class, 'addtocart'] );
            Route::get( 'cart', [CartController::class, 'cart'] );
            Route::get( 'cart/{tenant_id}/{id}', [CartController::class, 'affiliatorCart'] );
            Route::delete( 'delete-cartitem/{cart_id}', [CartController::class, 'deleteCartitem'] );
            Route::get( 'products', [AffiliateProductStatusController::class, 'AffiliatorProducts'] );


            Route::post( 'order-create', [OrderController::class, 'store'] );


            Route::get( 'all-orders', [OrderController::class, 'AllOrders'] );
            Route::get( 'pending-orders', [OrderController::class, 'pendingOrders'] );
            Route::get( 'progress-orders', [OrderController::class, 'ProgressOrders'] );
            Route::get( 'received-orders', [OrderController::class, 'receivedOrders'] );
            Route::get( 'delivered-orders', [OrderController::class, 'DeliveredOrders'] );
            Route::get( 'cancel-orders', [OrderController::class, 'CanceldOrders'] );
            Route::get( 'hold-orders', [OrderController::class, 'HoldOrders'] );
            Route::get( 'product-processing', [OrderController::class, 'ProductProcessing'] );
            Route::get( 'order-ready', [OrderController::class, 'OrderReady'] );
            Route::get( 'order-return', [OrderController::class, 'orderReturn'] );
            Route::get( 'order/view/{id}', [OrderController::class, 'orderView'] );



            // Done order related routes


            Route::get( 'pending-balance', [BalanceController::class, 'PendingBalance'] );
            Route::get( 'active-balance', [BalanceController::class, 'ActiveBalance'] );

            // Route::get( 'profile', [ProfileController::class, 'AffiliatorProfile'] );
            // Route::post( 'update/profile', [ProfileController::class, 'AffiliatorUpdateProfile'] );

            Route::get( 'request/pending/product', [AffiliateProductStatusController::class, 'AffiliatorProductPendingProduct'] );
            Route::get( 'request/active/product', [AffiliateProductStatusController::class, 'AffiliatorProductActiveProduct'] );
            Route::get( 'vendor-expire-products', [AffiliateProductStatusController::class, 'vendorexpireproducts'] );
            Route::get( 'request/reject/product', [AffiliateProductStatusController::class, 'AffiliatorProductRejct'] );

            //pending balance
            // Route::get( 'balance/history/{status?}', [PendingBalanceController::class, 'balance'] );

            //bank show
            // Route::get( 'banks', [AffiliateBankController::class, 'index'] );

            // Route::post( 'withdraw-post', [WithdrawController::class, 'withdraw'] );
            // Route::get( 'all-withdraw/{status?}', [WithdrawController::class, 'index'] );

            Route::get( 'dashboard-datas', [AffiliateDashboardController::class, 'index'] );
            Route::get( 'order-vs-comission', [AffiliateDashboardController::class, 'orderVsRevenue'] );
            Route::post( 'product-rating', [ProductRatingController::class, 'rating'] );


            // Route::post( 'get-token', [AffiliateDashboardController::class, 'getToken'] );
            Route::post( 'get-cities/{tenant_id?}', [AffiliateDashboardController::class, 'getCities'] );
            Route::post( 'get-zones/{city_id}/{tenant_id?}', [AffiliateDashboardController::class, 'getZones'] );
            Route::post( 'get-area/{zone_id}/{tenant_id?}', [AffiliateDashboardController::class, 'getArea'] );
            Route::post( 'new-order/{tenant_id?}', [AffiliateDashboardController::class, 'newShipmentOrder'] );
        } );

    } );
} );

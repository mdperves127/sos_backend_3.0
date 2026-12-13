<?php

namespace App\Services;

use App\Enums\Status;
use App\Models\AdvancePayment;
use App\Models\Cart;
use App\Models\CourierCredential;
use App\Models\Order;
use App\Models\OrderDeliveryToCourier;
use App\Models\PendingBalance;
use App\Models\Product;
use App\Models\ProductDetails;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Tenant;
use App\Models\TenantCoupon;
use App\Models\ProductBundle;
use App\Services\CrossTenantQueryService;
use App\Services\TenantCouponService;
use App\Services\BundleInventoryService;
use App\Service\Vendor\ProductVariantService;
use App\Services\ProductPreOrderService;
use App\Models\ProductPreOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Class ProductCheckoutService.
 */
class ProductCheckoutService {

    static function store( $cartId, $productid, $totalquantity, $userid, $datas, $paymentprocess = 'aamarpay', $merchantTenantId = null, $placingTenantId = null, $orderMedia = null, $tenantCoupon = null, $couponDiscount = 0 ) {

        try {
            // Merchant tenant = where the product/order row lives (cart->tenant_id).
            if ( !$merchantTenantId ) {
                $cartTemp = Cart::find( $cartId );
                if ( !$cartTemp || !$cartTemp->tenant_id ) {
                    return response()->json( [
                        'status'  => 400,
                        'message' => 'Cart not found or missing tenant information',
                    ] );
                }
                $merchantTenantId = $cartTemp->tenant_id;
            }

            // Placing tenant = who created the order (dropshipper tenant on affiliate checkout).
            $resolvedPlacingTenantId = $placingTenantId
                ?? ( function_exists( 'tenant' ) && tenant() ? tenant()->id : null );

            $tenant = Tenant::on('mysql')->find( $merchantTenantId );
            if ( !$tenant ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'Tenant not found',
                ] );
            }

            // Configure merchant tenant database connection.
            $connectionName = CrossTenantQueryService::connectionForTenant( $tenant );

            // Get cart from current tenant's database (carts are stored in dropshipper tenant, not product tenant)
            $cart = Cart::find( $cartId );

                if ( !$cart ) {
                    return response()->json( [
                        'status'  => 404,
                        'message' => 'Cart not found',
                    ] );
                }

            $bundle = null;
            if ( ! empty( $cart->bundle_id ) ) {
                $bundle = ProductBundle::on( $connectionName )
                    ->with( 'items' )
                    ->where( 'id', $cart->bundle_id )
                    ->where( 'status', 'active' )
                    ->first();

                if ( ! $bundle ) {
                    // Same-connection fallback for merchant storefront carts.
                    $bundle = ProductBundle::with( 'items' )
                        ->where( 'id', $cart->bundle_id )
                        ->where( 'status', 'active' )
                        ->first();
                }

                if ( ! $bundle || $bundle->items->isEmpty() ) {
                    return response()->json( [
                        'status'  => 404,
                        'message' => 'Bundle not found or inactive',
                    ] );
                }

                // Orders.product_id is required — use first component product.
                $productid = (int) $bundle->items->first()->product_id;
            }

            // Get product from product's tenant database (request tenant - cart->tenant_id)
            $product = CrossTenantQueryService::getSingleRecordFromTenant(
                $merchantTenantId,
                Product::class,
                function ( $query ) use ( $productid ) {
                    $query->where( 'id', $productid );
                }
            );

            if ( !$product ) {
                return response()->json( [
                    'status'  => 404,
                    'message' => 'Product not found',
                ] );
            }

            $categoryId = $cart->category_id;
            $couponAppliedInStore = false;
            $savedOrders          = [];

            $dropshipperDetail = self::resolveDropshipperProductDetail(
                $orderMedia,
                $resolvedPlacingTenantId,
                $merchantTenantId,
                $productid
            );
            $unitProfitAmount = $dropshipperDetail
                ? DropshipperPricingService::unitMargin( $product, $dropshipperDetail )
                : 0.0;
            $hasPriceSnapshot = Schema::connection( $connectionName )->hasColumn( 'orders', 'dropshipper_selling_price' );

            foreach ( $datas as $data ) {
                $data     = (array) $data;
                $variants = is_array( $data['variants'] ?? null ) ? $data['variants'] : [];
                $totalqty = self::resolveLineQuantity( $data, $variants, (int) $totalquantity );

                $isPreOrderProduct = ProductPreOrderService::isPreOrderProduct( $product );
                $preOrderSettings  = null;

                $is_unlimited = $bundle
                    ? 0
                    : ( $isPreOrderProduct
                        ? 1
                        : ( ( $cart->purchase_type == 'single' || $product->is_connect_bulk_single == 1 ) ? 0 : 1 ) );

                // Get vendor balance from product's tenant database using CrossTenantQueryService connection
                $vendor_balance = DB::connection($connectionName)->table('users')
                    ->where('id', $product->user_id)
                    ->first();

                $afi_amount = $totalqty * $cart->amount;

                $profit_amount = round( $unitProfitAmount * $totalqty, 2 );

                $vendorBalanceValue = ($vendor_balance && property_exists($vendor_balance, 'balance'))
                    ? $vendor_balance->balance
                    : 0;

                if ( $vendorBalanceValue >= $afi_amount ) {
                    $status = Status::Pending->value;
                } else {
                    $status = Status::Hold->value;
                }

                $isDropshipperWebsite = StorefrontCheckoutService::isDropshipperWebsiteMedia( $orderMedia );
                $isDirectWebsiteOrder = ! $isDropshipperWebsite && (
                    $userid <= 0
                    || in_array( $orderMedia, ['website', 'website-guest'], true )
                );

                if ( $orderMedia === 'website-guest' ) {
                    $afi_amount = 0;
                    $userid = 0;
                }

                if ( $isDirectWebsiteOrder ) {
                    $status = Status::Pending->value;
                }

                // Dropshipper storefront only — merchant website/guest stays pending/hold
                if (
                    (
                        in_array( $orderMedia, ['website', 'website-guest'], true )
                        || $isDropshipperWebsite
                    )
                    && function_exists( 'tenant' )
                    && tenant()
                    && ( tenant()->type ?? null ) === 'dropshipper'
                ) {
                    $status = Status::WaitingForDropshipperApproval->value;
                }

                $totalAmount         = convertfloat( $cart->product_price ) * convertfloat( $totalqty );
                $totaladvancepayment = $cart->advancepayment * $totalqty;

                // Dropshipper checkout uses the admin delivery charge for the selected area.
                $deliveryCharge = isset($data['delivery_charge']['charge'])
                    ? $data['delivery_charge']['charge']
                    : (isset($data['delivery_charge']) && is_numeric($data['delivery_charge'])
                        ? $data['delivery_charge']
                        : 0);

                if ( DeliveryChargeCatalog::isDropshipperStorefront() ) {
                    $areaId = (int) ( $data['delivery_area_id'] ?? 0 );
                    if ( $areaId > 0 ) {
                        $adminCharge = DeliveryChargeCatalog::findActiveAdmin( $areaId );
                        if ( ! $adminCharge ) {
                            return response()->json( [
                                'status'  => 422,
                                'message' => 'Invalid delivery area',
                            ], 422 );
                        }
                        $deliveryCharge = (float) $adminCharge->charge;
                    }
                }

                $totalDue = ( $totalAmount + $deliveryCharge ) - $totaladvancepayment;

                $saleDiscount = 0.0;
                if ( ! $couponAppliedInStore && $tenantCoupon instanceof TenantCoupon && $couponDiscount > 0 ) {
                    $saleDiscount = min( (float) $couponDiscount, max( 0, $totalDue ) );
                }
                if ( $saleDiscount > 0 ) {
                    $totalDue = max( 0, $totalDue - $saleDiscount );
                }

                $customerUserId = $userid > 0 ? $userid : null;

                // Generate unique order_id using the tenant connection
                $orderId = self::generateUniqueOrderId($connectionName);

                // Create order directly in the tenant database (cart->tenant_id is the product tenant)
                $order = new Order();
                $order->setConnection($connectionName);
                $order->order_id            = $orderId;
                $order->user_id             = $customerUserId;
                $order->vendor_id           = $product->user_id;
                $order->affiliator_id       = $afi_amount > 0
                    ? ( $userid > 0 ? $userid : StorefrontCheckoutService::dropshipperOwnerUserId( $resolvedPlacingTenantId ) )
                    : 0;
                $order->product_id          = $product->id;
                $order->name                = $data['name'];
                $order->phone               = $data['phone'];
                $order->email               = isset( $data['email'] ) && trim( (string) $data['email'] ) !== ''
                    ? trim( (string) $data['email'] )
                    : null;
                $order->city                = $data['city'] ?? null;
                $order->address             = $data['address'];
                $order->variants            = $variants;
                if ( $bundle ) {
                    $order->variants = array_values( array_merge(
                        is_array( $variants ) ? $variants : [],
                        [[
                            'is_bundle'    => true,
                            'bundle_id'    => $bundle->id,
                            'bundle_name'  => $bundle->name,
                            'bundle_price' => (float) $bundle->bundle_price,
                            'components'   => $bundle->items->map( fn ( $item ) => [
                                'product_id' => (int) $item->product_id,
                                'quantity'   => (int) $item->quantity,
                            ] )->values()->all(),
                        ]]
                    ) );
                }
                $order->afi_amount          = $afi_amount;
                $order->profit_amount       = $profit_amount;
                if ( $hasPriceSnapshot && $dropshipperDetail ) {
                    $order->dropshipper_base_price    = round( (float) convertfloat( $cart->product_price ), 2 );
                    $order->dropshipper_selling_price = round( $order->dropshipper_base_price + $unitProfitAmount, 2 );
                }
                $order->product_amount      = $totalAmount;
                $order->due_amount          = $totalDue;
                $order->status              = $status;
                $order->category_id         = $categoryId;
                $order->qty                 = $totalqty;
                $order->totaladvancepayment = $totaladvancepayment;
                $order->is_unlimited        = $is_unlimited;
                $order->delivery_charge     = $deliveryCharge;
                $order->paid_amount         = $totaladvancepayment;
                if ( $isPreOrderProduct && ! $bundle ) {
                    $order->is_pre_order = true;
                    $order->pre_order_payment_type = $cart->pre_order_payment_type
                        ?? ( abs( (float) $cart->advancepayment - (float) $cart->product_price ) < 0.01 ? 'full' : 'advance' );
                }
                if ( $saleDiscount > 0 && $tenantCoupon instanceof TenantCoupon ) {
                    $order->sale_discount = $saleDiscount;
                    $order->coupon_code   = $tenantCoupon->code;
                }
                if ( $orderMedia !== null && $orderMedia !== '' ) {
                    if ( StorefrontCheckoutService::isDropshipperWebsiteMedia( $orderMedia ) ) {
                        StorefrontCheckoutService::ensureDropshipperWebsiteOrderMedia( $connectionName );
                    }
                    $order->order_media = $orderMedia;
                }
                if ( $resolvedPlacingTenantId ) {
                    $order->tenant_id = $resolvedPlacingTenantId;
                }

                try {
                    DB::connection( $connectionName )->transaction( function () use (
                        $connectionName,
                        $productid,
                        $totalqty,
                        $variants,
                        $cart,
                        $product,
                        $order,
                        $orderMedia,
                        $bundle,
                        $isPreOrderProduct,
                        &$preOrderSettings
                    ) {
                        if ( $isPreOrderProduct && ! $bundle ) {
                            $preOrderSettings = ProductPreOrderService::reserveQuantity(
                                $connectionName,
                                (int) $productid,
                                (int) $totalqty
                            );
                            $order->expected_delivery_date = optional( $preOrderSettings->expected_delivery_date )->format( 'Y-m-d' );
                        }

                        $order->save();

                        if ( $bundle ) {
                            BundleInventoryService::decrementForSaleOnConnection(
                                $connectionName,
                                $bundle,
                                (int) $totalqty,
                                (int) ( $product->user_id ?? $product->vendor_id ?? 0 ) ?: null
                            );
                        } else {
                            self::decreaseProductStock( $connectionName, $productid, $totalqty, $variants, $cart, $product, $orderMedia );
                        }
                    } );
                } catch ( ValidationException $e ) {
                    $message = collect( $e->errors() )->flatten()->first() ?: 'Pre-order checkout failed.';

                    return response()->json( [
                        'status'  => 400,
                        'message' => $message,
                        'errors'  => $e->errors(),
                    ], 400 );
                }

                $savedOrders[] = [
                    'id'       => (int) $order->id,
                    'order_id' => (string) $order->order_id,
                ];

                if ( $saleDiscount > 0 && $tenantCoupon instanceof TenantCoupon ) {
                    try {
                        TenantCouponService::recordUsage(
                            $tenantCoupon,
                            $saleDiscount,
                            (int) $order->id,
                            $customerUserId,
                            $data['email'] ?? null
                        );
                        $couponAppliedInStore = true;
                    } catch ( \Throwable $couponError ) {
                        Log::warning( 'Checkout coupon usage failed after order save', [
                            'order_id' => $order->order_id,
                            'message'  => $couponError->getMessage(),
                        ] );
                    }
                }

                self::createCheckoutSideRecords(
                    $connectionName,
                    $tenant,
                    $order,
                    $product,
                    $userid,
                    $data,
                    $totalqty,
                    $totaladvancepayment,
                    $afi_amount,
                    $orderMedia
                );

                if ( $isPreOrderProduct && ! $bundle && $customerUserId ) {
                    ProductPreOrderService::notifyCustomer( (int) $customerUserId, $order, 'placed' );
                }
            }

            $paymentHistoryUserId = $userid > 0 ? $userid : 1;
            $paymentHistoryContext = [];

            if ( $resolvedPlacingTenantId ) {
                $paymentHistoryContext = [
                    'entity_type' => 'tenant',
                    'tenant_id'   => $resolvedPlacingTenantId,
                    'user_id'     => $paymentHistoryUserId,
                ];
            } elseif ( function_exists( 'tenant' ) && tenant() ) {
                $paymentHistoryContext = [
                    'entity_type' => 'tenant',
                    'tenant_id'   => tenant()->id,
                    'user_id'     => $paymentHistoryUserId,
                ];
            }

            PaymentHistoryService::store(
                uniqid(),
                ( $cart->advancepayment * $totalquantity ),
                $paymentprocess,
                'Advance payment',
                '-',
                '',
                $paymentHistoryUserId,
                $paymentHistoryContext
            );

            // Delete cart from current tenant's database (carts are stored in dropshipper tenant, not product tenant)
            $cartToDelete = Cart::find( $cartId );

            if ( $cartToDelete ) {
                $cartToDelete->delete();
            }

            if ( $savedOrders === [] ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'Checkout data is missing. No order was created.',
                ], 400 );
            }

            return response()->json( [
                'status'   => 200,
                'message'  => 'Checkout successfully!',
                'order_id' => $savedOrders[0]['order_id'] ?? null,
                'orders'   => $savedOrders,
            ] );
        } catch ( \Exception $e ) {
            return response()->json( [
                'status'  => 500,
                'message' => $e->getMessage(),
            ] );
        }
    }

    /**
     * Generate unique order ID for a specific tenant database
     *
     * @param string $connectionName
     * @return string
     */
    private static function generateUniqueOrderId($connectionName)
    {
        do {
            $text = 'OR';
            $number = str_pad(mt_rand(1, 999999), 6, '0', STR_PAD_LEFT);
            $orderId = $text . $number;

            // Check if order_id exists in the tenant database
            $exists = DB::connection($connectionName)
                ->table('orders')
                ->where('order_id', $orderId)
                ->exists();
        } while ($exists);

        return $orderId;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $variants
     */
    private static function resolveLineQuantity( array $data, array $variants, int $totalquantity ): int {
        $totalqty = (int) collect( $variants )->sum( 'qty' );

        if ( $totalqty < 1 ) {
            $totalqty = (int) ( $data['qty'] ?? $data['product_qty'] ?? $data['quantity'] ?? $totalquantity );
        }

        if ( $totalqty < 1 ) {
            $totalqty = $totalquantity;
        }

        return max( 0, $totalqty );
    }

    /**
     * @param  array<string, mixed>  $variant
     */
    private static function resolveVariantQuantity( array $variant, int $fallbackQty ): int {
        $qty = (int) ( $variant['qty'] ?? $variant['quantity'] ?? 0 );

        return $qty > 0 ? $qty : max( 1, $fallbackQty );
    }

    /**
     * @param  array<int, array<string, mixed>>  $variants
     * @param  object  $product  Product model or stdClass from cross-tenant query
     */
    private static function decreaseProductStock(
        string $connectionName,
        int $productId,
        int $totalqty,
        array $variants,
        Cart $cart,
        object $product,
        ?string $orderMedia = null
    ): void {
        if ( ! self::shouldDecreaseStock( $cart, $product, $orderMedia ) ) {
            return;
        }

        if ( $variants === [] ) {
            $variants = [['qty' => $totalqty]];
        }

        $vendorId = (int) ( $product->vendor_id ?? $product->user_id ?? 0 );

        foreach ( $variants as $variant ) {
            $variant    = (array) $variant;
            $variantQty = self::resolveVariantQuantity( $variant, $totalqty );
            $variantId  = (int) ( $variant['variant_id'] ?? $variant['id'] ?? 0 ) ?: null;

            ProductVariantService::decrementStockOnConnection(
                $connectionName,
                $productId,
                ProductVariantService::normalizeNullableId( self::resolveCheckoutAttributeId( $variant, 'unit', 'unit_id' ) ),
                ProductVariantService::normalizeNullableId( self::resolveCheckoutSizeId( $variant ) ),
                ProductVariantService::normalizeNullableId( self::resolveCheckoutAttributeId( $variant, 'color', 'color_id' ) ),
                $variantQty,
                $variantId,
                $vendorId > 0 ? $vendorId : null
            );
        }
    }

    private static function shouldDecreaseStock( Cart $cart, object $product, ?string $orderMedia ): bool {
        if ( ProductPreOrderService::isPreOrderProduct( $product ) ) {
            return false;
        }

        $purchaseType = trim( (string) ( $cart->purchase_type ?? '' ) );

        if ( $purchaseType === '' ) {
            $purchaseType = ( $product->selling_type ?? 'single' ) === 'bulk' ? 'bulk' : 'single';
        }

        if ( in_array( $orderMedia, ['website', 'website-guest', 'Direct'], true ) ) {
            return $purchaseType === 'single' || (int) ( $product->is_connect_bulk_single ?? 0 ) === 1;
        }

        return $purchaseType === 'single' || (int) ( $product->is_connect_bulk_single ?? 0 ) === 1;
    }

    /**
     * @param  array<string, mixed>  $variant
     */
    private static function resolveCheckoutAttributeId( array $variant, string $key, ?string $flatKey = null ): mixed {
        $value = $variant[$key] ?? ( $flatKey ? ( $variant[$flatKey] ?? null ) : null );

        if ( is_array( $value ) ) {
            return $value['id'] ?? null;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $variant
     */
    private static function resolveCheckoutSizeId( array $variant ): mixed {
        return self::resolveCheckoutAttributeId( $variant, 'size', 'size_id' )
            ?? self::resolveCheckoutAttributeId( $variant, 'variation', 'variation_id' );
    }

    /**
     * Optional post-checkout records. Failures are logged but do not roll back the order.
     *
     * @param  object  $product
     * @param  array<string, mixed>  $data
     */
    private static function createCheckoutSideRecords(
        string $connectionName,
        Tenant $tenant,
        Order $order,
        object $product,
        int $userid,
        array $data,
        int $totalqty,
        float $totaladvancepayment,
        float $afi_amount,
        ?string $orderMedia
    ): void {
        $vendorId = $product->user_id ?? $product->vendor_id ?? null;

        try {
            $courierCredentials = CrossTenantQueryService::queryTenant(
                $tenant,
                CourierCredential::class,
                function ( $query ) use ( $vendorId ) {
                    $query->where( 'vendor_id', $vendorId )
                        ->where( 'status', 'active' )
                        ->where( 'default', 'yes' );
                }
            );

            if ( $courierCredentials->isNotEmpty() ) {
                $defaultCourier = $courierCredentials->first();
                $isPathao       = CrossTenantQueryService::queryTenant(
                    $tenant,
                    CourierCredential::class,
                    function ( $query ) use ( $vendorId ) {
                        $query->where( 'vendor_id', $vendorId )
                            ->where( 'status', 'active' )
                            ->where( 'default', 'yes' )
                            ->where( 'courier_name', 'pathao' );
                    }
                )->isNotEmpty();
                $isRedx = CrossTenantQueryService::queryTenant(
                    $tenant,
                    CourierCredential::class,
                    function ( $query ) use ( $vendorId ) {
                        $query->where( 'vendor_id', $vendorId )
                            ->where( 'status', 'active' )
                            ->where( 'default', 'yes' )
                            ->where( 'courier_name', 'redx' );
                    }
                )->isNotEmpty();

                $delivery = new OrderDeliveryToCourier();
                $delivery->setConnection( $connectionName );
                $delivery->order_id            = $order->id;
                $delivery->vendor_id           = $vendorId;
                $delivery->affiliator_id       = $userid;
                $delivery->merchant_order_id   = $order->order_id;
                $delivery->recipient_name      = $data['name'];
                $delivery->recipient_phone     = $data['phone'];
                $delivery->recipient_address   = $data['address'];
                $delivery->courier_id          = $data['courier_id'] ?? $defaultCourier?->id;
                $delivery->item_weight         = $data['item_weight'] ?? null;
                $delivery->recipient_city      = $isPathao ? ( $data['city_id'] ?? null ) : null;
                $delivery->recipient_zone      = $isPathao ? ( $data['zone_id'] ?? null ) : null;
                $delivery->recipient_area      = $isPathao ? ( $data['area_id'] ?? null ) : ( $isRedx ? ( $data['area_id'] ?? null ) : null );
                $delivery->area_name           = $isRedx ? ( $data['area_name'] ?? null ) : null;
                $delivery->delivery_type       = 48;
                $delivery->item_type           = $data['item_type'] ?? null;
                $delivery->special_instruction = $data['special_instruction'] ?? null;
                $delivery->item_quantity       = $data['item_quantity'] ?? $totalqty;
                $delivery->amount_to_collect   = $order->due_amount;
                $delivery->item_description    = $data['item_description'] ?? null;
                $delivery->save();
            }
        } catch ( \Throwable $e ) {
            Log::warning( 'Checkout courier record failed after order save', [
                'order_id' => $order->order_id,
                'message'  => $e->getMessage(),
            ] );
        }

        if ( $totaladvancepayment > 0 ) {
            try {
                $advance = new AdvancePayment();
                $advance->setConnection( $connectionName );
                $advance->vendor_id    = $vendorId;
                $advance->affiliate_id = $userid;
                $advance->product_id   = $product->id;
                $advance->qty          = $totalqty;
                $advance->amount       = $totaladvancepayment;
                $advance->order_id     = $order->id;
                $advance->save();
            } catch ( \Throwable $e ) {
                Log::warning( 'Checkout advance payment record failed after order save', [
                    'order_id' => $order->order_id,
                    'message'  => $e->getMessage(),
                ] );
            }
        }

        $isDropshipperWebsite = StorefrontCheckoutService::isDropshipperWebsiteMedia( $orderMedia );
        $isDirectWebsiteOrder = ! $isDropshipperWebsite && (
            $userid <= 0
            || in_array( $orderMedia, ['website', 'website-guest'], true )
        );
        $pendingUserId = $userid > 0 ? $userid : (int) ( $order->affiliator_id ?? 0 );

        if ( ! $isDirectWebsiteOrder && $pendingUserId > 0 && $afi_amount > 0 ) {
            try {
                $pending = new PendingBalance();
                $pending->setConnection( $connectionName );
                $pending->affiliator_id = $pendingUserId;
                $pending->product_id    = $product->id;
                $pending->order_id      = $order->id;
                $pending->qty           = $totalqty;
                $pending->amount        = $afi_amount;
                $pending->status        = Status::Pending->value;
                $pending->save();
            } catch ( \Throwable $e ) {
                Log::warning( 'Checkout pending balance record failed after order save', [
                    'order_id' => $order->order_id,
                    'message'  => $e->getMessage(),
                ] );
            }
        }
    }

    /**
     * Active product_details row of the placing dropshipper (holds their selling price / margin).
     */
    private static function resolveDropshipperProductDetail(
        ?string $orderMedia,
        string|int|null $placingTenantId,
        string|int|null $merchantTenantId,
        $productId
    ): ?object {
        if ( ! in_array( $orderMedia, ['dropshipper', 'Affiliator', 'dropshipper-website', 'dropshipper-website-guest'], true ) ) {
            return null;
        }

        // Prefer current tenant product_details when checkout runs inside dropshipper context
        if ( function_exists( 'tenant' ) && tenant() && ( tenant()->type ?? null ) === 'dropshipper' ) {
            $detail = ProductDetails::query()
                ->where( 'product_id', $productId )
                ->where( 'status', 1 )
                ->when( $merchantTenantId, fn ( $q ) => $q->where( 'tenant_id', $merchantTenantId ) )
                ->first();

            if ( $detail ) {
                return $detail;
            }
        }

        if ( ! $placingTenantId ) {
            return null;
        }

        $detail = CrossTenantQueryService::getSingleRecordFromTenant(
            $placingTenantId,
            ProductDetails::class,
            function ( $query ) use ( $productId, $merchantTenantId ) {
                $query->where( 'product_id', $productId )
                    ->where( 'status', 1 );

                if ( $merchantTenantId ) {
                    $query->where( 'tenant_id', $merchantTenantId );
                }
            }
        );

        return $detail ?: null;
    }
}

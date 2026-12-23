<?php

namespace App\Services;

use App\Models\AdvancePayment;
use App\Models\CancelOrderBalance;
use App\Models\CourierCredential;
use App\Models\Order;
use App\Models\OrderDeliveryToCourier;
use App\Models\OrderDetails;
use App\Models\PendingBalance;
use App\Models\Product;
use App\Models\ProductBundle;
use App\Models\ProductDetails;
use App\Models\ProductVariant;
use App\Service\Vendor\ProductVariantService;
use App\Models\User;
use App\Models\WoocommerceCredential;
use App\Services\CrossTenantQueryService;
use App\Services\PathaoService;
use Exception;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\Tenant;
use App\Services\ProductPreOrderService;

/**
 * Class ProductOrderService.
 */
class ProductOrderService {
    static function orderStatus( $validatedData, $id ) {
        $order = Order::find( $id );

        if ( !$order ) {
            return response()->json( [
                'status'  => 404,
                'message' => 'Order not found.',
            ], 404 );
        }

        if ( auth()->check() ) {
            $ownerId = function_exists( 'vendorId' ) ? vendorId() : auth()->id();
            if ( (int) $order->vendor_id !== (int) $ownerId ) {
                return response()->json( [
                    'status'  => 403,
                    'message' => 'You are not authorized to update this order.',
                ], 403 );
            }
            if ( ! \App\Services\OrderEmployeeAssignmentService::canAccess( $order ) ) {
                return response()->json( [
                    'status'  => 403,
                    'message' => 'You are not authorized to update this order.',
                ], 403 );
            }
        }

        $status = $validatedData['status'] ?? request( 'status' );
        if ( !$status ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Status field is required.',
            ], 422 );
        }

        return match ( $status ) {
            'pending' => self::pendingdOrder( $order ),
            'cancel' => self::canceldOrder( $order ),
            'progress' => self::progressOrder( $order ),
            'courier', 'send_to_courier' => self::sendToCourier( $order ),
            'delivered' => self::deliveredOrder( $order ),
            'return' => self::returnOrder( $order ),
            'received' => self::receivedOrder( $order ),
            'ready' => self::productReady( $order ),
            'processing' => self::orderPreocessing( $order ),
            default => response()->json( [
                'status'  => 422,
                'message' => 'Invalid order status.',
            ], 422 ),
        };
    }

    protected static function notifyPreOrderStatus( $order, string $event = 'status_changed' ): void
    {
        if ( ! (bool) ( $order->is_pre_order ?? false ) ) {
            return;
        }

        ProductPreOrderService::notifyCustomer( (int) ( $order->user_id ?? 0 ), $order->fresh(), $event );
    }

    /**
     * Allowed next statuses from a given current status (same rules as ProductOrderRequest).
     *
     * @return array<string, array<int, string>>
     */
    protected static function statusTransitionMap(): array
    {
        return [
            'hold'       => ['cancel', 'pending'],
            'pending'    => ['cancel', 'received', 'progress', 'courier'],
            'received'   => ['cancel', 'processing', 'progress', 'courier'],
            'processing' => ['cancel', 'ready', 'courier'],
            'ready'      => ['cancel', 'progress', 'courier'],
            'progress'   => ['courier', 'return', 'delivered'],
            'courier'    => ['cancel', 'return', 'delivered'],
        ];
    }

    /**
     * Bulk change status for selected product orders.
     *
     * @param  array<int, mixed>  $ids
     */
    static function orderStatusBulk( array $ids, string $status, ?string $reason = null )
    {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( $id ) => $id > 0 ) ) );

        if ( $ids === [] ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Select at least one order.',
            ], 422 );
        }

        if ( count( $ids ) > 100 ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'You can update at most 100 orders at a time.',
            ], 422 );
        }

        $status = strtolower( trim( $status ) );
        if ( $status === 'send_to_courier' ) {
            $status = 'courier';
        }

        $allowedTargets = [
            'pending', 'cancel', 'progress', 'courier', 'delivered',
            'return', 'received', 'ready', 'processing',
        ];

        if ( ! in_array( $status, $allowedTargets, true ) ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Invalid order status.',
            ], 422 );
        }

        if ( in_array( $status, ['cancel', 'return'], true ) && ( $reason === null || trim( $reason ) === '' ) ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Reason is required for cancel/return.',
            ], 422 );
        }

        // Ensure cancel/return handlers can read reason from request().
        if ( $reason !== null ) {
            request()->merge( ['reason' => $reason, 'status' => $status] );
        } else {
            request()->merge( ['status' => $status] );
        }

        $transitions = self::statusTransitionMap();
        $results     = [];
        $updated     = 0;
        $skipped     = 0;
        $failed      = 0;

        foreach ( $ids as $id ) {
            $order = Order::find( $id );

            if ( ! $order ) {
                $failed++;
                $results[] = [
                    'id'      => $id,
                    'ok'      => false,
                    'status'  => 404,
                    'message' => 'Order not found.',
                ];
                continue;
            }

            if ( auth()->check() ) {
                $ownerId = function_exists( 'vendorId' ) ? vendorId() : auth()->id();
                if ( (int) $order->vendor_id !== (int) $ownerId
                    || ! \App\Services\OrderEmployeeAssignmentService::canAccess( $order ) ) {
                    $failed++;
                    $results[] = [
                        'id'       => (int) $order->id,
                        'order_id' => $order->order_id,
                        'ok'       => false,
                        'status'   => 403,
                        'message'  => 'You are not authorized to update this order.',
                    ];
                    continue;
                }
            }

            $currentStatus = strtolower( trim( (string) ( $order->status ?? '' ) ) );

            if ( in_array( $currentStatus, ['return', 'delivered', 'cancel'], true ) ) {
                $skipped++;
                $results[] = [
                    'id'              => (int) $order->id,
                    'order_id'        => $order->order_id,
                    'ok'              => false,
                    'status'          => 422,
                    'current_status'  => $currentStatus,
                    'message'         => 'Not possible to change current status',
                ];
                continue;
            }

            if ( ! isset( $transitions[$currentStatus] ) || ! in_array( $status, $transitions[$currentStatus], true ) ) {
                $skipped++;
                $results[] = [
                    'id'             => (int) $order->id,
                    'order_id'       => $order->order_id,
                    'ok'             => false,
                    'status'         => 422,
                    'current_status' => $currentStatus,
                    'message'        => 'Cannot change status from ' . ( $currentStatus ?: 'unknown' ) . ' to ' . $status,
                ];
                continue;
            }

            $response = self::orderStatus( ['status' => $status, 'reason' => $reason], $order->id );
            $http     = method_exists( $response, 'getStatusCode' ) ? (int) $response->getStatusCode() : 200;
            $body     = method_exists( $response, 'getData' ) ? (array) $response->getData( true ) : [];
            $message  = (string) ( $body['message'] ?? ( $http < 400 ? 'Updated.' : 'Failed.' ) );
            $ok       = $http < 400 && ( (int) ( $body['status'] ?? $http ) ) < 400;

            // Some helpers return JSON with status:400 and HTTP 200.
            if ( isset( $body['status'] ) && (int) $body['status'] >= 400 ) {
                $ok   = false;
                $http = (int) $body['status'];
            }

            if ( $ok ) {
                $updated++;
            } else {
                $failed++;
            }

            $results[] = [
                'id'             => (int) $order->id,
                'order_id'       => $order->order_id,
                'ok'             => $ok,
                'status'         => $http,
                'current_status' => $currentStatus,
                'new_status'     => $ok ? $status : $currentStatus,
                'message'        => $message,
            ];
        }

        return response()->json( [
            'status'  => 200,
            'message' => "Updated {$updated}, skipped {$skipped}, failed {$failed}.",
            'target'  => $status,
            'summary' => [
                'total'   => count( $ids ),
                'updated' => $updated,
                'skipped' => $skipped,
                'failed'  => $failed,
            ],
            'results' => $results,
        ], $failed > 0 && $updated === 0 && $skipped === 0 ? 400 : 200 );
    }

    static function canceldOrder( $order ) {

        DB::beginTransaction();
        try {
            $orderId        = $order->id;
            $previousStatus = $order->status;

            $order->reason = request( 'reason' );
            $order->update( ['status' => 'cancel', 'last_status' => 'cancel'] );

            $orderDetails = OrderDetails::where( 'order_id', $orderId )->get();
            if ( $orderDetails->isNotEmpty() ) {
                foreach ( $orderDetails as $orderDetail ) {
                    ProductVariantService::incrementStockOnConnection(
                        $order->getConnectionName(),
                        (int) $orderDetail->product_id,
                        ProductVariantService::normalizeNullableId( $orderDetail->unit_id ),
                        ProductVariantService::normalizeNullableId( $orderDetail->size_id ),
                        ProductVariantService::normalizeNullableId( $orderDetail->color_id ),
                        (int) $orderDetail->sub_qty,
                        null,
                        (int) ( $order->vendor_id ?? 0 ) ?: null
                    );
                }
            } elseif ( $previousStatus !== 'hold' ) {
                if ( self::isDropshipperOrderMedia( $order ) ) {
                    self::vendorBalanceBack( $order );
                    self::affiliateBalanceback( $order );
                }

                if ( ! self::restoreBundleStockIfNeeded( $order ) ) {
                    self::quantityadded( $order );
                }
            }

            self::cancelUnsettledCommission( $order );

            if ( $order->wc_order_no != null ) {
                $wcOrderNo = explode( "-", $order->wc_order_no )[1];
                if ( $wcOrderNo ) {
                    $data = self::wocommerceOrderStatusUpdate( $order->id, 'cancel', 'cancelled' );
                }
            }

            if ( (bool) ( $order->is_pre_order ?? false ) ) {
                ProductPreOrderService::releaseQuantity(
                    $order->getConnectionName() ?: config( 'database.default' ),
                    (int) $order->product_id,
                    (int) $order->qty
                );
                ProductPreOrderService::notifyCustomer( (int) ( $order->user_id ?? 0 ), $order, 'cancelled' );
            }

            DB::commit();
            return self::response( 'Order cancel successfull' );

        } catch ( \Exception $e ) {
            DB::rollBack();
            return response()->json( [
                'status'  => 400,
                'message' => $e->getMessage(),
            ] );
        }
    }

    static function affiliateBalanceback( $order ) {
        $advancepayment = AdvancePayment::where( 'order_id', $order->id )->first();

        if ( $advancepayment ) {
            CancelOrderBalance::create( [
                'user_id' => $order->affiliator_id,
                'balance' => $advancepayment->amount,
            ] );
        }
    }

    static function vendorBalanceBack( $order ) {
        $pendingBalance = self::orderPendingBalance( $order );
        if ( !$pendingBalance ) {
            return false;
        }

        CancelOrderBalance::create( [
            // 'user_id' => $order->vendor_id,
            'balance' => $pendingBalance->amount,
        ] );

        return true;
    }

    static function pendingdOrder( $order ) {

        $order->update( ['status' => 'pending', 'last_status' => 'pending'] );

        if ( $order->wc_order_no != null ) {
            $wcOrderNo = explode( "-", $order->wc_order_no )[1];
            if ( $wcOrderNo ) {
                $data = self::wocommerceOrderStatusUpdate( $order->id, 'pending', 'pending' );
            }
        }

        self::notifyPreOrderStatus( $order, 'confirmed' );

        return self::response( 'Order pending successfull!' );
    }

    static function receivedOrder( $order ) {
        DB::beginTransaction();

        try {
            $order->update( ['status' => 'received', 'last_status' => 'received'] );

            if ( self::orderRequiresAffiliateCommissionPayment( $order ) ) {
                $vendor = function_exists( 'tenant' ) && tenant()
                    ? Tenant::on( 'mysql' )->find( tenant()->id )
                    : null;

                if ( ! $vendor ) {
                    DB::rollBack();

                    return response()->json( [
                        'status'  => 500,
                        'message' => 'Tenant not found.',
                    ], 500 );
                }

                $afiAmount = (float) ( $order->afi_amount ?? 0 );
                if ( $afiAmount > 0 ) {
                    if ( (float) $vendor->balance < $afiAmount ) {
                        DB::rollBack();

                        return response()->json( [
                            'status'  => 400,
                            'message' => 'Balance not available!',
                        ], 400 );
                    }

                    $vendor->decrement( 'balance', $afiAmount );

                    PaymentHistoryService::store(
                        uniqid(),
                        $afiAmount,
                        'My wallet',
                        'Affiliate commission',
                        '-',
                        '',
                        auth()->id()
                    );
                }
            }

            DB::commit();
        } catch ( \Exception $e ) {
            DB::rollBack();

            return response()->json( [
                'status'  => 400,
                'message' => $e->getMessage(),
            ], 400 );
        }

        if ( $order->wc_order_no != null ) {
            $wcOrderNo = explode( "-", $order->wc_order_no )[1];
            if ( $wcOrderNo ) {
                $data = self::wocommerceOrderStatusUpdate( $order->id, 'received', 'processing' );
            }
        }

        return self::response( 'Order received successfull!' );
    }

    // Product ready

    static function productReady( $order ) {
        $order->update( ['status' => 'ready', 'last_status' => 'ready'] );

        if ( $order->wc_order_no != null ) {
            $wcOrderNo = explode( "-", $order->wc_order_no )[1];
            if ( $wcOrderNo ) {
                $data = self::wocommerceOrderStatusUpdate( $order->id, 'ready', 'processing' );
            }
        }

        self::notifyPreOrderStatus( $order, 'ready' );

        return self::response( 'Order ready successfull!' );
    }

    // Product progress — status only (courier dispatch is a separate API).

    static function progressOrder( $order ) {
        return self::markOrderAsProgress( $order );
    }

    /**
     * Send an order to the selected courier (Pathao / Steadfast / Redx).
     * On success the order status becomes courier.
     */
    static function sendToCourier( $order, $courierId = null, $courierName = null ) {
        if ( auth()->check() ) {
            $ownerId = function_exists( 'vendorId' ) ? vendorId() : auth()->id();
            if ( (int) $order->vendor_id !== (int) $ownerId
                || ! \App\Services\OrderEmployeeAssignmentService::canAccess( $order ) ) {
                return response()->json( [
                    'status'  => 403,
                    'message' => 'You are not authorized to send this order to courier.',
                ], 403 );
            }
        }

        // Already handed to courier: do not create a duplicate consignment.
        if ( ! empty( $order->consignment_id ) ) {
            if ( $order->status !== 'courier' ) {
                $order->update( [
                    'status'      => 'courier',
                    'last_status' => 'courier',
                ] );
            }

            return response()->json( [
                'status'         => 200,
                'message'        => 'Order already sent to courier.',
                'consignment_id' => $order->consignment_id,
                'courier_name'   => $order->courier_name,
                'delivery_id'    => $order->delivery_id,
            ] );
        }

        $courierOrder = OrderDeliveryToCourier::where( [
            'order_id'          => $order->id,
            'vendor_id'         => $order->vendor_id,
            'merchant_order_id' => $order->order_id,
        ] )->first();

        $credential = self::resolveSelectedCourierCredential( $order->vendor_id, $courierId, $courierName );

        if ( ( $courierId || $courierName ) && ! $credential ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Selected courier was not found or is not active.',
            ], 422 );
        }

        $credential = $credential ?: self::resolveActiveCourierCredential( $order, $courierOrder );

        if ( ! $credential ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'No active courier configured. Add/activate a courier credential first.',
            ], 422 );
        }

        if ( ! $courierOrder ) {
            $courierOrder = self::createCourierOrderFromOrder( $order, $credential );
        } else {
            self::hydrateCourierOrderFromOrder( $courierOrder, $order, $credential );
        }

        if ( (int) $courierOrder->courier_id !== (int) $credential->id ) {
            $courierOrder->update( ['courier_id' => $credential->id] );
            $courierOrder->refresh();
        }

        $courierOrder->loadMissing( 'courierCredential' );

        try {
            return match ( $credential->courier_name ) {
                'pathao' => self::progressWithPathao( $order, $courierOrder, $credential ),
                'steadfast' => self::progressWithSteadfast( $order, $courierOrder, $credential ),
                'redx' => self::progressWithRedx( $order, $courierOrder, $credential ),
                default => response()->json( [
                    'status'  => 400,
                    'message' => 'Unsupported courier: ' . $credential->courier_name,
                ], 400 ),
            };
        } catch ( \Throwable $e ) {
            return response()->json( [
                'status'  => 500,
                'message' => 'Courier dispatch failed: ' . $e->getMessage(),
            ], 500 );
        }
    }

    /**
     * Send multiple selected orders to a chosen courier.
     *
     * @param  array<int, mixed>  $ids
     */
    static function sendToCourierBulk( array $ids, $courierId = null, $courierName = null ) {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( $id ) => $id > 0 ) ) );

        if ( $ids === [] ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Select at least one order.',
            ], 422 );
        }

        if ( count( $ids ) > 100 ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'You can send at most 100 parcels at a time.',
            ], 422 );
        }

        $vendorId   = function_exists( 'vendorId' ) ? vendorId() : ( auth()->id() );
        $credential = self::resolveSelectedCourierCredential( $vendorId, $courierId, $courierName );

        if ( ! $credential ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Selected courier was not found or is not active.',
            ], 422 );
        }

        $results = [];
        $sent    = 0;
        $skipped = 0;
        $failed  = 0;

        foreach ( $ids as $id ) {
            $order = Order::find( $id );
            if ( ! $order ) {
                $failed++;
                $results[] = [
                    'id'      => $id,
                    'ok'      => false,
                    'status'  => 404,
                    'message' => 'Order not found.',
                ];
                continue;
            }

            $response   = self::sendToCourier( $order, $credential->id, $credential->courier_name );
            $http       = method_exists( $response, 'getStatusCode' ) ? (int) $response->getStatusCode() : 200;
            $body       = method_exists( $response, 'getData' ) ? (array) $response->getData( true ) : [];
            $message    = (string) ( $body['message'] ?? ( $http < 400 ? 'Sent.' : 'Failed.' ) );
            $alreadySent = $http < 400 && stripos( $message, 'already sent' ) !== false;

            if ( $http >= 400 ) {
                $failed++;
            } elseif ( $alreadySent ) {
                $skipped++;
            } else {
                $sent++;
            }

            $results[] = [
                'id'             => (int) $order->id,
                'order_id'       => $order->order_id,
                'ok'             => $http < 400,
                'status'         => $http,
                'message'        => $message,
                'consignment_id' => $body['consignment_id'] ?? $order->fresh()->consignment_id ?? null,
                'courier_name'   => $body['courier_name'] ?? $order->courier_name ?? null,
            ];
        }

        return response()->json( [
            'status'  => 200,
            'message' => "Sent {$sent}, skipped {$skipped}, failed {$failed}.",
            'courier' => [
                'id'           => $credential->id,
                'courier_name' => $credential->courier_name,
            ],
            'summary' => [
                'total'   => count( $ids ),
                'sent'    => $sent,
                'skipped' => $skipped,
                'failed'  => $failed,
            ],
            'results' => $results,
        ], $failed > 0 && $sent === 0 && $skipped === 0 ? 400 : 200 );
    }

    protected static function resolveSelectedCourierCredential( $vendorId, $courierId = null, $courierName = null ): ?CourierCredential
    {
        $query = CourierCredential::where( 'vendor_id', $vendorId )
            ->where( 'status', 'active' );

        if ( ! empty( $courierId ) ) {
            return ( clone $query )->where( 'id', $courierId )->first();
        }

        if ( ! empty( $courierName ) ) {
            return ( clone $query )->where( 'courier_name', $courierName )->first();
        }

        return null;
    }

    protected static function resolveActiveCourierCredential( $order, $courierOrder = null ): ?CourierCredential
    {
        $requestCourierId = request()->input( 'courier_id' );

        if ( $requestCourierId ) {
            $credential = CourierCredential::where( [
                'id'        => $requestCourierId,
                'vendor_id' => $order->vendor_id,
                'status'    => 'active',
            ] )->first();
            if ( $credential ) {
                return $credential;
            }
        }

        if ( $courierOrder && ! empty( $courierOrder->courier_id ) ) {
            $credential = CourierCredential::where( [
                'id'        => $courierOrder->courier_id,
                'vendor_id' => $order->vendor_id,
                'status'    => 'active',
            ] )->first();
            if ( $credential ) {
                return $credential;
            }
        }

        $default = CourierCredential::where( [
            'vendor_id' => $order->vendor_id,
            'status'    => 'active',
            'default'   => 'yes',
        ] )->first();

        if ( $default ) {
            return $default;
        }

        return CourierCredential::where( [
            'vendor_id' => $order->vendor_id,
            'status'    => 'active',
        ] )->orderByDesc( 'id' )->first();
    }

    protected static function progressWithPathao( $order, $courierOrder, $credential )
    {
        $missingFields = self::missingPathaoFields( $credential, $courierOrder );
        if ( ! empty( $missingFields ) ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Pathao order data is incomplete.',
                'missing' => $missingFields,
            ], 400 );
        }

        $candidates = collect( [$credential] )->merge(
            CourierCredential::query()
                ->where( 'vendor_id', $order->vendor_id )
                ->where( 'courier_name', 'pathao' )
                ->where( 'status', 'active' )
                ->where( 'id', '!=', $credential->id )
                ->get()
        );

        $orderToCourier = null;
        $usedCredential = $credential;
        $triedStores    = [];

        foreach ( $candidates as $candidate ) {
            $candidateStoreId = is_numeric( $candidate->store_id ) ? (int) $candidate->store_id : null;
            if ( ! $candidateStoreId || $candidateStoreId < 1 ) {
                $triedStores[] = ['credential_id' => $candidate->id, 'store_id' => $candidate->store_id, 'result' => 'invalid_store_id'];
                continue;
            }

            $accessToken = PathaoService::getToken(
                $candidate->api_key,
                $candidate->secret_key,
                $candidate->client_email,
                $candidate->client_password
            );

            if ( ! is_string( $accessToken ) || $accessToken === '' ) {
                $triedStores[]  = ['credential_id' => $candidate->id, 'store_id' => $candidateStoreId, 'result' => 'token_failed'];
                $orderToCourier = is_array( $accessToken ) ? $accessToken : ['message' => 'Pathao token failed.', 'status' => 401];
                continue;
            }

            $attempt = PathaoService::newOrder( $accessToken, $candidateStoreId, $courierOrder );
            if ( self::isWrongStoreError( $attempt ) ) {
                $freshAccessToken = PathaoService::getToken(
                    $candidate->api_key,
                    $candidate->secret_key,
                    $candidate->client_email,
                    $candidate->client_password,
                    true
                );
                if ( is_string( $freshAccessToken ) && $freshAccessToken !== '' ) {
                    $attempt = PathaoService::newOrder( $freshAccessToken, $candidateStoreId, $courierOrder );
                }
            }

            $ok = PathaoService::isCreateSuccess( is_array( $attempt ) ? $attempt : [] );
            $triedStores[] = [
                'credential_id' => $candidate->id,
                'store_id'      => $candidateStoreId,
                'result'        => $ok ? 'success' : 'failed',
            ];

            if ( $ok ) {
                $orderToCourier = $attempt;
                $usedCredential = $candidate;
                break;
            }

            $orderToCourier = $attempt;
        }

        if ( ! is_array( $orderToCourier ) || ! PathaoService::isCreateSuccess( $orderToCourier ) ) {
            return response()->json( [
                'status'        => 400,
                'message'       => self::courierErrorMessage( $orderToCourier, 'Pathao order creation failed.' ),
                'error_details' => self::courierErrorDetails( $orderToCourier ),
                'pathao_debug'  => [
                    'credential_id' => $usedCredential->id ?? $credential->id,
                    'store_id'      => $usedCredential->store_id ?? $credential->store_id,
                    'client_email'  => $usedCredential->client_email ?? $credential->client_email ?? null,
                    'pathao_mode'   => config( 'services.pathao.sandbox' ) ? 'sandbox' : 'live',
                    'courier_id'    => $courierOrder->courier_id,
                    'tried_stores'  => $triedStores,
                ],
            ], 400 );
        }

        if ( (int) $courierOrder->courier_id !== (int) $usedCredential->id ) {
            $courierOrder->update( ['courier_id' => $usedCredential->id] );
            $courierOrder->refresh();
        }

        self::updateOrderProgressWithCourier(
            $order,
            $courierOrder,
            $orderToCourier['data']['consignment_id'],
            $usedCredential->courier_name
        );

        return response()->json( [
            'status'         => 200,
            'message'        => 'Order sent to Pathao successfully.',
            'consignment_id' => $orderToCourier['data']['consignment_id'],
            'delivery_fee'   => $orderToCourier['data']['delivery_fee'] ?? null,
            'courier_name'   => $usedCredential->courier_name,
            'delivery_id'    => $order->fresh()->delivery_id,
        ] );
    }

    protected static function progressWithSteadfast( $order, $courierOrder, $credential )
    {
        $missingFields = self::missingSteadfastFields( $courierOrder );
        if ( ! empty( $missingFields ) ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Steadfast order data is incomplete.',
                'missing' => $missingFields,
            ], 400 );
        }

        $orderToCourier = SteadFastService::createOrder( $credential->api_key, $credential->secret_key, $courierOrder );

        if ( ! SteadFastService::isCreateSuccess( $orderToCourier ) ) {
            return response()->json( [
                'status'        => 400,
                'message'       => self::courierErrorMessage( $orderToCourier, 'Steadfast order creation failed.' ),
                'error_details' => self::courierErrorDetails( $orderToCourier ),
            ], 400 );
        }

        $consignment = $orderToCourier['consignment'];

        self::updateOrderProgressWithCourier(
            $order,
            $courierOrder,
            $consignment['consignment_id'],
            $credential->courier_name,
            $consignment['tracking_code'] ?? null
        );

        return response()->json( [
            'status'         => 200,
            'message'        => $orderToCourier['message'] ?? 'Order sent to Steadfast successfully.',
            'consignment_id' => $consignment['consignment_id'],
            'tracking_code'  => $consignment['tracking_code'] ?? null,
            'invoice'        => $consignment['invoice'] ?? null,
            'courier_name'   => $credential->courier_name,
            'delivery_id'    => $order->fresh()->delivery_id,
        ] );
    }

    protected static function progressWithRedx( $order, $courierOrder, $credential )
    {
        $missingFields = self::missingRedxFields( $courierOrder );
        if ( ! empty( $missingFields ) ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Redx order data is incomplete.',
                'missing' => $missingFields,
            ], 400 );
        }

        $orderToCourier = RedxService::newOrderRedx( $credential->api_key, $courierOrder );
        if ( ! is_array( $orderToCourier ) || empty( $orderToCourier['tracking_id'] ) ) {
            return response()->json( [
                'status'        => 400,
                'message'       => self::courierErrorMessage( $orderToCourier, 'Redx order creation failed.' ),
                'error_details' => self::courierErrorDetails( $orderToCourier ),
            ], 400 );
        }

        self::updateOrderProgressWithCourier(
            $order,
            $courierOrder,
            $orderToCourier['tracking_id'],
            $credential->courier_name
        );

        return response()->json( [
            'status'         => 200,
            'message'        => 'Order sent to Redx successfully.',
            'consignment_id' => $orderToCourier['tracking_id'],
            'courier_name'   => $credential->courier_name,
            'delivery_id'    => $order->fresh()->delivery_id,
        ] );
    }

    protected static function markOrderAsProgress( $order ) {
        $order->update( [
            'status'      => 'progress',
            'last_status' => 'progress',
        ] );

        self::syncWoocommerceStatus( $order, 'progress', 'processing' );

        return response()->json( [
            'status'  => 200,
            'message' => 'Order marked as progress.',
        ] );
    }

    protected static function updateOrderProgressWithCourier( $order, $courierOrder, $consignmentId, $fallbackCourierName = null, $trackingCode = null ) {
        $courierName = $courierOrder->courierCredential->courier_name ?? $fallbackCourierName;
        $deliveryId  = $courierName ? ( $consignmentId . '_+_' . $courierName ) : (string) $consignmentId;
        if ( $trackingCode ) {
            $deliveryId .= '_+_' . $trackingCode;
        }

        $order->update( [
            'status'         => 'courier',
            'last_status'    => 'courier',
            'consignment_id' => (string) $consignmentId,
            'courier_name'   => $courierName,
            'delivery_id'    => $deliveryId,
        ] );

        self::syncWoocommerceStatus( $order, 'courier', 'processing' );
    }

    protected static function courierErrorMessage( $payload, $fallback ) {
        if ( is_array( $payload ) ) {
            if ( isset( $payload['details'] ) ) {
                if ( is_string( $payload['details'] ) && trim( $payload['details'] ) !== '' ) {
                    return $payload['details'];
                }

                if ( is_array( $payload['details'] ) ) {
                    if ( isset( $payload['details']['message'] ) && is_string( $payload['details']['message'] ) ) {
                        return $payload['details']['message'];
                    }

                    $encoded = json_encode( $payload['details'] );
                    if ( is_string( $encoded ) && $encoded !== '[]' && $encoded !== '{}' ) {
                        return $encoded;
                    }
                }
            }

            if ( isset( $payload['message'] ) && is_string( $payload['message'] ) ) {
                return $payload['message'];
            }

            if ( isset( $payload['error'] ) && is_string( $payload['error'] ) ) {
                return $payload['error'];
            }

            if ( isset( $payload['status'] ) ) {
                return $fallback . ' (status: ' . $payload['status'] . ')';
            }
        }

        return $fallback;
    }

    protected static function courierErrorDetails( $payload ) {
        if ( !is_array( $payload ) ) {
            return null;
        }

        if ( !isset( $payload['details'] ) ) {
            return null;
        }

        $details = $payload['details'];
        if ( is_string( $details ) ) {
            return ['raw' => $details];
        }

        if ( !is_array( $details ) ) {
            return ['raw' => json_encode( $details )];
        }

        $result = [];

        if ( isset( $details['message'] ) ) {
            $result['message'] = $details['message'];
        }

        if ( isset( $details['errors'] ) && is_array( $details['errors'] ) ) {
            $result['errors'] = $details['errors'];
        }

        // Sometimes Pathao sends validation hints under `data`
        if ( isset( $details['data'] ) && is_array( $details['data'] ) ) {
            $result['data'] = $details['data'];
        }

        if ( empty( $result ) ) {
            $result['raw'] = $details;
        }

        return $result;
    }

    protected static function isWrongStoreError( $payload ): bool {
        if ( !is_array( $payload ) ) {
            return false;
        }

        $haystack = '';
        if ( isset( $payload['message'] ) && is_string( $payload['message'] ) ) {
            $haystack .= ' ' . $payload['message'];
        }
        if ( isset( $payload['details'] ) ) {
            if ( is_string( $payload['details'] ) ) {
                $haystack .= ' ' . $payload['details'];
            } else {
                $haystack .= ' ' . json_encode( $payload['details'] );
            }
        }

        return stripos( $haystack, 'wrong store selected' ) !== false;
    }

    protected static function createCourierOrderFromOrder( $order, $credential ) {
        $payload = self::buildCourierPayloadFromOrder( $order, $credential );

        if ( ! Schema::hasColumn( 'order_delivery_to_couriers', 'area_name' ) ) {
            unset( $payload['area_name'] );
        }

        return OrderDeliveryToCourier::create( $payload );
    }

    protected static function hydrateCourierOrderFromOrder( $courierOrder, $order, $credential ): void {
        $payload = self::buildCourierPayloadFromOrder( $order, $credential );
        $request = request();

        // Always apply request overrides when the client sends them.
        $requestOverrides = [
            'recipient_city'      => $request->input( 'recipient_city', $request->input( 'city_id' ) ),
            'recipient_zone'      => $request->input( 'recipient_zone', $request->input( 'zone_id' ) ),
            'recipient_area'      => $request->input( 'recipient_area', $request->input( 'area_id' ) ),
            'area_name'           => $request->input( 'area_name' ),
            'delivery_type'       => $request->input( 'delivery_type' ),
            'item_type'           => $request->input( 'item_type' ),
            'special_instruction' => $request->input( 'special_instruction' ),
            'item_quantity'       => $request->input( 'item_quantity' ),
            'item_weight'         => $request->input( 'item_weight' ),
            'amount_to_collect'   => $request->input( 'amount_to_collect' ),
            'item_description'    => $request->input( 'item_description' ),
            'courier_id'          => $request->input( 'courier_id' ),
        ];

        foreach ( $requestOverrides as $field => $value ) {
            if ( $value !== null && $value !== '' ) {
                $payload[$field] = $value;
            }
        }

        $fillable = [
            'courier_id',
            'merchant_order_id',
            'recipient_name',
            'recipient_phone',
            'recipient_address',
            'recipient_city',
            'recipient_zone',
            'recipient_area',
            'area_name',
            'delivery_type',
            'item_type',
            'special_instruction',
            'item_quantity',
            'item_weight',
            'amount_to_collect',
            'item_description',
        ];

        $updates = [];
        foreach ( $fillable as $field ) {
            if ( ! array_key_exists( $field, $payload ) ) {
                continue;
            }
            $current = $courierOrder->{$field} ?? null;
            $incoming = $payload[$field];

            $shouldFillEmpty = ( $current === null || $current === '' )
                && $incoming !== null && $incoming !== '';
            $shouldOverride  = $request->has( $field )
                || ( $request->has( 'city_id' ) && $field === 'recipient_city' )
                || ( $request->has( 'zone_id' ) && $field === 'recipient_zone' )
                || ( $request->has( 'area_id' ) && $field === 'recipient_area' )
                || ( $field === 'courier_id' && $request->filled( 'courier_id' ) );

            if ( $shouldOverride || $shouldFillEmpty ) {
                $updates[$field] = $incoming;
            }
        }

        if ( ! empty( $updates ) ) {
            $courierOrder->update( $updates );
            $courierOrder->refresh();
        }
    }

    protected static function buildCourierPayloadFromOrder( $order, $credential ): array {
        $statusRequest = request();
        $dueAmount     = (int) round( (float) ( $order->due_amount ?? 0 ) );
        $collectAmount = $dueAmount > 0 ? $dueAmount : (int) round( (float) ( $order->product_amount ?? 0 ) );
        $locationGuess = self::guessPathaoLocationFromHistory( $order );

        $recipientCity = $statusRequest->input( 'recipient_city', $statusRequest->input( 'city_id', $locationGuess['recipient_city'] ?? null ) );
        $recipientZone = $statusRequest->input( 'recipient_zone', $statusRequest->input( 'zone_id', $locationGuess['recipient_zone'] ?? null ) );
        $recipientArea = $statusRequest->input( 'recipient_area', $statusRequest->input( 'area_id', $locationGuess['recipient_area'] ?? null ) );

        $courierName = $credential->courier_name ?? '';
        if ( $courierName === 'steadfast' ) {
            $rawDelivery = $statusRequest->input( 'delivery_type', $statusRequest->input( 'steadfast_delivery_type', 0 ) );
            $deliveryType = in_array( (int) $rawDelivery, [0, 1], true ) ? (int) $rawDelivery : 0;
        } elseif ( $courierName === 'pathao' ) {
            $deliveryType = (int) $statusRequest->input( 'delivery_type', 48 );
        } else {
            $deliveryType = $statusRequest->input( 'delivery_type', 48 );
        }

        $phone = (string) ( $order->phone ?? '' );
        if ( class_exists( SteadFastService::class ) ) {
            $normalized = SteadFastService::normalizeBdPhone( $phone );
            if ( $normalized !== '' ) {
                $phone = $normalized;
            }
        }

        return [
            'order_id'            => $order->id,
            'vendor_id'           => $order->vendor_id,
            'affiliator_id'       => (int) ( $order->affiliator_id ?? 0 ),
            'courier_id'          => $credential->id,
            'merchant_order_id'   => $order->order_id,
            'recipient_name'      => $order->name,
            'recipient_phone'     => $phone,
            'recipient_address'   => $order->address,
            'recipient_city'      => $recipientCity,
            'recipient_zone'      => $recipientZone,
            'recipient_area'      => $recipientArea,
            'area_name'           => $statusRequest->input( 'area_name', $locationGuess['area_name'] ?? null ),
            'delivery_type'       => $deliveryType,
            'item_type'           => $statusRequest->input( 'item_type', 2 ),
            'special_instruction' => (string) $statusRequest->input( 'special_instruction', '' ),
            'item_quantity'       => $statusRequest->input( 'item_quantity', max( 1, (int) ( $order->qty ?? 1 ) ) ),
            'item_weight'         => $statusRequest->input( 'item_weight', 0.5 ),
            'amount_to_collect'   => $statusRequest->input( 'amount_to_collect', max( 0, $collectAmount ) ),
            'item_description'    => $statusRequest->input( 'item_description', 'Order #' . $order->order_id ),
        ];
    }

    protected static function guessPathaoLocationFromHistory( $order ): array {
        $history = null;

        if ( !empty( $order->phone ) ) {
            $history = OrderDeliveryToCourier::query()
                ->where( 'vendor_id', $order->vendor_id )
                ->where( 'recipient_phone', $order->phone )
                ->whereNotNull( 'recipient_city' )
                ->whereNotNull( 'recipient_zone' )
                ->latest( 'id' )
                ->first();
        }

        // Fallback: use last known location for this vendor
        if ( !$history ) {
            $history = OrderDeliveryToCourier::query()
                ->where( 'vendor_id', $order->vendor_id )
                ->whereNotNull( 'recipient_city' )
                ->whereNotNull( 'recipient_zone' )
                ->latest( 'id' )
                ->first();
        }

        if ( !$history ) {
            return [];
        }

        return [
            'recipient_city' => $history->recipient_city,
            'recipient_zone' => $history->recipient_zone,
            'recipient_area' => $history->recipient_area,
        ];
    }

    protected static function missingPathaoFields( $credential, $courierOrder ): array {
        $missing = [];

        if ( empty( $credential->store_id ) ) {
            $missing[] = 'store_id';
        }

        $requiredCourierFields = [
            'merchant_order_id',
            'recipient_name',
            'recipient_phone',
            'recipient_address',
            'delivery_type',
            'item_type',
            'item_quantity',
            'item_weight',
            'amount_to_collect',
            'item_description',
        ];
        // recipient_city / recipient_zone / recipient_area are optional;
        // PathaoService::newOrder only includes them when present.

        foreach ( $requiredCourierFields as $field ) {
            $value = $courierOrder->{$field} ?? null;
            if ( $value === null || $value === '' ) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    protected static function missingSteadfastFields( $courierOrder ): array
    {
        $payload = SteadFastService::buildOrderPayload( $courierOrder );
        $errors  = SteadFastService::validateOrderPayload( $payload );

        return array_keys( $errors );
    }

    protected static function missingRedxFields( $courierOrder ): array
    {
        $missing = [];
        $required = [
            'merchant_order_id',
            'recipient_name',
            'recipient_phone',
            'recipient_address',
            'recipient_area',
            'item_weight',
            'amount_to_collect',
        ];

        foreach ( $required as $field ) {
            $value = $courierOrder->{$field} ?? null;
            if ( $value === null || $value === '' ) {
                $missing[] = $field;
            }
        }

        if ( empty( $courierOrder->area_name ) ) {
            $missing[] = 'area_name';
        }

        return $missing;
    }

    protected static function syncWoocommerceStatus( $order, $systemStatus, $wcStatus ) {
        if ( $order->wc_order_no == null ) {
            return;
        }

        $wcOrderNo = explode( '-', $order->wc_order_no )[1] ?? null;
        if ( !$wcOrderNo ) {
            return;
        }

        self::wocommerceOrderStatusUpdate( $order->id, $systemStatus, $wcStatus );
    }

    static function orderPreocessing( $order ) {

        $order->update( ['status' => 'processing', 'last_status' => 'processing'] );

        if ( $order->wc_order_no != null ) {
            $wcOrderNo = explode( "-", $order->wc_order_no )[1];
            if ( $wcOrderNo ) {
                $data = self::wocommerceOrderStatusUpdate( $order->id, 'processing', 'processing' );
            }
        }

        self::notifyPreOrderStatus( $order, 'status_changed' );

        return self::response( 'Order processing successfull!' );
    }

    static function returnOrder( $order ) {
        $order->reason = request( 'reason' );
        $order->update( ['status' => 'return', 'last_status' => 'return'] );

        if ( $order->wc_order_no != null ) {
            $wcOrderNo = explode( "-", $order->wc_order_no )[1];
            if ( $wcOrderNo ) {
                $data = self::wocommerceOrderStatusUpdate( $order->id, 'return', 'refunded' );
            }
        }

        // order current status
        if ( $order->status != 'hold' ) {
            self::vendorBalanceBack( $order );
        }

        // affiliate balance back
        self::affiliateBalanceback( $order );

        self::cancelUnsettledCommission( $order );

        return self::response( 'Order retrun successfull!' );
    }

    /**
     * Restore component stock when a cancelled order was a product bundle.
     */
    static function restoreBundleStockIfNeeded( $order ): bool
    {
        if ( (int) ( $order->is_unlimited ?? 0 ) === 1 ) {
            return false;
        }

        $variants = Order::normalizeVariants( $order->variants );
        $meta     = null;

        foreach ( $variants as $row ) {
            $row = (array) $row;
            if ( ! empty( $row['is_bundle'] ) && ! empty( $row['bundle_id'] ) ) {
                $meta = $row;
                break;
            }
        }

        if ( ! $meta ) {
            return false;
        }

        $bundle = ProductBundle::with( 'items' )->find( (int) $meta['bundle_id'] );
        if ( ! $bundle ) {
            return false;
        }

        $soldQty = (int) ( $order->qty ?? 1 );
        foreach ( $bundle->items as $item ) {
            $qty = max( 1, (int) $item->quantity ) * max( 1, $soldQty );
            ProductVariantService::incrementStockOnConnection(
                $order->getConnectionName(),
                (int) $item->product_id,
                null,
                null,
                null,
                $qty,
                null,
                (int) ( $order->vendor_id ?? 0 ) ?: null
            );
        }

        return true;
    }

    static function quantityadded( $order ) {
        $balance = self::orderPendingBalance( $order );
        if ( !$balance ) {
            return;
        }

        if ( $order->is_unlimited == 1 ) {
            return;
        }

        $connectionName = $order->getConnectionName();
        $variants       = Order::normalizeVariants( $order->variants );

        if ( $variants !== [] ) {
            foreach ( $variants as $variant ) {
                $variant = (array) $variant;
                $qty     = (int) ( $variant['qty'] ?? $variant['quantity'] ?? $balance->qty ?? 0 );

                if ( $qty < 1 ) {
                    continue;
                }

                $variantId = (int) ( $variant['variant_id'] ?? $variant['id'] ?? 0 ) ?: null;

                ProductVariantService::incrementStockOnConnection(
                    $connectionName,
                    (int) $order->product_id,
                    ProductVariantService::normalizeNullableId( $variant['unit_id'] ?? ( is_array( $variant['unit'] ?? null ) ? ( $variant['unit']['id'] ?? null ) : ( $variant['unit'] ?? null ) ) ),
                    ProductVariantService::normalizeNullableId( $variant['size_id'] ?? ( is_array( $variant['size'] ?? null ) ? ( $variant['size']['id'] ?? null ) : ( $variant['size'] ?? $variant['variation'] ?? null ) ) ),
                    ProductVariantService::normalizeNullableId( $variant['color_id'] ?? ( is_array( $variant['color'] ?? null ) ? ( $variant['color']['id'] ?? null ) : ( $variant['color'] ?? null ) ) ),
                    $qty,
                    $variantId,
                    (int) ( $order->vendor_id ?? 0 ) ?: null
                );
            }

            return;
        }

        ProductVariantService::incrementStockOnConnection(
            $connectionName,
            (int) $order->product_id,
            null,
            null,
            null,
            (int) ( $balance->qty ?? $order->qty ?? 0 ),
            null,
            (int) ( $order->vendor_id ?? 0 ) ?: null
        );
    }

    static function deliveredOrder( $order ) {

        self::ensureDropshipperWebsiteCommission( $order );
        $order->refresh();

        if ( self::isDropshipperOrderMedia( $order ) && self::orderHasDropshipperCommission( $order ) ) {
            $affiliateData = self::orderPendingBalance( $order );
            if ( !$affiliateData ) {
                return response()->json( [
                    'status'  => 500,
                    'message' => 'Pending balance data is missing for this tenant or order. Run tenant migrations and confirm the order created its pending balance record.',
                ], 500 );
            }

            if ( $affiliateData->status !== 'success' && !self::creditDropshipperCommission( $order, $affiliateData ) ) {
                if ( self::$commissionSettlementError === 'merchant_balance' ) {
                    return response()->json( [
                        'status'  => 400,
                        'message' => 'Merchant balance is not enough to pay the platform fee. Recharge the merchant wallet before delivery.',
                    ], 400 );
                }

                if ( self::$commissionSettlementError === 'merchant_missing' ) {
                    return response()->json( [
                        'status'  => 400,
                        'message' => 'Merchant wallet was not found, so the platform fee cannot be charged and the order cannot be delivered.',
                    ], 400 );
                }

                return response()->json( [
                    'status'  => 500,
                    'message' => 'Unable to credit dropshipper commission. Confirm the order has a valid dropshipper tenant.',
                ], 500 );
            }
        }

        $order->update( ['status' => 'delivered', 'last_status' => 'delivered'] );

        if ( $order->wc_order_no != null ) {
            $wcOrderNo = explode( "-", $order->wc_order_no )[1];
            if ( $wcOrderNo ) {
                $data = self::wocommerceOrderStatusUpdate( $order->id, 'delevered', 'completed' );
            }
        }

        self::notifyPreOrderStatus( $order, 'status_changed' );

        return self::response( 'Order delivered successfully' );
    }

    static function orderPendingBalance( $order ) {
        if ( !self::pendingBalanceTableExists() ) {
            return null;
        }

        $pendingBalance = PendingBalance::where( 'order_id', $order->id )->first();
        if ( $pendingBalance ) {
            return $pendingBalance;
        }

        if ( !self::orderHasDropshipperCommission( $order ) ) {
            return null;
        }

        return PendingBalance::create( [
            'affiliator_id' => $order->affiliator_id,
            'product_id'    => $order->product_id,
            'order_id'      => $order->id,
            'qty'           => $order->qty ?? 0,
            'amount'        => $order->afi_amount,
            'status'        => 'pending',
        ] );
    }

    protected static function orderHasDropshipperCommission( Order $order ): bool {
        return (bool) $order->tenant_id
            && (int) $order->affiliator_id > 0
            && $order->afi_amount !== null
            && (float) $order->afi_amount > 0;
    }

    protected static function orderRequiresAffiliateCommissionPayment( Order $order ): bool {
        if ( (int) ( $order->custom_order ?? 0 ) !== 0 ) {
            return false;
        }

        if ( (int) ( $order->affiliator_id ?? 0 ) <= 0 ) {
            return false;
        }

        if ( (float) ( $order->afi_amount ?? 0 ) <= 0 ) {
            return false;
        }

        return ! self::isDirectWebsiteOrderMedia( $order );
    }

    protected static function isDirectWebsiteOrderMedia( Order $order ): bool {
        $media = (string) ( $order->order_media ?? '' );

        if ( self::isDropshipperWebsiteOrder( $order ) ) {
            return false;
        }

        return in_array( $media, ['website', 'website-guest', 'Direct'], true );
    }

    protected static function isDropshipperOrderMedia( Order $order ): bool {
        $media = (string) ( $order->order_media ?? '' );

        if ( self::isDropshipperWebsiteOrder( $order ) ) {
            return true;
        }

        return $media === '' || $media === 'null' || in_array( $media, ['dropshipper', 'Affiliator'], true );
    }

    protected static function isDropshipperWebsiteOrder( Order $order ): bool {
        $media = (string) ( $order->order_media ?? '' );

        if ( StorefrontCheckoutService::isDropshipperWebsiteMedia( $media ) ) {
            return true;
        }

        return in_array( $media, ['website', 'website-guest'], true )
            && self::orderTenantIsDropshipper( $order );
    }

    /** @var array<string, bool> */
    protected static array $dropshipperTenantCache = [];

    protected static function orderTenantIsDropshipper( Order $order ): bool {
        $tenantId = (string) ( $order->tenant_id ?? '' );
        if ( $tenantId === '' ) {
            return false;
        }

        if ( ! array_key_exists( $tenantId, self::$dropshipperTenantCache ) ) {
            $tenant = Tenant::on( 'mysql' )->find( $tenantId );
            self::$dropshipperTenantCache[$tenantId] = $tenant && ( $tenant->type ?? null ) === 'dropshipper';
        }

        return self::$dropshipperTenantCache[$tenantId];
    }

    /**
     * Older dropshipper storefront orders were saved as website media with no commission.
     * Rebuild the margin and pending balance so delivery can charge the platform fee.
     */
    protected static function ensureDropshipperWebsiteCommission( Order $order ): void {
        if ( ! self::isDropshipperWebsiteOrder( $order ) ) {
            return;
        }

        if ( self::orderHasDropshipperCommission( $order ) ) {
            return;
        }

        $product = Product::on( $order->getConnectionName() ?: config( 'database.default' ) )
            ->find( $order->product_id );
        if ( ! $product || ! $order->tenant_id ) {
            return;
        }

        $detail = CrossTenantQueryService::getSingleRecordFromTenant(
            $order->tenant_id,
            ProductDetails::class,
            function ( $query ) use ( $order ) {
                $query->where( 'product_id', $order->product_id )->where( 'status', 1 );
            }
        );

        $commission = round(
            DropshipperPricingService::unitMargin( $product, $detail ) * max( 1, (int) ( $order->qty ?? 1 ) ),
            2
        );
        if ( $commission <= 0 ) {
            return;
        }

        $order->afi_amount    = $commission;
        $order->affiliator_id = (int) ( $order->affiliator_id ?: StorefrontCheckoutService::dropshipperOwnerUserId( $order->tenant_id ) );
        if ( Schema::connection( $order->getConnectionName() ?: config( 'database.default' ) )->hasColumn( 'orders', 'profit_amount' )
            && (float) ( $order->profit_amount ?? 0 ) <= 0 ) {
            $order->profit_amount = $commission;
        }
        $order->save();
    }

    /** @var string|null merchant_balance|merchant_missing */
    protected static ?string $commissionSettlementError = null;

    /**
     * Settle the dropshipper commission once: the pending balance row is locked, so repeated
     * status updates, retries and courier webhooks cannot credit (or charge the fee) twice.
     * The platform fee is taken from the merchant wallet. The dropshipper receives the full commission.
     */
    protected static function creditDropshipperCommission( Order $order, PendingBalance $affiliateData ): bool {
        self::$commissionSettlementError = null;
        $connection = $order->getConnectionName() ?: config( 'database.default' );

        try {
            return DB::connection( $connection )->transaction( function () use ( $order, $affiliateData, $connection ) {
                $pending = PendingBalance::on( $connection )->whereKey( $affiliateData->id )->lockForUpdate()->first();

                if ( ! $pending || $pending->status === 'cancel' ) {
                    return false;
                }

                if ( $pending->status === 'success' ) {
                    return true;
                }

                $fee = PlatformFeeService::calculate( $order->tenant_id, (float) $pending->amount );
                $dropshipperTenant = null;

                if ( $fee['gross'] > 0 ) {
                    $dropshipperTenant = Tenant::on( 'mysql' )->find( $order->tenant_id );
                    if ( ! $dropshipperTenant ) {
                        return false;
                    }
                }

                DB::connection( 'mysql' )->transaction( function () use ( $dropshipperTenant, $fee, $order ) {
                    if ( $fee['amount'] > 0 ) {
                        self::chargeMerchantPlatformFee( $order, (float) $fee['amount'] );
                    }

                    if ( $dropshipperTenant && $fee['gross'] > 0 ) {
                        $dropshipperTenant->increment( 'balance', $fee['gross'] );

                        PaymentHistoryService::store(
                            uniqid(),
                            $fee['gross'],
                            'My wallet',
                            'Product commission',
                            '+',
                            '',
                            $dropshipperTenant->id,
                            [
                                'entity_type' => 'tenant',
                                'tenant_id'   => $dropshipperTenant->id,
                                'user_id'     => $order->affiliator_id,
                            ]
                        );
                    }
                } );

                $snapshot = $fee;
                $snapshot['net'] = $fee['gross'];
                self::recordSettlementSnapshot( $order, $connection, $snapshot );

                $pending->update( ['status' => 'success'] );

                return true;
            } );
        } catch ( \RuntimeException $e ) {
            if ( in_array( $e->getMessage(), ['merchant_balance', 'merchant_missing'], true ) ) {
                self::$commissionSettlementError = $e->getMessage();
                return false;
            }

            throw $e;
        }
    }

    /**
     * Debit the merchant tenant wallet for the platform fee. Throws when the wallet cannot cover it.
     */
    protected static function chargeMerchantPlatformFee( Order $order, float $amount ): void {
        $merchantId = function_exists( 'tenant' ) && tenant() ? tenant()->id : null;
        $merchant   = $merchantId
            ? Tenant::on( 'mysql' )->whereKey( $merchantId )->lockForUpdate()->first()
            : null;

        if ( ! $merchant ) {
            throw new \RuntimeException( 'merchant_missing' );
        }

        if ( (float) $merchant->balance < $amount ) {
            throw new \RuntimeException( 'merchant_balance' );
        }

        $merchant->decrement( 'balance', $amount );

        PaymentHistoryService::store(
            uniqid(),
            $amount,
            'My wallet',
            'Platform fee (order ' . $order->order_id . ')',
            '-',
            '',
            $merchant->id,
            [
                'entity_type' => 'tenant',
                'tenant_id'   => $merchant->id,
                'user_id'     => $order->vendor_id,
            ]
        );
    }

    /**
     * @param  array{type: string, rate: float, amount: float, source: string, gross: float, net: float}  $fee
     */
    protected static function recordSettlementSnapshot( Order $order, string $connection, array $fee ): void {
        if ( ! Schema::connection( $connection )->hasColumn( 'orders', 'platform_fee_settled_at' ) ) {
            return;
        }

        DB::connection( $connection )->table( 'orders' )->where( 'id', $order->id )->update( [
            'platform_fee_type'        => $fee['type'],
            'platform_fee_rate'        => $fee['rate'],
            'platform_fee_source'      => $fee['source'],
            'platform_fee_amount'      => $fee['amount'],
            'dropshipper_gross_amount' => $fee['gross'],
            'dropshipper_net_amount'   => $fee['net'],
            'platform_fee_settled_at'  => now(),
        ] );
    }

    /**
     * An unsettled commission can never be credited once the order is cancelled/returned.
     */
    protected static function cancelUnsettledCommission( $order ): void {
        if ( ! self::pendingBalanceTableExists() ) {
            return;
        }

        PendingBalance::where( 'order_id', $order->id )
            ->where( 'status', 'pending' )
            ->update( ['status' => 'cancel'] );
    }

    protected static function pendingBalanceTableExists() {
        return Schema::hasTable( 'pending_balances' );
    }

    static function response( $message ) {
        return response()->json( [
            'status'  => 200,
            'message' => $message,
        ] );
    }

    protected static function wocommerceOrderStatusUpdate( $orderId, $systemStatus, $wcStatus ) {
        $order = Order::where( 'id', $orderId )->first();
        if ( ! $order || empty( $order->wc_order_no ) ) {
            return false;
        }

        // Skip if this status change originated from a WooCommerce webhook (loop guard).
        if ( \App\Services\WooCommerce\WooCommerceLoopGuard::isMarked( 'order_local', $order->id ) ) {
            return false;
        }

        $credentials = WoocommerceCredential::where( 'vendor_id', $order->vendor_id )
            ->where( 'is_active', true )
            ->latest( 'id' )
            ->first()
            ?: WoocommerceCredential::where( 'vendor_id', $order->vendor_id )->latest( 'id' )->first();

        if ( ! $credentials ) {
            return false;
        }

        try {
            return app( \App\Services\WooCommerce\WooCommerceOrderSyncService::class )
                ->pushStatusToWoo( $credentials, $order, (string) $systemStatus );
        } catch ( Exception $e ) {
            return false;
        }
    }

}

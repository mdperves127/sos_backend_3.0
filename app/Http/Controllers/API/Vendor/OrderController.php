<?php

namespace App\Http\Controllers\API\Vendor;

use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProductOrderRequest;
use App\Http\Requests\OrderEditRequest;
use App\Models\CourierCredential;
use App\Models\Customer;
use App\Models\DeliveryAndPickupAddress;
use App\Models\Order;
use App\Models\OrderDeliveryToCourier;
use App\Models\OrderDetails;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\CmsSetting;
use App\Models\Settings;
use App\Models\User;
use App\Services\OrderEditService;
use App\Services\OrderCallFollowUpService;
use App\Services\OrderEmployeeAssignmentService;
use App\Services\PathaoService;
use App\Services\ProductOrderService;
use App\Services\RedxService;
use App\Services\Vendor\VariantApiService;
use App\Service\Vendor\ProductVariantService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

class OrderController extends Controller {
    //
    function AllOrders() {
        OrderCallFollowUpService::ensureTable();
        // return auth()->user()->id;
        $perPage = (int) request( 'limit', request( 'per_page', request( 'perpage', 10 ) ) );
        if ( $perPage < 1 ) {
            $perPage = 10;
        }
        if ( $perPage > 500 ) {
            $perPage = 500;
        }

        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->with( ['affiliator:id,name,email', 'vendor:id,name', 'product:id,name', 'orderDetails', 'assignedEmployee:id,name'] )
            ->latest()
            ->paginate( $perPage )
            ->withQueryString();

        $orders->getCollection()->transform( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            $order->profit_amount = (float) ( $order->profit_amount ?? 0 );
            $order->afi_amount = (float) ( $order->afi_amount ?? 0 );
            if ( $order->affiliator ) {
                $order->affiliator->profit_amount = $order->profit_amount;
            }
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }
    function pendingOrders() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Pending->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function ProgressOrders() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Progress->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function CourierOrders() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Courier->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function ProductProcessing() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Processing->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function OrderReady() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Ready->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function orderReturn() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Return ->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function receivedOrders() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', 'received' )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function DeliveredOrders() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Delivered->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function CanceldOrders() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Cancel->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    function productorderstatus( ProductOrderRequest $request, $id ) {

        // if ( isactivemembership() != 1 ) {
        //     return responsejson( 'Membership Expire renew Now!' );
        // }
        $validatedData = $request->validated();

        return ProductOrderService::orderStatus( $validatedData, $id );

    }

    /**
     * Change status for multiple selected product orders.
     */
    function productOrderStatusBulk( Request $request ) {
        $ids = $request->input( 'ids', $request->input( 'order_ids', [] ) );
        if ( is_string( $ids ) ) {
            $ids = preg_split( '/\s*,\s*/', $ids ) ?: [];
        }

        $status = $request->input( 'status' );
        if ( $status === 'send_to_courier' ) {
            $status = 'courier';
        }

        $validator = Validator::make( [
            'ids'    => $ids,
            'status' => $status,
            'reason' => $request->input( 'reason' ),
        ], [
            'ids'      => 'required|array|min:1|max:100',
            'ids.*'    => 'integer|min:1',
            'status'   => 'required|in:pending,cancel,progress,courier,delivered,return,received,ready,processing',
            'reason'   => 'required_if:status,cancel,return|nullable|string|max:1000',
        ], [
            'ids.required'           => 'Select at least one order.',
            'ids.min'                => 'Select at least one order.',
            'ids.max'                => 'You can update at most 100 orders at a time.',
            'status.required'        => 'Select a status.',
            'status.in'              => 'Invalid status selected.',
            'reason.required_if'     => 'Reason is required for cancel/return.',
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Validation errors',
                'errors'  => $validator->messages(),
            ], 422 );
        }

        return ProductOrderService::orderStatusBulk(
            (array) $ids,
            $status,
            $request->input( 'reason' )
        );
    }

    /**
     * Send order to courier (separate from status=progress).
     */
    function sendToCourier( Request $request, $id ) {
        $order = Order::find( $id );

        if ( ! $order ) {
            return response()->json( [
                'status'  => 404,
                'message' => 'Order not found.',
            ], 404 );
        }

        if ( $denied = OrderEmployeeAssignmentService::denyUnlessAccess( $order ) ) {
            return $denied;
        }

        $validator = Validator::make( $request->all(), [
            'courier_id'   => 'nullable|integer',
            'courier_name' => 'nullable|in:pathao,steadfast,redx',
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status' => 422,
                'errors' => $validator->messages(),
            ], 422 );
        }

        return ProductOrderService::sendToCourier(
            $order,
            $request->input( 'courier_id' ),
            $request->input( 'courier_name' )
        );
    }

    /**
     * Send multiple selected orders to a chosen courier.
     */
    function sendToCourierBulk( Request $request ) {
        $ids = $request->input( 'ids', $request->input( 'order_ids', [] ) );
        if ( is_string( $ids ) ) {
            $ids = preg_split( '/\s*,\s*/', $ids ) ?: [];
        }

        $validator = Validator::make( $request->all(), [
            'courier_id'   => 'required_without:courier_name|nullable|integer',
            'courier_name' => 'required_without:courier_id|nullable|in:pathao,steadfast,redx',
        ], [
            'courier_id.required_without'   => 'Select a courier (courier_id or courier_name).',
            'courier_name.required_without' => 'Select a courier (courier_id or courier_name).',
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Select a courier (courier_id or courier_name).',
                'errors'  => $validator->messages(),
            ], 422 );
        }

        return ProductOrderService::sendToCourierBulk(
            (array) $ids,
            $request->input( 'courier_id' ),
            $request->input( 'courier_name' )
        );
    }

    function orderView( $id ) {
        OrderCallFollowUpService::ensureTable();
        $allData = Order::where( 'id', $id )
            ->with( ['product', 'product.category:id,name', 'product.subcategory:id,name', 'product.brand:id,name', 'affiliator:id,uniqid,name,email', 'productrating' => function ( $query ) {
                $query->with( 'affiliate:id,name' );
            }] )
            ->first();

        if ( $allData ) {
            if ( $denied = OrderEmployeeAssignmentService::denyUnlessAccess( $allData ) ) {
                return $denied;
            }

            $allData->variants = Order::normalizeVariants( $allData->variants );
            $allData->profit_amount = (float) ( $allData->profit_amount ?? 0 );
            $allData->afi_amount = (float) ( $allData->afi_amount ?? 0 );
            if ( $allData->affiliator ) {
                $allData->affiliator->profit_amount = $allData->profit_amount;
            }
            if ( $allData->status == 'pending' || $allData->status == 'hold' || $allData->status == 'cancel' ) {
                $allData->phone = substr( $allData->phone, 0, 4 ) . '.....';
                $allData->email = substr( $allData->email, 0, 3 ) . '....';
            }
            return response()->json( [
                'status'  => 200,
                'message' => $allData,
            ] );
        } else {
            return response()->json( [
                'status'  => 404,
                'message' => 'Not found',
            ] );
        }
    }

    function HoldOrders() {
        $orders = OrderEmployeeAssignmentService::scopeOrders(
            Order::searchProduct()->where( 'vendor_id', vendorId() )
        )
            ->where( 'status', Status::Hold->value )
            ->with( ['affiliator:id,name', 'vendor:id,name', 'product:id,name,image'] )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        $orders->map( function ( $order ) {
            $order->variants = Order::normalizeVariants( $order->variants );
            return $order;
        } );

        return response()->json( [
            'status'  => 200,
            'message' => $orders,
        ] );
    }

    public function orderCount() {
        $ordersQuery = fn () => OrderEmployeeAssignmentService::scopeOrders(
            Order::query()->where( 'vendor_id', vendorId() )
        );
        $all       = $ordersQuery()->count();
        $hold      = $ordersQuery()->where( 'status', 'hold' )->count();
        $pending   = $ordersQuery()->where( 'status', 'pending' )->count();
        $received  = $ordersQuery()->where( 'status', 'received' )->count();
        $progress  = $ordersQuery()->where( 'status', 'progress' )->count();
        $courier   = $ordersQuery()->where( 'status', 'courier' )->count();
        $delivered = $ordersQuery()->where( 'status', 'delivered' )->count();
        $cancel    = $ordersQuery()->where( 'status', 'cancel' )->count();
        return response()->json( [
            'status'    => 200,
            'all'       => $all,
            'hold'      => $hold,
            'pending'   => $pending,
            'progress'  => $progress,
            'courier'   => $courier,
            'received'  => $received,
            'delivered' => $delivered,
            'cancel'    => $cancel,
        ] );
    }

    //-----For Manual Order------//

    public function create() {

        try {
            // $products = Product::where( 'is_affiliate', 0 )->where( 'pre_order', '=', '1' )
            $products = Product::where( 'vendor_id', vendorId() )->when( request( 'category_id' ), function ( $q, $category ) {
                $q->where( 'category_id', $category );
            } )
            // ->when(request('brand_id'), function ($q, $brand) {
            //     $q->where('brand_id', $brand);
            // })
            // ->when(request('search'), function ($q, $search) {
            //     $q->where(function ($query) use ($search) {
            //         $query->where('sku', $search)
            //             ->orWhere('name', 'like', '%' . $search . '%');
            //     });
            // })
                ->select( 'id', 'category_id', 'brand_id', 'image', 'name', 'slug', 'sku', DB::raw( 'CASE
                    WHEN discount_price IS NULL THEN selling_price
                    ELSE discount_price
                    END AS selling_price' ) )
                ->get();

            $deliveryAddress = DeliveryAndPickupAddress::whereStatus( 'active' )->whereType( 'delivery' )->where( 'vendor_id', vendorId() )->get();
            $pickupAddress   = DeliveryAndPickupAddress::whereStatus( 'active' )->whereType( 'pickup' )->where( 'vendor_id', vendorId() )->get();

            //Courier Credential
            $courier = CourierCredential::where( 'vendor_id', vendorId() )->whereStatus( 'active' )->select( 'id', 'courier_name', 'status', 'default' )->get();
            $default = CourierCredential::where( 'vendor_id', vendorId() )->whereDefault( 'yes' )->first();

            if ( isset( $default ) && $default && $default->courier_name == 'pathao' ) {
                $access_token = PathaoService::getToken( $default->api_key, $default->secret_key, $default->client_email, $default->client_password );

                $default = CourierCredential::find( $default->id )->only( 'id', 'courier_name', 'status', 'default' );

                if ( is_string( $access_token ) && $access_token !== '' ) {
                    $cityList = PathaoService::cities( $access_token );
                    $cities   = PathaoService::isError( $cityList ) ? [] : $cityList;
                }
            } elseif ( isset( $default ) && $default && $default->courier_name == 'redx' ) {

                $apiKey = courierCredential( vendorId(), 'redx' );

                $areas = RedxService::getArea( $apiKey->api_key );
                $areas = json_decode( $areas, true );
            }

            return response()->json( [
                'status'          => 200,
                'barcode'         => barcode( 10 ),
                'data'            => VariantApiService::variationApi(),
                'product'         => $products,
                'deliveryAddress' => $deliveryAddress,
                'pickupAddress'   => $pickupAddress,
                'courier'         => $courier,
                'default_courier' => $default,
                'cities'          => $cities ?? [],
                'areas'           => $areas ?? [],
            ] );
        } catch ( \Exception $e ) {
            return response()->json( $e->getMessage() );
        }
    }

    public function productSelect( $slug ) {
        $product = Product::where( 'slug', $slug )
            ->where( 'vendor_id', vendorId() )
            ->with( 'productVariant', function ( $q ) {
                $q->select( 'id', 'product_id', 'unit_id', 'size_id', 'color_id', 'qty' )->with( 'product', 'color', 'size', 'unit' );
            } )
            ->select( 'id', 'category_id', 'brand_id', 'name', 'slug', 'sku',
                DB::raw( 'CASE
                WHEN discount_price IS NULL THEN selling_price
                ELSE discount_price
                END AS discount_price' ), 'discount_percentage', 'selling_price' )
            ->first();

        return response()->json( [
            'status'  => 200,
            'product' => $product,
        ] );

    }

    public function customerSelect( $id ) {
        $customer = Customer::where( 'id', $id )
            ->where( 'vendor_id', vendorId() )
            ->with( 'orders', function ( $q ) {
                $q->with( 'orderDetails' );
                // ->select( 'id', 'qty', 'status', 'product_amount', 'order_id', 'customer_id', 'created_at' );
            } )
            ->select( 'id', 'customer_name', 'phone', 'email', 'address' )
            ->first();

        return response()->json( [
            'status'   => 200,
            'customer' => $customer,
        ] );
    }

    // public function orderStore(Request $request)
    // {
    //     $order = new Order();
    //     $order->vendor_id = Auth::id();
    //     $order->name = $request->customer_name;
    //     $order->phone = $request->phone;
    //     $order->email = $request->email;
    //     $order->address = $request->address;
    //     $order->status = $request->status;
    //     $order->order_id = $request->order_id;
    //     $order->product_amount = $request->total_amount;
    //     $order->qty = $request->total_qty;
    //     $order->customer_id = $request->customer_id;
    //     $order->source_id = $request->source_id;
    //     $order->source_id = $request->source_id;
    //     $order->order_media = $request->order_media;
    //     $order->save();

    //     $product_ids = $request->product_id;

    //     foreach($product_ids as $key=> $product_id)
    //     {
    //         $orderDetails = new OrderDetails();
    //         $orderDetails->order_id = $order->id;
    //         $orderDetails->product_id = $product_id;
    //         $orderDetails->unit_id = $request->unit_id[$key];
    //         $orderDetails->size_id = $request->size_id[$key];
    //         $orderDetails->color_id = $request->color_id[$key];
    //         $orderDetails->qty = $request->qty[$key];
    //         $orderDetails->rate = $request->rate[$key];
    //         $orderDetails->sub_total = $request->sub_total[$key];
    //         $orderDetails->save();

    //         return response()->json([
    //             'status' => 200,
    //             'message' => 'Product successfully ordered!',
    //         ]);
    //     }
    // }

    public function orderStore( Request $request ) {
        // dd($request->all());
        $validator = Validator::make( $request->all(), [
            'customer_name'  => 'required|string',
            'phone'          => 'required|string',
            // 'email'          => 'required_if:affiliate_order ,1|email',
            // 'address'        => 'required_if:affiliate_order ,1|string',
            'order_id'       => 'required|string',
            'product_amount' => 'required|numeric',
            'qty'            => 'required|integer',
            'customer_id'    => 'required|integer',
            'source_id'      => 'required|integer',
            'order_media'    => 'required|string',

            // not need now as we count it form vendor defaul courier
            // =====================*****************====================
            // 'courier_id'     => 'required|integer|required_if:courier_id,!=,null',
            // // 'courier_id'     => 'required|integer|exists:courier_credential,id',

            // 'courier_id'     => ['nullable', 'integer', function ( $attribute, $value, $fail ) use ( $request ) {
            //     // Check if courier_credential exists and is valid for the vendor
            //     $checkCourier = CourierCredential::where( [
            //         'vendor_id' => vendorId(), // Assuming vendor_id is passed in the request
            //         'status' => 'active',
            //     ] )->exists();

            //     // If courier credential is valid, make city_id required
            //     if ( $checkCourier && !$value ) {
            //         return $fail( 'The courier id is required when a valid courier credential is found.' );
            //     }
            // }],
            // =====================*****************====================

            // 'city_id'        => ['nullable', 'integer', function ( $attribute, $value, $fail ) use ( $request ) {
            //     // Check if courier_credential exists and is valid for the vendor
            //     $checkCourier = CourierCredential::where( [
            //         'vendor_id' => vendorId(), // Assuming vendor_id is passed in the request
            //         'status' => 'active',
            //     ] )->exists();

            //     // If courier credential is valid, make city_id required
            //     if ( $checkCourier && !$value ) {
            //         return $fail( 'The city id is required when a valid courier credential is found.' );
            //     }
            // }],
            // 'zone_id'        => ['nullable', 'integer', function ( $attribute, $value, $fail ) use ( $request ) {
            //     $checkCourier = CourierCredential::where( [
            //         'vendor_id' => vendorId(),
            //         'status'    => 'active',
            //     ] )->exists();

            //     if ( $checkCourier && !$value ) {
            //         return $fail( 'The zone id is required when a valid courier credential is found.' );
            //     }
            // }],
            // 'area_id'        => ['nullable', 'integer', function ( $attribute, $value, $fail ) use ( $request ) {
            //     $checkCourier = CourierCredential::where( [
            //         'vendor_id' => vendorId(),
            //         'status'    => 'active',
            //     ] )->exists();

            //     if ( $checkCourier && !$value ) {
            //         return $fail( 'The area id is required when a valid courier credential is found.' );
            //     }
            // }],
            'product_id'     => 'required|array',
            'product_id.*'   => 'required|integer',
            // 'unit_id'        => 'required_if:affiliate_order ,1|array',
            // 'unit_id.*'      => 'required_if:affiliate_order ,1|string',
            // 'size_id'        => 'required_if:affiliate_order ,1|array',
            // 'size_id.*'      => 'required_if:affiliate_order ,1|string',
            // 'color_id'       => 'required_if:affiliate_order ,1|array',
            // 'color_id.*'     => 'required_if:affiliate_order ,1|string',
            'sub_qty'        => 'required|array',
            'sub_qty.*'      => 'required|integer',
            'rate'           => 'required|array',
            'rate.*'         => 'required|numeric',
            'sub_total'      => 'required|array',
            'sub_total.*'    => 'required|numeric',
        ] );

        $courierCredential = CourierCredential::where( ['vendor_id' => vendorId(), 'status' => 'active', 'courier_name' => 'pathao', 'default' => 'yes'] )->exists();
        if ( $courierCredential ) {
            $validator = Validator::make( $request->all(), [
                'city_id' => ['required', 'integer', function ( $attribute, $value, $fail ) use ( $request ) {
                    if ( !$value ) {
                        return $fail( 'For courier delivery select a city from the drop down list' );
                    }
                }],
                'zone_id' => ['required', 'integer', function ( $attribute, $value, $fail ) use ( $request ) {
                    if ( !$value ) {
                        return $fail( 'For courier delivery select a zone from the drop down list' );
                    }
                }],
                'area_id' => ['nullable', 'integer', function ( $attribute, $value, $fail ) use ( $request ) {
                    if ( !$value ) {
                        return $fail( 'For courier delivery select a area from the drop down list' );
                    }
                }],
            ] );
        }

        if ( $validator->fails() ) {
            return response()->json( [
                'status' => 400,
                'errors' => $validator->errors(),
            ] );
        }

        try {
            DB::beginTransaction();
            $order                  = new Order();
            $order->vendor_id       = vendorId();
            $order->name            = $request->customer_name;
            $order->phone           = $request->phone;
            $order->email           = $request->email;
            $order->address         = $request->address;
            $order->status          = 'pending';
            $order->last_status     = 'pending';
            $order->order_id        = $request->order_id;
            $order->product_amount  = $request->product_amount;
            $order->qty             = $request->qty;
            $order->customer_id     = $request->customer_id;
            $order->source_id       = $request->source_id;
            $order->delivery_charge = $request->delivery_charge;
            $order->sale_discount   = $request->sale_discount;
            $order->paid_amount     = $request->paid_amount;
            $order->due_amount      = $request->due_amount;
            $order->custom_order    = $request->custom_order;
            $order->order_media     = 'Direct';
            $order->delivery_area   = $request->delivery_area;
            $order->pickup_area     = $request->pickup_area;
            $order->shipping_date   = $request->shipping_date;
            $order->additional_note = $request->additional_note;
            $order->internal_note   = $request->internal_note;
            $order->save();

            $product_ids = $request->product_id;

            foreach ( $product_ids as $key => $product_id ) {
                $orderDetails             = new OrderDetails();
                $orderDetails->order_id   = $order->id;
                $orderDetails->product_id = $product_id;
                $orderDetails->unit_id    = $request->unit_id[$key];
                $orderDetails->size_id    = $request->size_id[$key];
                $orderDetails->color_id   = $request->color_id[$key];
                $orderDetails->sub_qty    = $request->sub_qty[$key];
                $orderDetails->rate       = $request->rate[$key];
                $orderDetails->sub_total  = $request->sub_total[$key];
                $orderDetails->save();

                ProductVariantService::decrementStock(
                    (int) $product_id,
                    ProductVariantService::normalizeNullableId( $request->unit_id[$key] ?? null ),
                    ProductVariantService::normalizeNullableId( $request->size_id[$key] ?? null ),
                    ProductVariantService::normalizeNullableId( $request->color_id[$key] ?? null ),
                    (int) $request->sub_qty[$key],
                    vendorId()
                );
            }

            $defaultCourier = CourierCredential::where( ['vendor_id' => vendorId(), 'status' => 'active', 'default' => 'yes'] )->first();
            if ( $defaultCourier ) {
                $isPathao = $defaultCourier->courier_name === 'pathao';
                $isRedx   = $defaultCourier->courier_name === 'redx';
                OrderDeliveryToCourier::create( [
                    'order_id'            => $order->id,
                    'vendor_id'           => vendorId(),
                    'affiliator_id'       => (int) ( $order->affiliator_id ?? 0 ),
                    'merchant_order_id'   => $order->order_id,
                    'recipient_name'      => $request->customer_name,
                    'recipient_phone'     => $request->phone,
                    'recipient_address'   => $request->address,
                    'courier_id'          => $request->courier_id ?? $defaultCourier->id,
                    'item_weight'         => $request->item_weight,
                    'recipient_city'      => $isPathao ? $request->city_id : null,
                    'recipient_zone'      => $isPathao ? $request->zone_id : null,
                    'recipient_area'      => $isPathao ? $request->area_id : ( $isRedx ? $request->area_id : null ),
                    'area_name'           => $isRedx ? $request->area_name : null,
                    'delivery_type'       => 48,
                    'item_type'           => $request->item_type ?? null,
                    'special_instruction' => $request->special_instruction ?? null,
                    'item_quantity'       => $request->item_quantity,
                    'amount_to_collect'   => $request->due_amount,
                    'item_description'    => $request->item_description,

                ] );

            }

            // $checkCourier = CourierCredential::where( [
            //     'vendor_id' => vendorId(),
            //     'status'    => 'active',
            //     'default' => 'yes'
            // ] )->exists();

            // if ( $checkCourier ) {
            //     OrderDeliveryToCourier::create( [
            //         'order_id'            => $order->id,
            //         'vendor_id'           => vendorId(),
            //         'affiliator_id'       => $order->affiliator_id,
            //         'merchant_order_id'   => $order->order_id,
            //         'recipient_name'      => $request->customer_name,
            //         'recipient_phone'     => $request->phone,
            //         'recipient_address'   => $request->address,
            //         'courier_id'          => $request->courier_id,
            //         'item_weight'         => $request->item_weight,
            //         'recipient_city'      => $request->city_id ?? null,
            //         'recipient_zone'      => $request->zone_id ?? null,
            //         'recipient_area'      => $request->area_id ?? null,
            //         'delivery_type'       => 48,
            //         'item_type'           => $request->item_type ?? null,
            //         'special_instruction' => $request->special_instruction ?? null,
            //         'item_quantity'       => $request->item_quantity,
            //         'amount_to_collect'   => $request->due_amount,
            //         'item_description'    => $request->item_description,

            //     ] );
            // }

            DB::commit();
            return response()->json( [
                'status'  => 200,
                'message' => 'Product successfully ordered!',
            ] );
        } catch ( \Exception $e ) {
            DB::rollBack();
            return response()->json( [
                'status'  => 400,
                'message' => $e->getMessage(),
            ] );
        }
    }

    public function invoiceShow( $id ) {
        $order = Order::where( 'id', $id )
            ->where( 'vendor_id', vendorId() )
            ->where( 'order_media', 'Direct' )
            ->with( ['OrderDetails:id,order_id,product_id,unit_id,color_id,size_id,sub_qty,rate,sub_total,created_at', 'pickupArea:id,address', 'deliveryArea:id,address'] )
            ->select( 'id', 'vendor_id', 'name', 'phone', 'email', 'address', 'status', 'last_status', 'order_id', 'product_amount', 'qty', 'order_media', 'shipping_date', 'created_at', 'delivery_id', 'delivery_charge', 'paid_amount', 'due_amount', 'sale_discount', 'additional_note', 'internal_note', 'pickup_area', 'delivery_area', 'reason' )
            ->first();

        if ( !$order ) {
            return response()->json( [
                'status'  => 404,
                'message' => 'Order not found',
            ], 404 );
        }

        if ( $denied = OrderEmployeeAssignmentService::denyUnlessAccess( $order ) ) {
            return $denied;
        }

        $logo = function_exists( 'tenant' ) && tenant()
            ? ( CmsSetting::first()?->logo ?? Settings::first()?->logo )
            : Settings::first()?->logo;

        return response()->json( [
            'status' => 200,
            'logo'   => $logo,
            'order'  => $order,
        ] );
    }

    /**
     * Merchant order edit payload (unmasked customer fields).
     */
    public function editOrder( $id, OrderEditService $orderEditService )
    {
        try {
            $orderEditService->assertCanEdit();
            if ( $denied = OrderEmployeeAssignmentService::denyUnlessAccess( Order::find( $id ) ) ) {
                return $denied;
            }
            $payload = $orderEditService->getEditableOrder( (int) $id, (int) vendorId() );

            return response()->json( [
                'status'  => 200,
                'message' => 'Order loaded for edit',
                'data'    => $payload,
            ] );
        } catch ( Throwable $e ) {
            $status = $e->getMessage() === 'Order not found' ? 404 : 403;

            return response()->json( [
                'status'  => $status,
                'message' => $e->getMessage(),
            ], $status === 404 ? 404 : 403 );
        }
    }

    /**
     * Atomically update an existing merchant order + write audit history.
     */
    public function updateOrder( OrderEditRequest $request, $id, OrderEditService $orderEditService )
    {
        try {
            $orderEditService->assertCanEdit();
            if ( $denied = OrderEmployeeAssignmentService::denyUnlessAccess( Order::find( $id ) ) ) {
                return $denied;
            }

            $order = $orderEditService->update(
                (int) $id,
                (int) vendorId(),
                $request->validated(),
                (int) Auth::id()
            );

            return response()->json( [
                'status'  => 200,
                'message' => 'Order updated successfully.',
                'data'    => [
                    'order'  => $order,
                    'items'  => $orderEditService->resolveCurrentItems( $order ),
                    'totals' => [
                        'product_amount'  => (float) ( $order->product_amount ?? 0 ),
                        'sale_discount'   => (float) ( $order->sale_discount ?? 0 ),
                        'delivery_charge' => (float) ( $order->delivery_charge ?? 0 ),
                        'paid_amount'     => (float) ( $order->paid_amount ?? 0 ),
                        'due_amount'      => (float) ( $order->due_amount ?? 0 ),
                        'qty'             => (int) ( $order->qty ?? 0 ),
                    ],
                ],
            ] );
        } catch ( Throwable $e ) {
            $message = $e->getMessage();
            $status  = 400;

            if ( $message === 'Order not found' ) {
                $status = 404;
            } elseif ( str_contains( $message, 'permission' ) || $message === 'Unauthorized' ) {
                $status = 403;
            }

            return response()->json( [
                'status'  => $status,
                'message' => $message,
            ], $status );
        }
    }

    /**
     * Immutable order edit history / audit log.
     */
    public function editHistory( $id, OrderEditService $orderEditService )
    {
        try {
            $orderEditService->assertCanEdit();
            if ( $denied = OrderEmployeeAssignmentService::denyUnlessAccess( Order::find( $id ) ) ) {
                return $denied;
            }
            $history = $orderEditService->history(
                (int) $id,
                (int) vendorId(),
                (int) request( 'limit', request( 'per_page', 20 ) )
            );

            return response()->json( [
                'status'  => 200,
                'message' => 'Order edit history',
                'data'    => $history,
            ] );
        } catch ( Throwable $e ) {
            $status = $e->getMessage() === 'Order not found' ? 404 : 403;

            return response()->json( [
                'status'  => $status,
                'message' => $e->getMessage(),
            ], $status === 404 ? 404 : 403 );
        }
    }

    public function followUps( $id )
    {
        $order = Order::find( $id );
        if ( $denied = OrderEmployeeAssignmentService::denyUnlessAccess( $order ) ) {
            return $denied;
        }

        return response()->json( [
            'status'      => 200,
            'call_status' => $order->call_status,
            'statuses'    => OrderCallFollowUpService::statuses(),
            'history'     => OrderCallFollowUpService::history( $order ),
        ] );
    }

    public function storeFollowUp( Request $request, $id )
    {
        $order = Order::find( $id );
        if ( $denied = OrderEmployeeAssignmentService::denyUnlessAccess( $order ) ) {
            return $denied;
        }

        try {
            $followUp = OrderCallFollowUpService::add( $order, $request->all() );
        } catch ( \Illuminate\Validation\ValidationException $e ) {
            return response()->json( [
                'status'  => 422,
                'message' => collect( $e->errors() )->flatten()->first() ?: 'Follow-up could not be saved.',
                'errors'  => $e->errors(),
            ], 422 );
        }

        return response()->json( [
            'status'   => 200,
            'message'  => 'Follow-up saved.',
            'follow_up'=> OrderCallFollowUpService::payload( $followUp ),
            'history'  => OrderCallFollowUpService::history( $order->fresh() ),
        ] );
    }

    public function assignableEmployees()
    {
        if ( ! isTenantAdmin() ) {
            return response()->json( [
                'status'  => 403,
                'message' => 'Only the merchant can assign orders.',
            ], 403 );
        }

        return response()->json( [
            'status'    => 200,
            'employees' => OrderEmployeeAssignmentService::assignableEmployees(),
        ] );
    }

    public function assignEmployee( Request $request )
    {
        $ids = $request->input( 'ids', $request->input( 'order_ids', [] ) );
        if ( is_string( $ids ) ) {
            $ids = preg_split( '/\s*,\s*/', $ids ) ?: [];
        }

        $validator = Validator::make( [
            'ids'         => $ids,
            'employee_id' => $request->input( 'employee_id' ),
        ], [
            'ids'         => 'required|array|min:1|max:100',
            'ids.*'       => 'integer|min:1',
            'employee_id' => 'nullable|integer|min:1',
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status'  => 422,
                'message' => 'Validation errors',
                'errors'  => $validator->messages(),
            ], 422 );
        }

        try {
            $result = OrderEmployeeAssignmentService::assign(
                (array) $ids,
                $request->filled( 'employee_id' ) ? (int) $request->input( 'employee_id' ) : null
            );
        } catch ( \InvalidArgumentException $e ) {
            return response()->json( [
                'status'  => 422,
                'message' => $e->getMessage(),
            ], 422 );
        } catch ( \RuntimeException $e ) {
            return response()->json( [
                'status'  => 403,
                'message' => $e->getMessage(),
            ], 403 );
        }

        return response()->json( [
            'status'  => 200,
            'message' => $result['employee_id']
                ? 'Orders assigned to the employee.'
                : 'Order assignment cleared.',
            'updated' => $result['updated'],
        ] );
    }

}

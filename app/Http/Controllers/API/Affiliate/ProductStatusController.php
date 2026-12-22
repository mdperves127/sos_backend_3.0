<?php

namespace App\Http\Controllers\API\Affiliate;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductDetails;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AffiliateProductRequestNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use App\Services\CrossTenantQueryService;
use App\Services\DropshipperAccessService;
use App\Services\DropshipperPricingService;
use Illuminate\Support\Facades\Schema;

class ProductStatusController extends Controller {


    public function AffiliatorProducts() {

        // Get all (product_id, tenant_id) pairs from ProductDetails to exclude
        $excludedProducts = ProductDetails::select('product_id', 'tenant_id')->get()
            ->mapWithKeys(function ($item) {
                return [$item->tenant_id . '_' . $item->product_id => true];
            });

        $dropshipperTenantId = tenant() ? (string) tenant()->id : null;

        // Filter marketplace to one merchant store by its public store_id (e.g. m1234).
        // merchant_id / tenant_id are still accepted as legacy tenant-key filters.
        $tenantIds = null;
        $storeId   = request( 'store_id' );
        $storeId   = is_string( $storeId ) || is_numeric( $storeId ) ? trim( (string) $storeId ) : '';

        if ( $storeId !== '' ) {
            // Unknown store_id matches no tenant, so the marketplace result is empty.
            $tenantIds = Tenant::on( 'mysql' )
                ->where( 'type', 'merchant' )
                ->where( 'store_id', $storeId )
                ->pluck( 'id' )
                ->all();
        } else {
            $legacyTenantId = request( 'merchant_id' ) ?: request( 'tenant_id' );
            $legacyTenantId = is_string( $legacyTenantId ) || is_numeric( $legacyTenantId )
                ? trim( (string) $legacyTenantId )
                : '';

            if ( $legacyTenantId !== '' ) {
                $tenantIds = [$legacyTenantId];
            }
        }

        // Query products across merchant tenants (or a single store when store_id is set)
        $products = CrossTenantQueryService::queryAllTenants(
            Product::class,
            function ($query) use ($dropshipperTenantId) {
                DropshipperAccessService::applyMarketplaceVisibility($query, $dropshipperTenantId);

                return $query
                    ->where('status', 'active')
                    ->where('is_affiliate', '1')
                    ->when(request('search'), fn($q, $name) => $q->where('name', 'like', "%{$name}%"))
                    ->when(request('warranty'), fn($q, $warranty) => $q->where('warranty', 'like', "%{$warranty}%"))
                    ->when(request('category_id'), function ($query) {
                        $query->where('category_id', request('category_id'));
                    })
                    ->when(request('start_stock') && request('end_stock'), function ($query) {
                        $query->whereBetween('qty', [request('start_stock'), request('end_stock')]);
                    })
                    ->when(request()->has('start_price') && request()->has('end_price'), function ($query) {
                        $query->where(function ($subQuery) {
                            $subQuery->whereBetween(DB::raw('CASE
                                WHEN discount_price IS NULL THEN selling_price
                                ELSE discount_price
                                END'), [request('start_price'), request('end_price')]);
                        });
                    })
                    ->when(request('start_commission') && request('end_commission'), function ($query) {
                        $query->whereBetween('discount_rate', [request('start_commission'), request('end_commission')]);
                    });
            },
            ['*'],
            $tenantIds
        );

        // Filter out products that exist in ProductDetails
        $products = $products->filter(function ($product) use ($excludedProducts) {
            $key = ($product->tenant_id ?? '') . '_' . $product->id;
            return !isset($excludedProducts[$key]);
        });

        // Apply additional filters and sorting
        $filteredProducts = $products->when(request('high_to_low'), function ($collection) {
            return $collection->sortByDesc(function ($product) {
                return $product->discount_price ?: $product->selling_price;
            });
        })->when(request('low_to_high'), function ($collection) {
            return $collection->sortBy(function ($product) {
                return $product->discount_price ?: $product->selling_price;
            });
        });

        // Manual pagination
        $perPage = 10;
        $currentPage = request()->get('page', 1);
        $items = $filteredProducts->forPage($currentPage, $perPage)->values();

        $product = new \Illuminate\Pagination\LengthAwarePaginator(
            $items,
            $filteredProducts->count(),
            $perPage,
            $currentPage,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return response()->json( [
            'status'  => 200,
            'products' => $product,
        ] );
    }

    public function AffiliatorProductPendingProduct() {
        $search  = request( 'search' );
        $orderId = request( 'order_id' );

        // Step 1: Get all ProductDetails where status = 2 from current tenant's database
        $query = ProductDetails::where( 'status', 2 );

        // Filter by order_id if provided
        if ( $orderId ) {
            $query->where( 'id', 'like', "%{$orderId}%" );
        }

        // Get all ProductDetails records
        $allProductDetails = $query->latest()->get();

        // Step 2: For each ProductDetails, get tenant_id and load product from that tenant's database
        $productDetailsWithProducts = collect();

        foreach ( $allProductDetails as $productDetail ) {
            // Get tenant_id from ProductDetails record
            $storedTenantId = $productDetail->tenant_id;

            if ( !$storedTenantId || !$productDetail->product_id ) {
                continue;
            }

            // Lookup tenant from central database
            $tenant = Tenant::on( 'mysql' )->find( $storedTenantId );
            if ( !$tenant ) {
                continue;
            }

            $connectionName = 'tenant_' . $tenant->id;
            $databaseName   = config( 'tenancy.database.prefix', '' ) . $tenant->id;

            // Configure connection to the tenant database specified by tenant_id
            config( [
                'database.connections.' . $connectionName => [
                    'driver'   => 'mysql',
                    'host'     => config( 'database.connections.mysql.host' ),
                    'port'     => config( 'database.connections.mysql.port' ),
                    'database' => $databaseName,
                    'username' => config( 'database.connections.mysql.username' ),
                    'password' => config( 'database.connections.mysql.password' ),
                    'charset'  => 'utf8mb4',
                    'collation'=> 'utf8mb4_unicode_ci',
                    'strict'   => false,
                ],
            ] );
            DB::purge( $connectionName );

            // Load product from the tenant database using product_id
            // Example: if tenant_id = "two" and product_id = 1, get product id=1 from tenant "two"'s database
            $product = Product::on( $connectionName )
                ->select( 'id', 'name', 'selling_price', 'discount_price', 'image' )
                ->find( $productDetail->product_id );

            if ( $product ) {
                $product->load( 'productImage' );
                $productDetail->product = $product;

                // Apply search filter after loading product
                if ( $search ) {
                    $matchesUniqid = stripos( $productDetail->uniqid, $search ) !== false;
                    $matchesProductName = stripos( $product->name, $search ) !== false;

                    if ( !$matchesUniqid && !$matchesProductName ) {
                        continue; // Skip this record if it doesn't match search
                    }
                }

                // Load vendor from the same tenant database
                if ( $productDetail->vendor_id ) {
                    $vendor = User::on( $connectionName )
                        ->select( 'id', 'name' )
                        ->find( $productDetail->vendor_id );
                    $productDetail->vendor = $vendor;
                }

                // Load affiliator from the same tenant database
                if ( $productDetail->user_id ) {
                    $affiliator = User::on( $connectionName )
                        ->select( 'id', 'name' )
                        ->find( $productDetail->user_id );
                    $productDetail->affiliator = $affiliator;
                }

                $productDetailsWithProducts->push( $productDetail );
            }
        }

        // Sort by latest
        $productDetailsWithProducts = $productDetailsWithProducts->sortByDesc( function ( $productDetail ) {
            return $productDetail->created_at ?? '';
        } )->values();

        // Manual pagination after processing
        $page    = (int) request()->get( 'page', 1 );
        $perPage = 10;
        $offset  = ( $page - 1 ) * $perPage;

        $paginatedProductDetails = $productDetailsWithProducts->slice( $offset, $perPage );
        $total                   = $productDetailsWithProducts->count();
        $lastPage                = (int) max( 1, ceil( $total / $perPage ) );

        // Build pagination URLs
        $path        = request()->url();
        $queryParams = request()->query();
        $buildUrl    = function ( $pageNum ) use ( $path, $queryParams ) {
            $queryParams['page'] = $pageNum;
            return $path . '?' . http_build_query( $queryParams );
        };

        $response = [
            'data'            => $paginatedProductDetails->values(),
            'current_page'    => $page,
            'per_page'        => $perPage,
            'total'           => $total,
            'last_page'       => $lastPage,
            'from'            => $total ? $offset + 1 : null,
            'to'              => min( $offset + $perPage, $total ),
            'path'            => $path,
            'first_page_url'  => $buildUrl( 1 ),
            'last_page_url'  => $total ? $buildUrl( $lastPage ) : null,
            'prev_page_url'  => $page > 1 ? $buildUrl( $page - 1 ) : null,
            'next_page_url'  => $page < $lastPage ? $buildUrl( $page + 1 ) : null,
        ];

        return response()->json( [
            'status'  => 200,
            'products' => $response,
        ] );
    }

    public function AffiliatorProductActiveProduct() {
        $search  = request( 'search' );
        $orderId = request( 'order_id' );

        // Include merchant-assigned products and products from assigned categories
        // alongside manually requested active listings.
        if ( tenant() && tenant()->type === 'dropshipper' ) {
            DropshipperAccessService::ensureAssignedListings( (string) tenant()->id );
        }

        // Step 1: Get all ProductDetails where status = 1 from current tenant's database
        $query = ProductDetails::where( 'status', 1 );

        // Filter by order_id if provided
        if ( $orderId ) {
            $query->where( 'id', 'like', "%{$orderId}%" );
        }

        // Get all ProductDetails records
        $allProductDetails = $query->latest()->get();

        // Step 2: For each ProductDetails, get tenant_id and load product from that tenant's database
        $productDetailsWithProducts = collect();

        foreach ( $allProductDetails as $productDetail ) {
            // Get tenant_id from ProductDetails record
            $storedTenantId = $productDetail->tenant_id;

            if ( !$storedTenantId || !$productDetail->product_id ) {
                continue;
            }

            // Lookup tenant from central database
            $tenant = Tenant::on( 'mysql' )->find( $storedTenantId );
            if ( !$tenant ) {
                continue;
            }

            $connectionName = 'tenant_' . $tenant->id;
            $databaseName   = config( 'tenancy.database.prefix', '' ) . $tenant->id;

            // Configure connection to the tenant database specified by tenant_id
            config( [
                'database.connections.' . $connectionName => [
                    'driver'   => 'mysql',
                    'host'     => config( 'database.connections.mysql.host' ),
                    'port'     => config( 'database.connections.mysql.port' ),
                    'database' => $databaseName,
                    'username' => config( 'database.connections.mysql.username' ),
                    'password' => config( 'database.connections.mysql.password' ),
                    'charset'  => 'utf8mb4',
                    'collation'=> 'utf8mb4_unicode_ci',
                    'strict'   => false,
                ],
            ] );
            DB::purge( $connectionName );

            // Load product from the tenant database using product_id
            // Example: if tenant_id = "two" and product_id = 1, get product id=1 from tenant "two"'s database
            $product = $this->loadProductWithDropshipperPricing(
                $connectionName,
                (int) $productDetail->product_id
            );

            if ( $product ) {
                $productDetail->product = $product;

                // Apply search filter after loading product
                if ( $search ) {
                    $matchesUniqid = stripos( $productDetail->uniqid, $search ) !== false;
                    $matchesProductName = stripos( $product->name, $search ) !== false;

                    if ( !$matchesUniqid && !$matchesProductName ) {
                        continue; // Skip this record if it doesn't match search
                    }
                }

                // Load vendor from the same tenant database
                if ( $productDetail->vendor_id ) {
                    $vendor = User::on( $connectionName )
                        ->select( 'id', 'name' )
                        ->find( $productDetail->vendor_id );
                    $productDetail->vendor = $vendor;
                }

                // Load affiliator from the same tenant database
                if ( $productDetail->user_id ) {
                    $affiliator = User::on( $connectionName )
                        ->select( 'id', 'name' )
                        ->find( $productDetail->user_id );
                    $productDetail->affiliator = $affiliator;
                }

                $productDetailsWithProducts->push( $productDetail );
            }
        }

        // Sort by latest
        $productDetailsWithProducts = $productDetailsWithProducts->sortByDesc( function ( $productDetail ) {
            return $productDetail->created_at ?? '';
        } )->values();

        // Manual pagination after processing
        $page    = (int) request()->get( 'page', 1 );
        $perPage = 10;
        $offset  = ( $page - 1 ) * $perPage;

        $paginatedProductDetails = $productDetailsWithProducts->slice( $offset, $perPage );
        $total                   = $productDetailsWithProducts->count();
        $lastPage                = (int) max( 1, ceil( $total / $perPage ) );

        // Build pagination URLs
        $path        = request()->url();
        $queryParams = request()->query();
        $buildUrl    = function ( $pageNum ) use ( $path, $queryParams ) {
            $queryParams['page'] = $pageNum;
            return $path . '?' . http_build_query( $queryParams );
        };

        $response = [
            'data'            => $paginatedProductDetails->values(),
            'current_page'    => $page,
            'per_page'        => $perPage,
            'total'           => $total,
            'last_page'       => $lastPage,
            'from'            => $total ? $offset + 1 : null,
            'to'              => min( $offset + $perPage, $total ),
            'path'            => $path,
            'first_page_url'  => $buildUrl( 1 ),
            'last_page_url'  => $total ? $buildUrl( $lastPage ) : null,
            'prev_page_url'  => $page > 1 ? $buildUrl( $page - 1 ) : null,
            'next_page_url'  => $page < $lastPage ? $buildUrl( $page + 1 ) : null,
        ];

        return response()->json( [
            'status'  => 200,
            'products' => $response,
        ] );
    }

    function vendorexpireproducts() {
        $userId     = Auth::id();
        $searchTerm = request( 'search' );

        $active = ProductDetails::with( 'product' )->where( 'user_id', $userId )
            ->where( 'status', 1 )
            ->whereHas( 'product' )
            ->when( $searchTerm != '', function ( $query ) use ( $searchTerm ) {
                $query->whereHas( 'product', function ( $query ) use ( $searchTerm ) {
                    $query->where( 'name', 'like', '%' . $searchTerm . '%' );
                } )
                    ->orWhere( 'uniqid', 'like', '%' . $searchTerm . '%' );
            } )
            ->whereHas( 'vendor', function ( $query ) {

                $query->withwhereHas( 'usersubscription', function ( $query ) {

                    $query->where( function ( $query ) {
                        $query->whereHas( 'subscription', function ( $query ) {
                            $query->where( 'plan_type', 'freemium' );
                        } )
                            ->where( 'expire_date', '<', now() );
                    } )
                        ->orwhere( function ( $query ) {
                            $query->whereHas( 'subscription', function ( $query ) {
                                $query->where( 'plan_type', '!=', 'freemium' );
                            } )
                                ->where( 'expire_date', '<', now()->subMonth( 1 ) );
                        } );
                } );
            } )
            ->latest()
            ->paginate( 10 )
            ->withQueryString();

        return response()->json( [
            'status' => 200,
            'active' => $active,
        ] );
    }

    public function AffiliatorProductRejct() {
        $search  = request( 'search' );
        $orderId = request( 'order_id' );

        // Step 1: Get all ProductDetails where status = 2 from current tenant's database
        $query = ProductDetails::where( 'status', 3 );

        // Filter by order_id if provided
        if ( $orderId ) {
            $query->where( 'id', 'like', "%{$orderId}%" );
        }

        // Get all ProductDetails records
        $allProductDetails = $query->latest()->get();

        // Step 2: For each ProductDetails, get tenant_id and load product from that tenant's database
        $productDetailsWithProducts = collect();

        foreach ( $allProductDetails as $productDetail ) {
            // Get tenant_id from ProductDetails record
            $storedTenantId = $productDetail->tenant_id;

            if ( !$storedTenantId || !$productDetail->product_id ) {
                continue;
            }

            // Lookup tenant from central database
            $tenant = Tenant::on( 'mysql' )->find( $storedTenantId );
            if ( !$tenant ) {
                continue;
            }

            $connectionName = 'tenant_' . $tenant->id;
            $databaseName   = config( 'tenancy.database.prefix', '' ) . $tenant->id;

            // Configure connection to the tenant database specified by tenant_id
            config( [
                'database.connections.' . $connectionName => [
                    'driver'   => 'mysql',
                    'host'     => config( 'database.connections.mysql.host' ),
                    'port'     => config( 'database.connections.mysql.port' ),
                    'database' => $databaseName,
                    'username' => config( 'database.connections.mysql.username' ),
                    'password' => config( 'database.connections.mysql.password' ),
                    'charset'  => 'utf8mb4',
                    'collation'=> 'utf8mb4_unicode_ci',
                    'strict'   => false,
                ],
            ] );
            DB::purge( $connectionName );

            // Load product from the tenant database using product_id
            // Example: if tenant_id = "two" and product_id = 1, get product id=1 from tenant "two"'s database
            $product = Product::on( $connectionName )
                ->select( 'id', 'name', 'selling_price', 'discount_price', 'image' )
                ->find( $productDetail->product_id );

            if ( $product ) {
                $product->load( 'productImage' );
                $productDetail->product = $product;

                // Apply search filter after loading product
                if ( $search ) {
                    $matchesUniqid = stripos( $productDetail->uniqid, $search ) !== false;
                    $matchesProductName = stripos( $product->name, $search ) !== false;

                    if ( !$matchesUniqid && !$matchesProductName ) {
                        continue; // Skip this record if it doesn't match search
                    }
                }

                // Load vendor from the same tenant database
                if ( $productDetail->vendor_id ) {
                    $vendor = User::on( $connectionName )
                        ->select( 'id', 'name' )
                        ->find( $productDetail->vendor_id );
                    $productDetail->vendor = $vendor;
                }

                // Load affiliator from the same tenant database
                if ( $productDetail->user_id ) {
                    $affiliator = User::on( $connectionName )
                        ->select( 'id', 'name' )
                        ->find( $productDetail->user_id );
                    $productDetail->affiliator = $affiliator;
                }

                $productDetailsWithProducts->push( $productDetail );
            }
        }

        // Sort by latest
        $productDetailsWithProducts = $productDetailsWithProducts->sortByDesc( function ( $productDetail ) {
            return $productDetail->created_at ?? '';
        } )->values();

        // Manual pagination after processing
        $page    = (int) request()->get( 'page', 1 );
        $perPage = 10;
        $offset  = ( $page - 1 ) * $perPage;

        $paginatedProductDetails = $productDetailsWithProducts->slice( $offset, $perPage );
        $total                   = $productDetailsWithProducts->count();
        $lastPage                = (int) max( 1, ceil( $total / $perPage ) );

        // Build pagination URLs
        $path        = request()->url();
        $queryParams = request()->query();
        $buildUrl    = function ( $pageNum ) use ( $path, $queryParams ) {
            $queryParams['page'] = $pageNum;
            return $path . '?' . http_build_query( $queryParams );
        };

        $response = [
            'data'            => $paginatedProductDetails->values(),
            'current_page'    => $page,
            'per_page'        => $perPage,
            'total'           => $total,
            'last_page'       => $lastPage,
            'from'            => $total ? $offset + 1 : null,
            'to'              => min( $offset + $perPage, $total ),
            'path'            => $path,
            'first_page_url'  => $buildUrl( 1 ),
            'last_page_url'  => $total ? $buildUrl( $lastPage ) : null,
            'prev_page_url'  => $page > 1 ? $buildUrl( $page - 1 ) : null,
            'next_page_url'  => $page < $lastPage ? $buildUrl( $page + 1 ) : null,
        ];

        return response()->json( [
            'status'  => 200,
            'products' => $response,
        ] );
    }

    public function AffiliatorProductRequest( Request $request, $tenant_id, $id ) {

        // $getmembershipdetails = getmembershipdetails();
        $acceptableproduct    = ProductDetails::where( ['tenant_id' => tenant()->id, 'status' => 1] )->count();

        // $productecreateqty = $getmembershipdetails?->product_request;

        $totalcreatedproduct = ProductDetails::where( 'tenant_id', tenant()->id )->count();

        // if ( ismembershipexists() != 1 ) {
        //     return responsejson( 'You do not have a membership', 'fail' );
        // }

        // if ( isactivemembership() != 1 ) {
        //     return responsejson( 'Membership expired!', 'fail' );
        // }

        // if ( $productecreateqty <= $totalcreatedproduct ) {
        //     return responsejson( 'You can not send product request more then ' . $productecreateqty . '.', 'fail' );
        // }

        // if ($getmembershipdetails?->product_approve <= $acceptableproduct) {
        //     return responsejson('Vendor product accept limit over.', 'fail');
        // }





        $dropshipper = tenant();
        if ( $denied = DropshipperAccessService::dropshipperIneligibilityReason( $dropshipper ) ) {
            return response()->json( [
                'status'  => 403,
                'message' => $denied,
            ], 403 );
        }

        $merchantConnection = DropshipperAccessService::merchantConnection( $tenant_id );
        $existproduct       = $merchantConnection
            ? DropshipperAccessService::accessibleProduct( $tenant_id, (string) $dropshipper->id, (int) $id )
            : null;

        if ( ! $existproduct ) {
            return $this->response( 'Product not fount' );
        }

        $autoApprove = DropshipperAccessService::shouldAutoApprove( $merchantConnection, (string) $dropshipper->id, $existproduct );
        $newStatus   = $autoApprove ? DropshipperAccessService::DETAIL_ACTIVE : DropshipperAccessService::DETAIL_PENDING;

        $result = DB::connection( ( new ProductDetails() )->getConnectionName() )->transaction( function () use ( $tenant_id, $existproduct, $newStatus ) {
            $existing = ProductDetails::query()
                ->where( 'tenant_id', (string) $tenant_id )
                ->where( 'product_id', $existproduct->id )
                ->lockForUpdate()
                ->orderByRaw( 'FIELD(status, 1, 2, 3)' )
                ->first();

            if ( $existing && (int) $existing->status === DropshipperAccessService::DETAIL_ACTIVE ) {
                return ['duplicate' => true, 'message' => 'This product is already in your store.', 'detail' => $existing];
            }

            if ( $existing && (int) $existing->status === DropshipperAccessService::DETAIL_PENDING ) {
                if ( $newStatus === DropshipperAccessService::DETAIL_PENDING ) {
                    return ['duplicate' => true, 'message' => 'A request for this product is already pending.', 'detail' => $existing];
                }
            }

            // Re-use a rejected/pending row instead of creating a duplicate request.
            $product = $existing ?: new ProductDetails();
            if ( ! $existing ) {
                $product->product_id = $existproduct->id;
                $product->vendor_id  = 0;
                $product->user_id    = 0;
                $product->tenant_id  = $tenant_id;
                $product->uniqid     = uniqid();
            }
            $product->status = $newStatus;
            $product->reason = request( 'reason' );
            $product->save();

            return ['duplicate' => false, 'detail' => $product];
        } );

        if ( $result['duplicate'] ) {
            return response()->json( [
                'status'                => 409,
                'message'               => $result['message'],
                'product_detail_status' => (int) $result['detail']->status,
            ], 409 );
        }

        // $user = User::where( 'id', $product->vendor_id )->first();
        // Notification::send( $user, new AffiliateProductRequestNotification( $user, $product ) );
        return response()->json( [
            'status'                => 200,
            'message'               => $autoApprove
                ? 'Product added to your store.'
                : 'Product Request Successfully Please Wait',
            'auto_approved'         => $autoApprove,
            'product_detail_status' => (int) $result['detail']->status,
        ] );
    }

    /**
     * Load a merchant product with dropshipper pricing rules for list/detail UIs.
     */
    private function loadProductWithDropshipperPricing( string $connectionName, int $productId ): ?Product {
        $productColumns = [
            'id',
            'name',
            'selling_price',
            'discount_price',
            'image',
        ];

        foreach ( [
            'allow_custom_selling_price',
            'dropshipper_price_mode',
            'dropshipper_min_price',
            'dropshipper_max_price',
            'dropshipper_fixed_price',
        ] as $pricingColumn ) {
            if ( Schema::connection( $connectionName )->hasColumn( 'products', $pricingColumn ) ) {
                $productColumns[] = $pricingColumn;
            }
        }

        $product = Product::on( $connectionName )
            ->select( $productColumns )
            ->find( $productId );

        if ( ! $product ) {
            return null;
        }

        $product->load( 'productImage' );
        $product->setAttribute(
            'dropshipper_pricing',
            DropshipperPricingService::publicRules( $product )
        );

        return $product;
    }
}

<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Support\PublicApiCache;
use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Category;
use App\Models\Subcategory;
use App\Models\Brand;
use App\Models\ProductDetails;
use App\Models\Tenant;
use App\Models\User;
use App\Models\MPCategory;
use App\Models\MPSubCategory;
use App\Models\MPBrand;
use Illuminate\Support\Facades\DB;
use App\Models\ServiceContent;
use App\Models\Banner;
use App\Models\CmsSetting;
use App\Models\TenantContactFormData;
use App\Models\Order;
use App\Models\Offer;
use App\Models\Color;
use App\Models\Size;
use App\Models\News;
use App\Models\NCategory;
use App\Models\UserSubscription;
use App\Models\ProductRating;
use App\Models\ProductBundle;
use App\Models\ProductPreOrder;
use App\Models\VariantAttribute;
use App\Models\VariantAttributeValue;
use App\Service\Vendor\ProductVariantService;
use App\Services\ProductPreOrderService;
use App\Services\TenantFrontendDemoDataService;


class MerchantFrontendController extends Controller
{
    /**
     * Optional ?limit= on product list endpoints. Returns null when omitted (keep current query size).
     */
    private function requestListLimit( Request $request ): ?int {
        if ( !$request->has( 'limit' ) || $request->get( 'limit' ) === '' || $request->get( 'limit' ) === null ) {
            return null;
        }
        $limit = (int) $request->get( 'limit' );

        return $limit > 0 ? $limit : null;
    }

    /**
     * Pagination page size: ?limit= overrides ?per_page=; default matches previous behavior.
     */
    private function requestPerPage( Request $request, int $default = 10 ): int {
        $limit = $this->requestListLimit( $request );
        if ( $limit !== null ) {
            return $limit;
        }
        $perPage = (int) $request->get( 'per_page', $default );

        return $perPage > 0 ? $perPage : $default;
    }

    private function applyListLimitToQuery( $query, Request $request ) {
        $limit = $this->requestListLimit( $request );
        if ( $limit !== null ) {
            $query->limit( $limit );
        }

        return $query;
    }

    private function applyWebsiteVisibleProductFilter( $query ) {
        return $query->shownOnWebsite();
    }

    /**
     * Hide theme-import duplicate variants from storefront grids (same photo, different suffix name).
     */
    private function applyStorefrontCatalogFilter( $query ) {
        foreach ( [ 'Special Edition', 'Limited Collection', 'Premium Drape', 'Premium Fit' ] as $suffix ) {
            $query->where( 'name', 'not like', '%' . $suffix );
        }

        return $query;
    }

    /**
     * Keep only one product per image path so side-by-side grids stay visually unique.
     */
    private function dedupeProductsByImage( $products ) {
        $seen = [];

        return collect( $products )->filter( function ( $product ) use ( &$seen ) {
            $image = $product->image ?? null;

            if ( ! $image && $product->relationLoaded( 'productImage' ) ) {
                $first = $product->productImage->first();
                $image = $first->image ?? null;
            }

            if ( ! $image ) {
                return true;
            }

            if ( isset( $seen[ $image ] ) ) {
                return false;
            }

            $seen[ $image ] = true;

            return true;
        } )->values();
    }

    /**
     * Avoid duplicate price on storefront when discount_price equals selling_price.
     */
    private function normalizeProductPrices( $products ) {
        return collect( $products )->map( function ( $product ) {
            if ( ! $product instanceof \Illuminate\Database\Eloquent\Model ) {
                return $product;
            }

            if (
                $product->discount_price !== null
                && (float) $product->discount_price === (float) $product->selling_price
            ) {
                $product->setAttribute( 'discount_price', null );
            }

            $this->attachPreOrderMeta( $product );

            return $product;
        } )->values();
    }

    private function attachPreOrderMeta( $product ): void
    {
        if ( ! is_object( $product ) || ! isset( $product->id ) ) {
            return;
        }

        if ( ! ProductPreOrderService::isPreOrderProduct( $product ) ) {
            $product->setAttribute( 'is_pre_order', false );
            $product->setAttribute( 'pre_order_info', null );

            return;
        }

        $settings = null;
        if ( method_exists( $product, 'relationLoaded' ) && $product->relationLoaded( 'preOrderSettings' ) ) {
            $settings = $product->preOrderSettings;
        } else {
            $connection = method_exists( $product, 'getConnectionName' )
                ? $product->getConnectionName()
                : null;
            $query = $connection
                ? ProductPreOrder::on( $connection )
                : ProductPreOrder::query();
            $settings = $query->where( 'product_id', $product->id )->first();
        }

        $product->setAttribute( 'is_pre_order', true );
        $product->setAttribute( 'pre_order_info', ProductPreOrderService::publicPayload( $settings, $product ) );
    }

    private function jsonProducts( $products ) {
        return response()->json( $this->normalizeProductPrices( $products ) );
    }

    private function paginateProductCollection( Request $request, $products, int $defaultPerPage = 10 ): array {
        $products = $this->normalizeProductPrices( $products );
        $page    = max( 1, (int) $request->get( 'page', 1 ) );
        $perPage = $this->requestPerPage( $request, $defaultPerPage );
        $offset  = ( $page - 1 ) * $perPage;

        $total             = $products->count();
        $paginatedProducts = $products->slice( $offset, $perPage );
        $lastPage          = (int) max( 1, ceil( $total / $perPage ) );

        $path        = $request->url();
        $queryParams = $request->query();
        $buildUrl    = function ( $pageNum ) use ( $path, $queryParams ) {
            $queryParams['page'] = $pageNum;

            return $path . '?' . http_build_query( $queryParams );
        };

        return [
            'data'             => $paginatedProducts->values(),
            'current_page'     => $page,
            'per_page'         => $perPage,
            'limit'            => $this->requestListLimit( $request ),
            'total'            => $total,
            'last_page'        => $lastPage,
            'from'             => $total > 0 ? $offset + 1 : null,
            'to'               => $total > 0 ? min( $offset + $perPage, $total ) : null,
            'path'             => $path,
            'first_page_url'   => $buildUrl( 1 ),
            'last_page_url'    => $buildUrl( $lastPage ),
            'prev_page_url'    => $page > 1 ? $buildUrl( $page - 1 ) : null,
            'next_page_url'    => $page < $lastPage ? $buildUrl( $page + 1 ) : null,
            'links'            => paginationLinks( $page, $lastPage, $buildUrl ),
        ];
    }

    private function buildProductReviewPayload( int $productId, ?string $connection = null ): array {
        $ratingQuery = visibleProductRatingsQuery( $connection )->where( 'product_id', $productId );

        return [
            'average_rating'  => round( (float) ( clone $ratingQuery )->avg( 'rating' ), 1 ),
            'total_reviews'   => ( clone $ratingQuery )->count(),
            'reviews_preview' => ( clone $ratingQuery )
                ->with( 'user:id,name' )
                ->latest()
                ->limit( 5 )
                ->get( ['id', 'user_id', 'product_id', 'rating', 'comment', 'created_at'] ),
        ];
    }

    private function attachDropshipperProductMeta( $product, ProductDetails $productDetail ): void {
        $product->profit_amount                 = $productDetail->profit_amount;
        $product->dropshipper_selling_price     = $productDetail->selling_price ?? null;
        $product->dropshipper_product_detail_id = $productDetail->id;
        $product->dropshipper_uniqid            = $productDetail->uniqid;
        $product->merchant_tenant_id            = $productDetail->tenant_id ? (string) $productDetail->tenant_id : null;
    }

    /**
     * Parse comma-separated or array filter IDs from the storefront request.
     *
     * @return array<int, string>
     */
    private function parseStorefrontIdList( mixed $value ): array {
        if ( $value === null || $value === '' ) {
            return [];
        }

        $parts = is_array( $value )
            ? array_map( static fn ( $id ) => trim( (string) $id ), $value )
            : array_map( 'trim', explode( ',', (string) $value ) );

        $ignored = ['', 'all', 'null', 'undefined', 'none'];

        return array_values( array_filter(
            $parts,
            static fn ( $id ) => ! in_array( strtolower( $id ), $ignored, true )
        ) );
    }

    /**
     * First present request value among keys (handles empty-string keys from the frontend).
     */
    private function requestFirstFilled( Request $request, array $keys ): mixed {
        foreach ( $keys as $key ) {
            if ( ! $request->exists( $key ) ) {
                continue;
            }
            $value = $request->get( $key );
            if ( $value === null || $value === '' ) {
                continue;
            }
            if ( is_array( $value ) && $value === [] ) {
                continue;
            }

            return $value;
        }

        return null;
    }

    /**
     * Apply the same storefront filters for merchant and dropshipper catalogs.
     * Match both local and marketplace IDs so dropshipper shops keep working whether
     * the frontend sends marketplace IDs or legacy local IDs.
     */
    private function applyStorefrontProductFilters( $query, Request $request, bool $forDropshipper = false ) {
        $categoryIds = $this->parseStorefrontIdList(
            $this->requestFirstFilled( $request, ['category_id', 'categoryIds'] )
        );
        $subcategoryIds = $this->parseStorefrontIdList(
            $this->requestFirstFilled( $request, ['sub_category_id', 'subcategory_id', 'subcategoryIds'] )
        );
        $brandIds = $this->parseStorefrontIdList(
            $this->requestFirstFilled( $request, ['brand_id', 'brandIds'] )
        );
        $productIds = $this->parseStorefrontIdList(
            $this->requestFirstFilled( $request, ['product_id', 'productIds'] )
        );
        $minPrice = $this->requestFirstFilled( $request, ['min_price'] );
        $maxPrice = $this->requestFirstFilled( $request, ['max_price'] );
        $colorId  = $this->requestFirstFilled( $request, ['color_id'] );
        $sizeId   = $this->requestFirstFilled( $request, ['size_id'] );
        $search   = trim( (string) ( $this->requestFirstFilled( $request, ['search'] ) ?? '' ) );

        if ( $productIds !== [] ) {
            $query->whereIn( 'id', $productIds );
        }

        if ( $categoryIds !== [] ) {
            $query->where( function ( $q ) use ( $categoryIds, $forDropshipper ) {
                if ( $forDropshipper ) {
                    // Prefer marketplace IDs (dropshipper category API), still accept local IDs.
                    $q->whereIn( 'market_place_category_id', $categoryIds )
                        ->orWhereIn( 'category_id', $categoryIds );
                } else {
                    $q->whereIn( 'category_id', $categoryIds )
                        ->orWhereIn( 'market_place_category_id', $categoryIds );
                }
            } );
        }

        if ( $subcategoryIds !== [] ) {
            $query->where( function ( $q ) use ( $subcategoryIds, $forDropshipper ) {
                if ( $forDropshipper ) {
                    $q->whereIn( 'market_place_subcategory_id', $subcategoryIds )
                        ->orWhereIn( 'subcategory_id', $subcategoryIds );
                } else {
                    $q->whereIn( 'subcategory_id', $subcategoryIds )
                        ->orWhereIn( 'market_place_subcategory_id', $subcategoryIds );
                }
            } );
        }

        if ( $brandIds !== [] ) {
            $query->where( function ( $q ) use ( $brandIds, $forDropshipper ) {
                if ( $forDropshipper ) {
                    $q->whereIn( 'market_place_brand_id', $brandIds )
                        ->orWhereIn( 'brand_id', $brandIds );
                } else {
                    $q->whereIn( 'brand_id', $brandIds )
                        ->orWhereIn( 'market_place_brand_id', $brandIds );
                }
            } );
        }

        // SQL price filter uses merchant catalog price. Dropshipper selling price is
        // re-checked after meta attach in filterProductCollectionByPrice().
        if ( $minPrice !== null || $maxPrice !== null ) {
            $query->where( function ( $q ) use ( $minPrice, $maxPrice ) {
                $q->whereRaw( 'COALESCE(discount_price, selling_price) >= ?', [(float) ( $minPrice ?? 0 )] )
                    ->whereRaw( 'COALESCE(discount_price, selling_price) <= ?', [(float) ( $maxPrice ?? 999999999 )] );
            } );
        }

        if ( $colorId !== null && (int) $colorId > 0 ) {
            $query->whereExists( function ( $q ) use ( $colorId ) {
                $q->select( DB::raw( 1 ) )
                    ->from( 'product_variants' )
                    ->whereColumn( 'product_variants.product_id', 'products.id' )
                    ->where( 'product_variants.color_id', (int) $colorId )
                    ->whereNull( 'product_variants.deleted_at' );
            } );
        }

        if ( $sizeId !== null && (int) $sizeId > 0 ) {
            $query->whereExists( function ( $q ) use ( $sizeId ) {
                $q->select( DB::raw( 1 ) )
                    ->from( 'product_variants' )
                    ->whereColumn( 'product_variants.product_id', 'products.id' )
                    ->where( 'product_variants.size_id', (int) $sizeId )
                    ->whereNull( 'product_variants.deleted_at' );
            } );
        }

        if ( $search !== '' ) {
            $query->where( function ( $q ) use ( $search ) {
                $q->where( 'name', 'like', '%' . $search . '%' )
                    ->orWhere( 'uniqid', 'like', '%' . $search . '%' )
                    ->orWhere( 'sku', 'like', '%' . $search . '%' );
            } );
        }

        return $query;
    }

    private function effectiveStorefrontPrice( $product ): float {
        if (
            is_object( $product )
            && isset( $product->dropshipper_selling_price )
            && $product->dropshipper_selling_price !== null
            && $product->dropshipper_selling_price !== ''
        ) {
            return (float) $product->dropshipper_selling_price;
        }

        $discount = is_object( $product ) ? ( $product->discount_price ?? null ) : null;
        $selling  = is_object( $product ) ? ( $product->selling_price ?? 0 ) : 0;

        return (float) ( ( $discount !== null && $discount !== '' ) ? $discount : $selling );
    }

    /**
     * Re-apply price bounds using dropshipper selling price when present.
     */
    private function filterProductCollectionByPrice( $products, Request $request ) {
        $minPrice = $this->requestFirstFilled( $request, ['min_price'] );
        $maxPrice = $this->requestFirstFilled( $request, ['max_price'] );

        if ( $minPrice === null && $maxPrice === null ) {
            return collect( $products )->values();
        }

        $min = (float) ( $minPrice ?? 0 );
        $max = (float) ( $maxPrice ?? 999999999 );

        return collect( $products )->filter( function ( $product ) use ( $min, $max ) {
            $price = $this->effectiveStorefrontPrice( $product );

            return $price >= $min && $price <= $max;
        } )->values();
    }

    private function sortProductCollection( $products, Request $request ) {
        $products = collect( $products );
        $sort     = strtolower( (string) $request->get( 'sort', $request->get( 'sort_by', '' ) ) );
        $order    = strtolower( (string) $request->get( 'order', $request->get( 'sort_order', 'asc' ) ) );
        $desc     = in_array( $order, ['desc', 'high_to_low'], true )
            || $request->boolean( 'high_to_low' )
            || $sort === 'price_desc'
            || $sort === 'high_to_low';

        if ( $request->boolean( 'low_to_high' ) || $sort === 'price_asc' || $sort === 'low_to_high' ) {
            $desc = false;
            $sort = 'price';
        }

        if ( in_array( $sort, ['price', 'price_asc', 'price_desc', 'high_to_low', 'low_to_high'], true )
            || $request->boolean( 'high_to_low' )
            || $request->boolean( 'low_to_high' )
        ) {
            return $desc
                ? $products->sortByDesc( fn ( $p ) => $this->effectiveStorefrontPrice( $p ) )->values()
                : $products->sortBy( fn ( $p ) => $this->effectiveStorefrontPrice( $p ) )->values();
        }

        if ( $sort === 'name' ) {
            return $desc
                ? $products->sortByDesc( fn ( $p ) => strtolower( (string) ( $p->name ?? '' ) ) )->values()
                : $products->sortBy( fn ( $p ) => strtolower( (string) ( $p->name ?? '' ) ) )->values();
        }

        if ( in_array( $sort, ['newest', 'latest', 'created_at'], true ) ) {
            return $products->sortByDesc( function ( $p ) {
                $value = $p->created_at ?? null;

                return $value ? strtotime( (string) $value ) : 0;
            } )->values();
        }

        // Default: keep insertion order (merchant query order / dropshipper detail order).
        return $products->values();
    }

    public function products(Request $request)
    {
        $demo = app( TenantFrontendDemoDataService::class );
        if ( $demo->isActive() ) {
            $products = $demo->filterProducts( $demo->products(), $request );
            $products = $this->sortProductCollection( $products, $request );
            $payload  = $this->paginateProductCollection( $request, $products );

            if ( ! $request->attributes->get( 'page_builder_skip', false ) ) {
                $pageBuilder = app( \App\Http\Controllers\API\Vendor\PageBuilderController::class )
                    ->resolvePublishedShopPageData();

                $payload['page_builder'] = $pageBuilder;
                $needFields              = $this->extractPageBuilderNeedFields( $pageBuilder );
                $payload['data']         = $this->projectProductNeedFields( $payload['data'], $needFields );
            }

            return response()->json( $payload );
        }

        $isDropshipper = tenant() && tenant()->type === 'dropshipper';

        if ( $isDropshipper ) {
            $allProductDetails = ProductDetails::where( 'status', 1 )->get();
            $products          = collect();

            foreach ( $allProductDetails->groupBy( 'tenant_id' ) as $storedTenantId => $details ) {
                if ( ! $storedTenantId ) {
                    continue;
                }

                $connectionName = $this->configureMerchantConnection( (string) $storedTenantId );
                if ( ! $connectionName ) {
                    continue;
                }

                $approvedIds = $details->pluck( 'product_id' )->filter()->unique()->values();
                if ( $approvedIds->isEmpty() ) {
                    continue;
                }

                // Keep prior dropshipper visibility (is_show_website only) — do not require
                // status=active here; some merchant catalogs use other status values.
                $productQuery = $this->applyWebsiteVisibleProductFilter(
                    Product::on( $connectionName )
                        ->with( 'category', 'subcategory', 'brand', 'productImage', 'productdetails', 'vendor' )
                        ->whereIn( 'id', $approvedIds )
                );

                $this->applyStorefrontProductFilters( $productQuery, $request, true );

                try {
                    $found = $productQuery->get()->keyBy( 'id' );
                } catch ( \Exception $e ) {
                    \Log::warning( 'dropshipper.storefront_products_query_failed', [
                        'merchant_tenant_id' => (string) $storedTenantId,
                        'message'            => $e->getMessage(),
                    ] );
                    continue;
                }

                foreach ( $details as $productDetail ) {
                    $product = $found->get( $productDetail->product_id );
                    if ( $product ) {
                        $this->attachDropshipperProductMeta( $product, $productDetail );
                        $products->push( $product );
                    }
                }
            }

            $products = $this->filterProductCollectionByPrice( $products, $request );
        } else {
            $productQuery = $this->applyWebsiteVisibleProductFilter(
                Product::with( 'category', 'subcategory', 'brand', 'productImage', 'productdetails' )
            );

            $this->applyStorefrontProductFilters( $productQuery, $request, false );

            $products = $productQuery->get();
        }

        $products = $this->sortProductCollection( $products, $request );
        $payload  = $this->paginateProductCollection( $request, $products );

        if ( ! $request->attributes->get( 'page_builder_skip', false ) ) {
            $pageBuilder = app( \App\Http\Controllers\API\Vendor\PageBuilderController::class )
                ->resolvePublishedShopPageData();

            $payload['page_builder'] = $pageBuilder;

            // Always project to the storefront catalog shape so merchant and
            // dropshipper tenants return the same data keys (even when page_builder is null).
            $needFields          = $this->extractPageBuilderNeedFields( $pageBuilder );
            $payload['data']     = $this->projectProductNeedFields( $payload['data'], $needFields );
        }

        return response()->json( $payload );
    }

    /**
     * Default public catalog fields (matches typical shop1 needFields).
     *
     * @return array<int, string>
     */
    private function defaultStorefrontNeedFields(): array
    {
        return [
            'slug',
            'name',
            'short_description',
            'selling_price',
            'original_price',
            'discount_type',
            'discount_rate',
            'image',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $pageBuilder
     * @return array<int, string>
     */
    private function extractPageBuilderNeedFields( ?array $pageBuilder ): array
    {
        if ( ! $pageBuilder ) {
            return $this->defaultStorefrontNeedFields();
        }

        $fallback = [];

        foreach ( $pageBuilder['blocks'] ?? [] as $block ) {
            if ( ! is_array( $block ) ) {
                continue;
            }

            $fields = $block['data']['needFields'] ?? null;
            if ( ! is_array( $fields ) || $fields === [] ) {
                continue;
            }

            $normalized = array_values( array_filter(
                $fields,
                fn ( $field ) => is_string( $field ) && trim( $field ) !== ''
            ) );

            if ( $normalized === [] ) {
                continue;
            }

            $type = strtolower( (string) ( $block['type'] ?? '' ) );
            if (
                str_starts_with( $type, 'shop' )
                || str_starts_with( $type, 'product' )
            ) {
                return $normalized;
            }

            if ( $fallback === [] ) {
                $fallback = $normalized;
            }
        }

        return $fallback !== [] ? $fallback : $this->defaultStorefrontNeedFields();
    }

    /**
     * @param  mixed                $products
     * @param  array<int, string>   $fields
     * @return array<int, array<string, mixed>>
     */
    private function projectProductNeedFields( $products, array $fields ): array
    {
        return collect( $products )->map( function ( $product ) use ( $fields ) {
            if ( $product instanceof \Illuminate\Database\Eloquent\Model ) {
                $item = $product->toArray();
            } elseif ( is_array( $product ) ) {
                $item = $product;
            } elseif ( is_object( $product ) ) {
                $item = (array) $product;
            } else {
                return [];
            }

            // Dropshipper custom selling price should surface as selling_price in the catalog.
            if (
                array_key_exists( 'dropshipper_selling_price', $item )
                && $item['dropshipper_selling_price'] !== null
                && $item['dropshipper_selling_price'] !== ''
            ) {
                $item['selling_price'] = $item['dropshipper_selling_price'];
            }

            $projected = [];
            foreach ( $fields as $field ) {
                $projected[ $field ] = $item[ $field ] ?? null;
            }

            return $projected;
        } )->values()->all();
    }

    /**
     * Active product bundles for merchant storefront (not mixed into normal products).
     */
    public function bundles( Request $request )
    {
        if ( ! function_exists( 'tenant' ) || ! tenant() || tenant( 'type' ) !== 'merchant' ) {
            return response()->json( [
                'data' => [],
                'total' => 0,
                'message' => 'Bundles are only available on merchant storefronts.',
            ] );
        }

        $query = ProductBundle::active()
            ->with( [
                'category:id,name',
                'subcategory:id,name,category_id',
                'items.product:id,name,image,sku,selling_price,discount_price',
            ] )
            ->when( $request->filled( 'category_id' ), function ( $q ) use ( $request ) {
                $ids = array_filter( array_map( 'trim', explode( ',', (string) $request->get( 'category_id' ) ) ) );
                if ( $ids !== [] ) {
                    $q->whereIn( 'category_id', $ids );
                }
            } )
            ->when( $request->filled( 'sub_category_id' ), fn ( $q ) => $q->where( 'subcategory_id', $request->get( 'sub_category_id' ) ) )
            ->when( $request->filled( 'subcategory_id' ), fn ( $q ) => $q->where( 'subcategory_id', $request->get( 'subcategory_id' ) ) )
            ->latest();

        $bundles = $query->get()->map( function ( ProductBundle $bundle ) {
            $regular = $bundle->calculateRegularPrice();

            return [
                'id'             => $bundle->id,
                'name'           => $bundle->name,
                'type'           => 'bundle',
                'category_id'    => $bundle->category_id,
                'subcategory_id' => $bundle->subcategory_id,
                'category'       => $bundle->category,
                'subcategory'    => $bundle->subcategory,
                'bundle_price'   => (float) $bundle->bundle_price,
                'regular_price'  => $regular,
                'savings'        => round( max( 0, $regular - (float) $bundle->bundle_price ), 2 ),
                'items'          => $bundle->items->map( function ( $item ) {
                    $unit = $item->product
                        ? (float) ( $item->product->discount_price ?: $item->product->selling_price ?: 0 )
                        : 0;

                    return [
                        'product_id' => (int) $item->product_id,
                        'quantity'   => (int) $item->quantity,
                        'unit_price' => $unit,
                        'product'    => $item->product ? [
                            'id'    => $item->product->id,
                            'name'  => $item->product->name,
                            'image' => $item->product->image,
                            'sku'   => $item->product->sku,
                        ] : null,
                    ];
                } )->values(),
            ];
        } );

        return response()->json( $this->paginateProductCollection( $request, $bundles ) );
    }

    public function bundle( $id )
    {
        if ( ! function_exists( 'tenant' ) || ! tenant() || tenant( 'type' ) !== 'merchant' ) {
            return response()->json( [
                'status'  => 404,
                'message' => 'Bundle not found',
            ], 404 );
        }

        $bundle = ProductBundle::active()
            ->with( [
                'category:id,name',
                'subcategory:id,name,category_id',
                'items.product:id,name,image,sku,selling_price,discount_price',
            ] )
            ->find( $id );

        if ( ! $bundle ) {
            return response()->json( [
                'status'  => 404,
                'message' => 'Bundle not found',
            ], 404 );
        }

        $regular = $bundle->calculateRegularPrice();

        return response()->json( [
            'status' => 200,
            'bundle' => [
                'id'             => $bundle->id,
                'name'           => $bundle->name,
                'type'           => 'bundle',
                'category_id'    => $bundle->category_id,
                'subcategory_id' => $bundle->subcategory_id,
                'category'       => $bundle->category,
                'subcategory'    => $bundle->subcategory,
                'bundle_price'   => (float) $bundle->bundle_price,
                'regular_price'  => $regular,
                'savings'        => round( max( 0, $regular - (float) $bundle->bundle_price ), 2 ),
                'items'          => $bundle->items->map( function ( $item ) {
                    $unit = $item->product
                        ? (float) ( $item->product->discount_price ?: $item->product->selling_price ?: 0 )
                        : 0;

                    return [
                        'product_id' => (int) $item->product_id,
                        'quantity'   => (int) $item->quantity,
                        'unit_price' => $unit,
                        'product'    => $item->product,
                    ];
                } )->values(),
            ],
        ] );
    }

    public function product( Request $request, $slug )
    {
        $demo = app( TenantFrontendDemoDataService::class );
        if ( $demo->isActive() ) {
            $product = $demo->products()->first( function ( $item ) use ( $slug ) {
                return (string) data_get( $item, 'slug' ) === (string) $slug;
            } );

            if ( ! $product ) {
                return response()->json( [
                    'status'  => 404,
                    'message' => 'Product not found',
                ] );
            }

            $related_products = $demo->products()
                ->filter( function ( $item ) use ( $product ) {
                    return (int) data_get( $item, 'id' ) !== (int) data_get( $product, 'id' )
                        && (int) data_get( $item, 'category_id' ) === (int) data_get( $product, 'category_id' );
                } )
                ->values();

            if ( ( $limit = $this->requestListLimit( $request ) ) !== null ) {
                $related_products = $related_products->take( $limit )->values();
            }

            return response()->json( [
                'product'          => $product,
                'related_products' => $related_products,
                'reviews'          => [
                    'average_rating'  => 0.0,
                    'total_reviews'   => 0,
                    'reviews_preview' => [],
                ],
                'page_builder'     => app( \App\Http\Controllers\API\Vendor\PageBuilderController::class )
                    ->resolvePublishedShopDetailsPageData(),
            ] );
        }

        $reviewConnection = null;

        if(tenant()->type == 'dropshipper') {
            $product           = null;
            $reviewConnection  = null;
            $related_products  = collect();

            $productDetailsByTenant = ProductDetails::where( 'status', 1 )->get()->groupBy( 'tenant_id' );

            foreach ( $productDetailsByTenant as $storedTenantId => $productDetails ) {
                if ( ! $storedTenantId ) {
                    continue;
                }

                $tenant = Tenant::on( 'mysql' )->find( $storedTenantId );
                if ( ! $tenant ) {
                    continue;
                }

                $connectionName = 'tenant_' . $tenant->id;
                $databaseName   = config( 'tenancy.database.prefix', '' ) . $tenant->id;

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

                $approvedProductIds = $productDetails->pluck( 'product_id' )->filter()->unique()->values();

                if ( $approvedProductIds->isEmpty() ) {
                    continue;
                }

                $product = $this->applyWebsiteVisibleProductFilter(
                    Product::on( $connectionName )
                        ->with( [
                            'category',
                            'subcategory',
                            'brand',
                            'productImage',
                            'productdetails',
                            'vendor',
                            'preOrderSettings',
                            'productVariant.size',
                            'productVariant.unit',
                            'productVariant.color',
                            'productVariant.product',
                        ] )
                        ->where( 'slug', $slug )
                        ->whereIn( 'id', $approvedProductIds )
                )->first();

                if ( ! $product ) {
                    continue;
                }

                $matchingDetail = $productDetails->firstWhere( 'product_id', $product->id );
                if ( $matchingDetail ) {
                    $this->attachDropshipperProductMeta( $product, $matchingDetail );
                }

                $reviewConnection = $connectionName;

                $relatedQuery = $this->applyWebsiteVisibleProductFilter(
                    Product::on( $connectionName )
                        ->with( 'category', 'subcategory', 'brand', 'productImage', 'productdetails', 'vendor' )
                        ->where( 'market_place_category_id', $product->market_place_category_id )
                        ->where( 'id', '!=', $product->id )
                );
                $related_products = $this->applyListLimitToQuery( $relatedQuery, $request )->get();

                break;
            }

            if ( ! $product ) {
                return response()->json( [
                    'status'  => 404,
                    'message' => 'Product not found',
                ] );
            }
        } else {
            $product = $this->applyWebsiteVisibleProductFilter(
                Product::with( [
                    'category',
                    'subcategory',
                    'brand',
                    'productImage',
                    'productdetails',
                    'vendor',
                    'preOrderSettings',
                    'productVariant.size',
                    'productVariant.unit',
                    'productVariant.color',
                    'productVariant.product',
                ] )->where( 'slug', $slug )
            )->first();

            if ( !$product ) {
                return response()->json( [
                    'status'  => 404,
                    'message' => 'Product not found',
                ] );
            }

            $relatedQuery = $this->applyWebsiteVisibleProductFilter(
                Product::with( 'category', 'subcategory', 'brand', 'productImage', 'productdetails', 'vendor' )
                    ->where( 'category_id', $product->category_id )
                    ->where( 'id', '!=', $product->id )
            );
            $related_products = $this->applyListLimitToQuery( $relatedQuery, $request )->get();
        }

        $reviewPayload = $this->buildProductReviewPayload( $product->id, $reviewConnection );
        $this->attachPreOrderMeta( $product );
        $this->attachVariantPricingMeta( $product );

        return response()->json([
            'product' => $product,
            'related_products' => $related_products,
            'reviews' => $reviewPayload,
            'page_builder' => app( \App\Http\Controllers\API\Vendor\PageBuilderController::class )
                ->resolvePublishedShopDetailsPageData(),
        ]);
    }

    /**
     * Expose storefront variant selection data:
     * - variants[] with rate/price/effective_price/qty/options
     * - has_variants
     * - variant_attributes[] (resolved names + values for picker UI)
     */
    private function attachVariantPricingMeta( $product ): void {
        if ( ! $product ) {
            return;
        }

        $fallback = ProductVariantService::productFallbackPrice( $product );
        $meta     = $this->getProductTabMeta( $product );

        if ( $product->relationLoaded( 'productVariant' ) ) {
            $product->productVariant->each( function ( $variant ) use ( $fallback, $product ) {
                $rate = (float) ( $variant->rate ?? 0 );
                $variant->setAttribute( 'price', $rate );
                $variant->setAttribute(
                    'effective_price',
                    ProductVariantService::resolveVariantUnitPrice( $variant, $product )
                );
                $variant->setAttribute( 'product_fallback_price', $fallback );
            } );
        }

        $variantsJson = is_array( $product->variants ) ? $product->variants : [];

        // Rebuild combination list from DB rows when JSON is empty but variants exist.
        if ( $variantsJson === [] && $product->relationLoaded( 'productVariant' ) && $product->productVariant->isNotEmpty() ) {
            $variantsJson = $product->productVariant->map( function ( $dbVariant ) use ( $fallback ) {
                $rate = (float) ( $dbVariant->rate ?? 0 );

                return [
                    'id'                     => (int) $dbVariant->id,
                    'variant_id'             => (int) $dbVariant->id,
                    'key'                    => null,
                    'label'                  => null,
                    'sku'                    => null,
                    'image'                  => null,
                    'qty'                    => max( 0, (int) ( $dbVariant->qty ?? 0 ) ),
                    'options'                => [],
                    'unit_id'                => $dbVariant->unit_id,
                    'size_id'                => $dbVariant->size_id,
                    'color_id'               => $dbVariant->color_id,
                    'rate'                   => $rate,
                    'price'                  => $rate,
                    'effective_price'        => $rate > 0 ? $rate : $fallback,
                    'product_fallback_price' => $fallback,
                ];
            } )->values()->all();
        }

        $product->variants = array_map( function ( $variant ) use ( $fallback, $product ) {
            $variant = (array) $variant;
            $rate    = ProductVariantService::resolveRateFromPayload( $variant );
            $matched = null;

            if ( isset( $variant['id'] ) || isset( $variant['variant_id'] ) ) {
                $variantId = (int) ( $variant['variant_id'] ?? $variant['id'] );
                if ( $variantId > 0 && $product->relationLoaded( 'productVariant' ) ) {
                    $matched = $product->productVariant->firstWhere( 'id', $variantId );
                }
            }

            if ( $rate <= 0 && $matched ) {
                $rate = (float) ( $matched->rate ?? 0 );
            }

            // Live stock from product_variants when available.
            if ( $matched ) {
                $variant['qty'] = max( 0, (int) ( $matched->qty ?? 0 ) );
            } else {
                $variant['qty'] = max( 0, (int) ( $variant['qty'] ?? 0 ) );
            }

            $variant['id']                     = (int) ( $variant['variant_id'] ?? $variant['id'] ?? 0 ) ?: null;
            $variant['variant_id']             = $variant['id'];
            $variant['rate']                   = $rate;
            $variant['price']                  = $rate;
            $variant['effective_price']        = $rate > 0 ? $rate : $fallback;
            $variant['product_fallback_price'] = $fallback;
            $variant['options']                = array_values( (array) ( $variant['options'] ?? [] ) );

            return $variant;
        }, $variantsJson );

        $hasVariants = (int) ( $meta['has_variants'] ?? ( $product->variants !== [] ? 1 : 0 ) );
        $product->setAttribute( 'has_variants', $hasVariants );
        $product->setAttribute(
            'variant_attributes',
            $this->resolveStorefrontVariantAttributes( $product, $meta['variant_attributes'] ?? [] )
        );

        // Physical/digital flags for PDP + cart (download secrets stay hidden).
        if ( method_exists( $product, 'attachStorefrontFulfillmentMeta' ) ) {
            $product->attachStorefrontFulfillmentMeta();
        } else {
            $product->makeHidden( ['request'] );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getProductTabMeta( $product ): array {
        $raw = $product->getAttributes()['request'] ?? null;
        if ( $raw === null || $raw === '' || $raw === 0 || $raw === '0' ) {
            return [];
        }

        if ( is_array( $raw ) ) {
            return $raw;
        }

        $decoded = json_decode( (string) $raw, true );

        return is_array( $decoded ) ? $decoded : [];
    }

    /**
     * Build picker-friendly attribute/value lists for the storefront.
     *
     * @param  array<int, mixed>  $configured
     * @return array<int, array<string, mixed>>
     */
    private function resolveStorefrontVariantAttributes( $product, array $configured ): array {
        $connection = method_exists( $product, 'getConnectionName' )
            ? ( $product->getConnectionName() ?: config( 'database.default' ) )
            : config( 'database.default' );

        // Prefer configured meta from the price tab; otherwise derive from variant options.
        if ( $configured === [] ) {
            $derived = [];
            foreach ( (array) $product->variants as $variant ) {
                foreach ( (array) ( ( $variant['options'] ?? [] ) ) as $option ) {
                    $option      = (array) $option;
                    $attributeId = (int) ( $option['attribute_id'] ?? 0 );
                    $valueId     = (int) ( $option['value_id'] ?? 0 );
                    if ( $attributeId <= 0 || $valueId <= 0 ) {
                        continue;
                    }
                    $derived[$attributeId]['attribute_id'] = $attributeId;
                    $derived[$attributeId]['attribute_name'] = $option['attribute_name'] ?? null;
                    $derived[$attributeId]['value_ids'][$valueId] = $valueId;
                    $derived[$attributeId]['values'][$valueId] = [
                        'value_id' => $valueId,
                        'value'    => $option['value'] ?? null,
                    ];
                }
            }

            return array_values( array_map( function ( $row, $index ) {
                return [
                    'attribute_id'   => (int) $row['attribute_id'],
                    'attribute_name' => $row['attribute_name'] ?? null,
                    'sort_order'     => $index,
                    'value_ids'      => array_values( $row['value_ids'] ?? [] ),
                    'values'         => array_values( $row['values'] ?? [] ),
                ];
            }, $derived, array_keys( $derived ) ) );
        }

        $attributeIds = [];
        $valueIds     = [];
        foreach ( $configured as $row ) {
            $row = (array) $row;
            $attributeIds[] = (int) ( $row['attribute_id'] ?? 0 );
            foreach ( (array) ( $row['value_ids'] ?? [] ) as $valueId ) {
                $valueIds[] = (int) $valueId;
            }
        }

        $attributeIds = array_values( array_filter( array_unique( $attributeIds ) ) );
        $valueIds     = array_values( array_filter( array_unique( $valueIds ) ) );

        $attributes = VariantAttribute::on( $connection )
            ->whereIn( 'id', $attributeIds )
            ->get( ['id', 'name', 'slug'] )
            ->keyBy( 'id' );

        $values = VariantAttributeValue::on( $connection )
            ->whereIn( 'id', $valueIds )
            ->get( ['id', 'variant_attribute_id', 'value', 'sort_order'] )
            ->groupBy( 'variant_attribute_id' );

        $resolved = [];
        foreach ( $configured as $index => $row ) {
            $row         = (array) $row;
            $attributeId = (int) ( $row['attribute_id'] ?? 0 );
            if ( $attributeId <= 0 ) {
                continue;
            }

            $selectedValueIds = array_values( array_filter( array_map( 'intval', (array) ( $row['value_ids'] ?? [] ) ) ) );
            $attributeValues  = collect( $values->get( $attributeId, [] ) )
                ->whereIn( 'id', $selectedValueIds )
                ->sortBy( 'sort_order' )
                ->values()
                ->map( function ( $value ) {
                    return [
                        'value_id' => (int) $value->id,
                        'value'    => $value->value,
                    ];
                } )
                ->all();

            $resolved[] = [
                'attribute_id'   => $attributeId,
                'attribute_name' => optional( $attributes->get( $attributeId ) )->name,
                'sort_order'     => (int) ( $row['sort_order'] ?? $index ),
                'value_ids'      => $selectedValueIds,
                'values'         => $attributeValues,
            ];
        }

        usort( $resolved, fn ( $a, $b ) => ( $a['sort_order'] ?? 0 ) <=> ( $b['sort_order'] ?? 0 ) );

        return $resolved;
    }

    public function categories()
    {
        $demo = app( TenantFrontendDemoDataService::class );
        if ( $demo->isActive() ) {
            return response()->json( $demo->categories()->values() );
        }

        $tenantId = (string) tenant()->id;

        if (tenant()->type == 'dropshipper') {
            $allProductDetails = ProductDetails::where('status', 1)->get();
            $categoryIds = collect();

            foreach ( $allProductDetails->groupBy( 'tenant_id' ) as $storedTenantId => $details ) {
                if ( ! $storedTenantId ) {
                    continue;
                }

                $connectionName = $this->configureMerchantConnection( (string) $storedTenantId );
                if ( ! $connectionName ) {
                    continue;
                }

                $productIds = $details->pluck( 'product_id' )->filter()->unique()->values();
                if ( $productIds->isEmpty() ) {
                    continue;
                }

                $ids = DB::connection( $connectionName )
                    ->table( 'products' )
                    ->whereIn( 'id', $productIds )
                    ->where( 'is_show_website', 1 )
                    ->pluck( 'market_place_category_id' );

                $categoryIds = $categoryIds->merge( $ids );
            }

            $uniqueCategoryIds = $categoryIds->filter()->unique()->values()->toArray();

            if ( !empty( $uniqueCategoryIds ) ) {
                $categoryData = DB::connection( 'mysql' )
                    ->table( 'm_p_categories' )
                    ->whereIn( 'id', $uniqueCategoryIds )
                    ->whereNull( 'deleted_at' )
                    ->get();

                $categories = $categoryData->map( function( $item ) {
                    $category = new MPCategory();
                    $category->setConnection('mysql');
                    $category->setRawAttributes( (array) $item );
                    $category->exists = true;
                    return $category;
                } );
            } else {
                $categories = collect();
            }
        } else {
            $categories = PublicApiCache::remember( 'tenant:' . $tenantId . ':categories', function () {
                return Category::where('status', 'active')->get();
            } );
        }

        return response()->json($categories);
    }
    public function colors()
    {
        $colors = Color::where('status', 'active')->get();

        return response()->json($colors);
    }
    public function size()
    {
        $sizes = Size::where('status', 'active')->get();

        return response()->json($sizes);
    }
    public function subcategories()
    {
        $demo = app( TenantFrontendDemoDataService::class );
        if ( $demo->isActive() ) {
            return response()->json( $demo->subcategories()->values() );
        }

        if (tenant()->type == 'dropshipper') {
            // Step 1: Get all ProductDetails from current tenant's database
            $allProductDetails = ProductDetails::where('status', 1)->get();

            // Step 2: Collect unique subcategory IDs from products
            $subcategoryIds = collect();

            foreach ( $allProductDetails as $productDetail ) {
                // Get tenant_id from ProductDetails record (this is the merchant tenant ID)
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

                // Get market_place_subcategory_id from the product using DB facade
                $subcategoryId = DB::connection( $connectionName )
                    ->table( 'products' )
                    ->where( 'id', $productDetail->product_id )
                    ->where( 'is_show_website', 1 )
                    ->value( 'market_place_subcategory_id' );

                if ( $subcategoryId ) {
                    $subcategoryIds->push( $subcategoryId );
                }
            }

            // Step 3: Get unique subcategories from m_p_sub_categories (mysql database)
            $uniqueSubcategoryIds = $subcategoryIds->filter()->unique()->values()->toArray();

            if ( !empty( $uniqueSubcategoryIds ) ) {
                // Query subcategories from mysql database using DB facade
                $subcategoryData = DB::connection( 'mysql' )
                    ->table( 'm_p_sub_categories' )
                    ->whereIn( 'id', $uniqueSubcategoryIds )
                    ->whereNull( 'deleted_at' )
                    ->get();

                // Convert to MPSubCategory model instances
                $subcategories = $subcategoryData->map( function( $item ) {
                    $subcategory = new MPSubCategory();
                    $subcategory->setConnection('mysql');
                    $subcategory->setRawAttributes( (array) $item );
                    $subcategory->exists = true;
                    return $subcategory;
                } );
            } else {
                $subcategories = collect();
            }
        } else {
            $subcategories = Subcategory::all();
        }

        return response()->json($subcategories);
    }
    public function brands()
    {
        $demo = app( TenantFrontendDemoDataService::class );
        if ( $demo->isActive() ) {
            return response()->json( $demo->brands()->values() );
        }

        if (tenant()->type == 'dropshipper') {
            // Step 1: Get all ProductDetails from current tenant's database
            $allProductDetails = ProductDetails::where('status', 1)->get();

            // Step 2: Collect unique brand IDs from products
            $brandIds = collect();

            foreach ( $allProductDetails as $productDetail ) {
                // Get tenant_id from ProductDetails record (this is the merchant tenant ID)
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

                // Get market_place_brand_id from the product using DB facade
                $brandId = DB::connection( $connectionName )
                    ->table( 'products' )
                    ->where( 'id', $productDetail->product_id )
                    ->where( 'is_show_website', 1 )
                    ->value( 'market_place_brand_id' );

                if ( $brandId ) {
                    $brandIds->push( $brandId );
                }
            }

            // Step 3: Get unique brands from m_p_brands (mysql database)
            $uniqueBrandIds = $brandIds->filter()->unique()->values()->toArray();

            if ( !empty( $uniqueBrandIds ) ) {
                // Query brands from mysql database using DB facade
                $brandData = DB::connection( 'mysql' )
                    ->table( 'm_p_brands' )
                    ->whereIn( 'id', $uniqueBrandIds )
                    ->whereNull( 'deleted_at' )
                    ->get();

                // Convert to MPBrand model instances
                $brands = $brandData->map( function( $item ) {
                    $brand = new MPBrand();
                    $brand->setConnection('mysql');
                    $brand->setRawAttributes( (array) $item );
                    $brand->exists = true;
                    return $brand;
                } );
            } else {
                $brands = collect();
            }
        } else {
            $brands = Brand::all();
        }

        return response()->json($brands);
    }

    private function resolveCmsCategory( ?CmsSetting $cms, string $field ) {
        if ( ! $cms || ! $cms->{$field} ) {
            return null;
        }

        if ( tenant()->type === 'dropshipper' ) {
            return MPCategory::on( 'mysql' )->find( $cms->{$field} );
        }

        return Category::find( $cms->{$field} );
    }

    private function resolveCmsSubcategory( ?CmsSetting $cms, string $field ) {
        if ( ! $cms || ! $cms->{$field} ) {
            return null;
        }

        if ( tenant()->type === 'dropshipper' ) {
            return MPSubCategory::on( 'mysql' )->find( $cms->{$field} );
        }

        return Subcategory::find( $cms->{$field} );
    }

    public function cmsFront()
    {
        $tenantId = (string) tenant()->id;
        $payload = PublicApiCache::remember( 'tenant:' . $tenantId . ':cms', function () {
            $cms = CmsSetting::query()->first( [
                'id',
                'is_demo_active',
                'app_name',
                'color_primary',
                'logo',
                'theme',
                'fav_icon',
                'contact_email',
                'auth_page_image',
                'is_stock_show',
                'show_whats_app_website',
                'scripts_google_analytics',
                'scripts_google_adsense',
                'scripts_google_recaptcha',
                'scripts_facebook_pixel',
                'scripts_facebook_messenger',
                'scripts_whatsapp_chat',
                'scripts_google_tag_manager',
                'scripts_google_tag_manager_body',
                'header_footer', // used below; hidden from JSON via CmsSetting::$hidden
            ] );
            $package_info = UserSubscription::on('mysql')->where('tenant_id', tenant()->id)->first();
            $headerFooter = \App\Support\HeaderFooterConfig::forFrontend( $cms?->header_footer );

            return [
                'cms' => $cms,
                'active_header' => $headerFooter['active_header'],
                'active_footer' => $headerFooter['active_footer'],
                'header' => $headerFooter['header'],
                'footer' => $headerFooter['footer'],
                'website_visits' => $package_info?->website_visits,
                'already_visits' => $package_info?->already_visits,
                'has_website' => \App\Services\AddonActivationService::tenantHasFlagAccess(
                    (string) tenant()->id,
                    'has_website',
                    $package_info?->has_website,
                ) ? 'yes' : 'no',
                'has_custom_domain' => \App\Services\AddonActivationService::tenantHasFlagAccess(
                    (string) tenant()->id,
                    'has_custom_domain',
                    $package_info?->has_custom_domain,
                ) ? 'yes' : 'no',
                'tenant_type' => tenant()->type,
            ];
        } );

        return response()->json( $payload );
    }

    /**
     * Public storefront: which product-checkout gateways are usable (no secrets).
     * GET /api/tenant-frontend/payment-gateways
     *
     * usable = enabled + credentials configured + payment addon grants that provider.
     */
    public function paymentGateways()
    {
        $tenantId = function_exists( 'tenant' ) && tenant() ? (string) tenant()->id : '';

        $gateways = collect( \App\Services\TenantPaymentGatewayService::publicStatusAll() )
            ->map( function ( array $row ) use ( $tenantId ) {
                $gateway = (string) ( $row['gateway'] ?? '' );
                $enabled = (bool) ( $row['enabled'] ?? false );
                $configured = (bool) ( $row['configured'] ?? false );
                $addonOk = $tenantId !== ''
                    && \App\Services\AddonActivationService::tenantHasPaymentProvider( $tenantId, $gateway );
                $usable = $enabled && $configured && $addonOk;

                return [
                    'gateway'    => $gateway,
                    'enabled'    => $enabled,
                    'configured' => $configured,
                    'addon'      => $addonOk,
                    'usable'     => $usable,
                ];
            } )
            ->values()
            ->all();

        return response()->json( [
            'status' => 200,
            'data'   => $gateways,
        ] );
    }

    public function productsFilter( Request $request, $sub_category_id ) {
        $products = collect();

        if ( $sub_category_id == null ) {
            return response()->json( $products );
        }

        $filterId = (int) $sub_category_id;

        if ( tenant()->type == 'dropshipper' ) {
            $allProductDetails = ProductDetails::where( 'status', 1 )->get();

            foreach ( $allProductDetails as $productDetail ) {
                $storedTenantId = $productDetail->tenant_id;

                if ( ! $storedTenantId || ! $productDetail->product_id ) {
                    continue;
                }

                $tenant = Tenant::on( 'mysql' )->find( $storedTenantId );
                if ( ! $tenant ) {
                    continue;
                }

                $connectionName = 'tenant_' . $tenant->id;
                $databaseName   = config( 'tenancy.database.prefix', '' ) . $tenant->id;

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

                $productQuery = $this->applyWebsiteVisibleProductFilter(
                    Product::on( $connectionName )
                        ->with( 'category', 'subcategory', 'brand', 'productImage', 'productdetails', 'vendor' )
                );

                $productQuery->where( function ( $q ) use ( $filterId ) {
                    $q->where( 'market_place_subcategory_id', $filterId )
                        ->orWhere( 'market_place_category_id', $filterId );
                } );

                try {
                    $product = $productQuery->find( $productDetail->product_id );
                } catch ( \Exception $e ) {
                    continue;
                }

                if ( $product ) {
                    $this->attachDropshipperProductMeta( $product, $productDetail );
                    $products->push( $product );
                }
            }
        } else {
            $query = $this->applyWebsiteVisibleProductFilter(
                Product::where( 'subcategory_id', $filterId )
                    ->with( 'category', 'subcategory', 'brand', 'productImage', 'productdetails' )
            );
            $query = $this->applyStorefrontCatalogFilter( $query );

            $listLimit = $this->requestListLimit( $request );
            if ( $listLimit !== null ) {
                $products = $this->applyListLimitToQuery( $query, $request )->get();
            } else {
                $products = $query->get();
            }

            if ( $products->isEmpty() ) {
                $subcategory = Subcategory::find( $filterId );

                if ( $subcategory ) {
                    $categoryQuery = $this->applyWebsiteVisibleProductFilter(
                        Product::where( 'category_id', $subcategory->category_id )
                            ->with( 'category', 'subcategory', 'brand', 'productImage', 'productdetails' )
                    );
                    $categoryQuery = $this->applyStorefrontCatalogFilter( $categoryQuery );

                    if ( $listLimit !== null ) {
                        $products = $this->applyListLimitToQuery( $categoryQuery, $request )->get();
                    } else {
                        $products = $categoryQuery->limit( 8 )->get();
                    }
                }
            }
        }

        $products = $this->dedupeProductsByImage( $products );

        $listLimit = $this->requestListLimit( $request );
        if ( tenant()->type == 'dropshipper' && $listLimit !== null ) {
            $products = $products->take( $listLimit )->values();
        }

        if ( $request->filled( 'page' ) || $request->filled( 'per_page' ) ) {
            return response()->json( $this->paginateProductCollection( $request, $products ) );
        }

        return $this->jsonProducts( $products );
    }

    public function searchItem( Request $request, $search, $category_id = null ) {
        // category_id from route (search/item/term/2) or query string (?category_id=2)
        $category_id = $category_id ?? $request->query( 'category_id' );

        $query = $this->applyWebsiteVisibleProductFilter(
            Product::where( 'name', 'like', '%' . $search . '%' )
                ->with( 'category', 'subcategory', 'brand', 'productImage', 'productdetails' )
        );

        if ( $category_id !== null && $category_id !== '' && (int) $category_id > 0 ) {
            $query->where( 'category_id', (int) $category_id );
        }

        $listLimit = $this->requestListLimit( $request );
        if ( $listLimit !== null ) {
            return $this->jsonProducts( $this->applyListLimitToQuery( $query, $request )->get() );
        }

        $products = $query->get();
        if ( $request->filled( 'page' ) || $request->filled( 'per_page' ) ) {
            return response()->json( $this->paginateProductCollection( $request, $products ) );
        }

        return $this->jsonProducts( $products );
    }

    public function orders() {
        $orders = $this->customerOrders();

        $reviewedProductIds = ProductRating::where( 'user_id', auth()->id() )->pluck( 'product_id' );
        $eligibleStatuses   = \App\Http\Requests\TenantProductReviewRequest::PURCHASE_STATUSES;

        $orders = $orders->map( function ( $order ) use ( $reviewedProductIds, $eligibleStatuses ) {
            $order->variants = Order::normalizeVariants( $order->variants );

            $order->can_review = in_array( $order->status, $eligibleStatuses, true )
                && !$reviewedProductIds->contains( $order->product_id )
                && !$order->productrating;

            if ( $order->productrating ) {
                $order->review_status = $order->productrating->is_visible ? 'approved' : 'pending';
            }

            return $order;
        } );

        $all_order = $orders->count();
        $pending_order = $orders->filter( function ( $order ) {
            return in_array( $order->status, [
                'pending',
                \App\Enums\Status::WaitingForDropshipperApproval->value,
            ], true );
        } )->count();
        $processing_order = $orders->where('status', 'processing')->count();
        $completed_order = $orders->where('status', 'completed')->count();
        $cancelled_order = $orders->where('status', 'cancelled')->count();
        return response()->json([
            'orders' => $orders->values(),
            'all_order' => $all_order,
            'pending_order' => $pending_order,
            'processing_order' => $processing_order,
            'completed_order' => $completed_order,
            'cancelled_order' => $cancelled_order
        ]);
    }

    /**
     * Merchant storefront orders live in the current tenant database.
     * Dropshipper storefront orders are written into each merchant database.
     */
    private function customerOrders() {
        $userId = auth()->id();
        $storefrontTenantId = tenant()->id;

        if ( ( tenant()->type ?? null ) !== 'dropshipper' ) {
            return Order::where( 'user_id', $userId )
                ->where( 'tenant_id', $storefrontTenantId )
                ->with( 'product:id,name,slug,image', 'productrating' )
                ->latest()
                ->get();
        }

        $orders = collect();
        $merchantIds = ProductDetails::query()
            ->pluck( 'tenant_id' )
            ->filter()
            ->unique()
            ->values();

        foreach ( $merchantIds as $merchantId ) {
            $connectionName = $this->configureMerchantConnection( (string) $merchantId );
            if ( ! $connectionName ) {
                continue;
            }

            try {
                $rows = Order::on( $connectionName )
                    ->where( 'user_id', $userId )
                    ->where( function ( $query ) use ( $storefrontTenantId ) {
                        $query->where( 'tenant_id', $storefrontTenantId )
                            ->orWhereNull( 'tenant_id' );
                    } )
                    ->with( 'productrating' )
                    ->get();

                $products = Product::on( $connectionName )
                    ->whereIn( 'id', $rows->pluck( 'product_id' )->filter()->unique()->values() )
                    ->get( ['id', 'name', 'slug', 'image'] )
                    ->keyBy( 'id' );
            } catch ( \Throwable $e ) {
                \Log::warning( 'dropshipper.customer_orders_query_failed', [
                    'merchant_tenant_id' => (string) $merchantId,
                    'message'            => $e->getMessage(),
                ] );
                continue;
            }

            foreach ( $rows as $order ) {
                $order->setRelation( 'product', $products->get( $order->product_id ) );
                $order->merchant_tenant_id = (string) $merchantId;
                $orders->push( $order );
            }
        }

        return $orders->sortByDesc( 'created_at' )->values();
    }

    public function contact(Request $request) {
        $contact = new TenantContactFormData();
        $contact->name = $request->name;
        $contact->email = $request->email;
        $contact->subject = $request->subject;
        $contact->message = $request->message;
        $contact->save();
        return response()->json($contact);
    }
    public function newsFront()
    {
        $news = News::with('nCategory')->get();
        return response()->json([
            'status' => 200,
            'news' => $news,
        ]);
    }
    public function newsDetail($slug)
    {
        $news = News::with('nCategory')->where('slug', $slug)->first();
        return response()->json([
            'status' => 200,
            'news' => $news,
        ]);
    }
    public function newsCategory()
    {
        $categories = NCategory::all();
        return response()->json([
            'status' => 200,
            'categories' => $categories,
        ]);
    }

    private function configureMerchantConnection( string $tenantId ): ?string
    {
        $tenant = Tenant::on( 'mysql' )->find( $tenantId );
        if ( ! $tenant ) {
            return null;
        }

        $connectionName = 'tenant_' . $tenant->id;
        $databaseName   = config( 'tenancy.database.prefix', '' ) . $tenant->id;

        config( [
            'database.connections.' . $connectionName => [
                'driver'    => 'mysql',
                'host'      => config( 'database.connections.mysql.host' ),
                'port'      => config( 'database.connections.mysql.port' ),
                'database'  => $databaseName,
                'username'  => config( 'database.connections.mysql.username' ),
                'password'  => config( 'database.connections.mysql.password' ),
                'charset'   => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'strict'    => false,
            ],
        ] );

        DB::purge( $connectionName );

        return $connectionName;
    }
}

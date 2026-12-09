<?php

namespace App\Http\Controllers\API\Vendor;

use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Warehouse;
use App\Rules\BrandRule;
use App\Rules\CategoryRule;
use App\Rules\SubCategorydRule;
use App\Service\Vendor\ProductVariantService;
use App\Services\ProductPreOrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductTabController extends Controller
{
    /**
     * POST /tenant-product/info
     * Create product shell (info tab only).
     */
    public function storeInfo( Request $request )
    {
        $validator = Validator::make( $request->all(), [
            'name'                 => 'required|string|max:255',
            'brand_id'             => ['required', 'integer', 'min:1', new BrandRule],
            'category_id'          => ['required', 'integer', 'min:1', new CategoryRule],
            'subcategory_id'       => ['nullable', new SubCategorydRule],
            'sku'                  => 'nullable|string|max:255|unique:products,sku',
            'short_description'    => 'nullable|string',
            'long_description'     => 'nullable|string',
            'specification'        => 'required|array|min:1',
            'specification.*'      => 'required|string',
            'specification_ans'    => 'required|array|min:1',
            'specification_ans.*'  => 'required|string',
            'meta_title'           => 'nullable|string|max:255',
            'meta_description'     => 'nullable|string',
            'meta_keyword'         => 'nullable|array',
            'is_physical_product'  => ['nullable', Rule::in( ['0', '1', 0, 1, true, false] )],
            'warehouse_id'         => ['nullable', 'integer', 'min:1'],
            'image'                => ['nullable'],
            'images'               => ['nullable', 'array', 'max:8'],
            'images.*'             => ['nullable'],
        ], [
            'specification.required'     => 'At least one specification is required.',
            'specification_ans.required' => 'Specification answers are required.',
        ] );

        if ( $validator->fails() ) {
            return $this->validationError( $validator );
        }

        if ( $imageError = $this->validateProductImageInputs( $request ) ) {
            return $imageError;
        }

        if ( count( (array) $request->input( 'specification', [] ) ) !== count( (array) $request->input( 'specification_ans', [] ) ) ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Please check the required fields.',
                'errors'  => [
                    'specification_ans' => ['Specification answers must match specification questions.'],
                ],
            ], 400 );
        }

        $isPhysical  = $this->isPhysicalProductRequest( $request );
        $warehouseId = null;

        if ( $isPhysical ) {
            $warehouseId = $this->resolveWarehouseId( $request->input( 'warehouse_id' ) );
            if ( ! $warehouseId ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'Please create a warehouse before adding products.',
                    'errors'  => [
                        'warehouse_id' => ['Warehouse is required for physical products.'],
                    ],
                ], 400 );
            }
        }

        $product                      = new Product();
        $product->name                = $request->name;
        $product->slug                = slugCreate( Product::class, $request->name );
        $product->brand_id            = $request->brand_id;
        $product->category_id         = $request->category_id;
        $product->subcategory_id      = $request->subcategory_id;
        $product->sku                 = $request->filled( 'sku' ) ? $request->sku : $this->generateSku();
        $product->short_description   = $request->short_description;
        $product->long_description    = $request->long_description;
        $product->meta_title          = $request->meta_title;
        $product->meta_description    = $request->meta_description;
        $product->meta_keyword        = $request->meta_keyword;
        $product->user_id             = Auth::id();
        $product->vendor_id           = vendorId();
        $product->warehouse_id        = $warehouseId;
        $product->supplier_id         = $request->input( 'supplier_id' ) ?: null;
        $product->status              = Status::Active->value;
        $product->selling_price       = 0;
        $product->original_price      = 0;
        $product->qty                 = '0';
        $product->alert_qty           = 0;
        $product->is_show_website     = 1;
        $product->is_stock_show       = 1;
        $product->is_affiliate        = 0;
        $product->is_feature          = 0;
        $product->pre_order           = '0';
        $product->uniqid              = uniqid();
        $product->specifications      = $this->mapSpecifications(
            $request->input( 'specification', [] ),
            $request->input( 'specification_ans', [] )
        );

        $mainImage = $this->resolveProductImageValue( $request, 'image' );
        if ( $mainImage ) {
            $product->image = $mainImage;
        }

        // Persist physical/digital flag early so later tabs stay consistent.
        $meta = $this->getTabMeta( $product );
        $meta['shipping'] = array_merge( [
            'is_physical_product' => $isPhysical ? 1 : 0,
            'package_type_id'     => null,
            'length'              => null,
            'width'               => null,
            'height'              => null,
            'dimension_unit'      => 'in',
            'weight'              => null,
            'weight_unit'         => 'lb',
        ], is_array( $meta['shipping'] ?? null ) ? $meta['shipping'] : [] );
        $meta['shipping']['is_physical_product'] = $isPhysical ? 1 : 0;
        $this->putTabMeta( $product, $meta );

        $product->save();

        $this->storeProductGalleryImages( $product, $request );

        return response()->json( [
            'status'     => 200,
            'message'    => 'Product created',
            'product_id' => $product->id,
        ] );
    }

    /**
     * POST /tenant-product/info/{id}
     */
    public function updateInfo( Request $request, $id )
    {
        $product = $this->findOwnedProduct( $id );
        if ( ! $product ) {
            return $this->notFound();
        }

        $validator = Validator::make( $request->all(), [
            'name'                 => 'required|string|max:255',
            'brand_id'             => ['required', 'integer', 'min:1', new BrandRule],
            'category_id'          => ['required', 'integer', 'min:1', new CategoryRule],
            'subcategory_id'       => ['nullable', new SubCategorydRule],
            'sku'                  => 'nullable|string|max:255|unique:products,sku,' . $id,
            'short_description'    => 'nullable|string',
            'long_description'     => 'nullable|string',
            'specification'        => 'required|array|min:1',
            'specification.*'      => 'required|string',
            'specification_ans'    => 'required|array|min:1',
            'specification_ans.*'  => 'required|string',
            'meta_title'           => 'nullable|string|max:255',
            'meta_description'     => 'nullable|string',
            'meta_keyword'         => 'nullable|array',
            'image'                => ['nullable'],
            'images'               => ['nullable', 'array', 'max:8'],
            'images.*'             => ['nullable'],
        ] );

        if ( $validator->fails() ) {
            return $this->validationError( $validator );
        }

        if ( $imageError = $this->validateProductImageInputs( $request ) ) {
            return $imageError;
        }

        $product->name             = $request->name;
        $product->slug             = slugUpdate( Product::class, $request->name, $id );
        $product->brand_id         = $request->brand_id;
        $product->category_id      = $request->category_id;
        $product->subcategory_id   = $request->subcategory_id;
        if ( $request->filled( 'sku' ) ) {
            $product->sku = $request->sku;
        }
        $product->short_description = $request->short_description;
        $product->long_description  = $request->long_description;
        $product->meta_title        = $request->meta_title;
        $product->meta_description  = $request->meta_description;
        $product->meta_keyword      = $request->meta_keyword;
        $product->specifications    = $this->mapSpecifications(
            $request->input( 'specification', [] ),
            $request->input( 'specification_ans', [] )
        );

        $mainImage = $this->resolveProductImageValue( $request, 'image' );
        if ( $mainImage ) {
            $product->image = $mainImage;
        }

        $product->save();

        $this->storeProductGalleryImages( $product, $request );

        return response()->json( [
            'status'     => 200,
            'message'    => 'Product info updated',
            'product_id' => $product->id,
        ] );
    }

    /**
     * POST /tenant-product/price/{id}
     */
    public function updatePrice( Request $request, $id )
    {
        $product = $this->findOwnedProduct( $id );
        if ( ! $product ) {
            return $this->notFound();
        }

        // Multipart forms send numbers as strings — coerce before validation/save.
        $variants = ProductVariantService::normalizeVariantPriceFields(
            $this->decodeArrayInput( $request->input( 'variants', [] ) )
        );

        $request->merge( [
            'original_price'     => ProductVariantService::toDecimal( $request->input( 'original_price' ) ),
            'selling_price'      => ProductVariantService::toDecimal( $request->input( 'selling_price' ) ),
            'discount_price'     => ProductVariantService::toDecimal( $request->input( 'discount_price' ) ),
            'alert_qty'          => ProductVariantService::toDecimal( $request->input( 'alert_qty' ) ),
            'variants'           => $variants,
            'variant_attributes' => $this->decodeArrayInput( $request->input( 'variant_attributes', [] ) ),
        ] );

        $hasVariants = in_array( (string) $request->input( 'has_variants', '0' ), ['1', 'true'], true );

        $validator = Validator::make( $request->all(), [
            'original_price'                          => ['required', 'numeric', 'min:0'],
            'selling_price'                           => ['required', 'numeric', 'min:0'],
            'discount_price'                          => ['nullable', 'numeric', 'min:0'],
            'alert_qty'                               => ['required', 'numeric', 'min:0'],
            'has_variants'                            => ['required', Rule::in( ['0', '1', 0, 1, true, false, 'true', 'false'] )],
            'variant_attributes'                      => ['nullable', 'array'],
            'variant_attributes.*.attribute_id'       => ['required_with:variant_attributes'],
            'variant_attributes.*.value_ids'          => ['required_with:variant_attributes', 'array', 'min:1'],
            'variant_attributes.*.sort_order'         => ['nullable', 'integer', 'min:0'],
            'variants'                                => [$hasVariants ? 'required' : 'nullable', 'array', $hasVariants ? 'min:1' : 'nullable'],
            'variants.*.id'                           => ['nullable'],
            'variants.*.variant_id'                   => ['nullable'],
            'variants.*.key'                          => ['nullable', 'string', 'max:255'],
            'variants.*.label'                        => ['nullable', 'string', 'max:255'],
            'variants.*.sku'                          => ['nullable', 'string', 'max:255'],
            'variants.*.image'                        => ['nullable', 'string', 'max:1000'],
            'variants.*.qty'                          => ['nullable', 'numeric', 'min:0'],
            'variants.*.price'                        => ['nullable', 'numeric', 'min:0'],
            'variants.*.rate'                         => ['nullable', 'numeric', 'min:0'],
            'variants.*.sort_order'                   => ['nullable', 'integer', 'min:0'],
            'variants.*.options'                      => ['nullable'],
        ] );

        if ( $validator->fails() ) {
            return $this->validationError( $validator );
        }

        $product->original_price = ProductVariantService::toDecimal( $request->input( 'original_price' ) ) ?? 0;
        $product->selling_price  = ProductVariantService::toDecimal( $request->input( 'selling_price' ) ) ?? 0;
        $product->discount_price = ProductVariantService::toDecimal( $request->input( 'discount_price' ) );
        $product->alert_qty      = ProductVariantService::toDecimal( $request->input( 'alert_qty' ) ) ?? 0;
        $product->discount_percentage = $product->discount_price !== null
            ? percentage( $product->selling_price, $product->discount_price )
            : null;

        // Capture before overwrite — form payloads often omit id/variant_id.
        $previousVariants = is_array( $product->variants ) ? $product->variants : [];

        $meta = $this->getTabMeta( $product );
        $meta['has_variants'] = $hasVariants ? 1 : 0;
        $meta['variant_attributes'] = $hasVariants
            ? array_values( (array) $request->input( 'variant_attributes', [] ) )
            : [];

        $variants = [];
        if ( $hasVariants ) {
            $variants = $this->normalizeVariantsPayload( (array) $request->input( 'variants', [] ) );
            $variants = ProductVariantService::rehydrateVariantIds( $variants, $previousVariants );
            $previousQtyById = collect( $previousVariants )->mapWithKeys( function ( $variant ) {
                $variant = (array) $variant;
                $id = (string) ( $variant['variant_id'] ?? $variant['id'] ?? '' );
                return $id !== '' ? [$id => max( 0, (int) ( $variant['qty'] ?? 0 ) )] : [];
            } );

            $variants = collect( $variants )->map( function ( $variant ) use ( $previousQtyById ) {
                $variant = (array) $variant;
                $id = (string) ( $variant['variant_id'] ?? $variant['id'] ?? '' );
                if ( ! array_key_exists( 'qty', $variant ) && $id !== '' && $previousQtyById->has( $id ) ) {
                    $variant['qty'] = $previousQtyById->get( $id );
                }
                $variant['qty'] = max( 0, (int) ( $variant['qty'] ?? 0 ) );
                return $variant;
            } )->values()->all();

            if ( $variants === [] ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'Please check the required fields.',
                    'errors'  => ['variants' => ['At least one variant combination is required.']],
                ], 400 );
            }

            $product->variants = $variants;
        } else {
            $product->variants = [];
        }

        $this->putTabMeta( $product, $meta );
        $product->save();

        if ( $hasVariants ) {
            // Product edit should not mutate inventory. Keep existing DB stock and
            // only sync variant structure / metadata from the price tab payload.
            $product->variants = $variants;
            ProductVariantService::syncFromProductVariantsJson( $product, null, true );
            $product->refresh();
        } else {
            // Turned off variants: clear JSON already saved; also delete product_variants rows.
            ProductVariantService::clearProductVariants( $product );
            $product->refresh();
        }

        return response()->json( [
            'status'          => 200,
            'message'         => 'Price updated',
            'product_id'      => $product->id,
            'selling_price'   => (float) $product->selling_price,
            'original_price'  => (float) $product->original_price,
            'discount_price'  => $product->discount_price !== null ? (float) $product->discount_price : null,
            'variants'        => $product->variants,
            'has_variants'    => $hasVariants,
        ] );
    }

    /**
     * POST /tenant-product/shipping/{id}
     * Persists into existing `request` JSON meta (no new product columns).
     */
    public function updateShipping( Request $request, $id )
    {
        $product = $this->findOwnedProduct( $id );
        if ( ! $product ) {
            return $this->notFound();
        }

        $isPhysical  = in_array( (string) $request->input( 'is_physical_product', '0' ), ['1', 'true'], true );
        $digitalType = $request->input( 'digital_delivery_type' );

        $validator = Validator::make( $request->all(), [
            'is_physical_product'   => ['required', Rule::in( ['0', '1', 0, 1, true, false] )],
            'package_type_id'       => [$isPhysical ? 'required' : 'nullable'],
            'length'                => [$isPhysical ? 'required' : 'nullable', 'numeric', 'min:0'],
            'width'                 => [$isPhysical ? 'required' : 'nullable', 'numeric', 'min:0'],
            'height'                => [$isPhysical ? 'required' : 'nullable', 'numeric', 'min:0'],
            'dimension_unit'        => [$isPhysical ? 'required' : 'nullable', Rule::in( ['in', 'cm', 'mm', 'm', 'ft'] )],
            'weight'                => [$isPhysical ? 'required' : 'nullable', 'numeric', 'min:0'],
            'weight_unit'           => [$isPhysical ? 'required' : 'nullable', Rule::in( ['lb', 'kg', 'g', 'oz'] )],
            'digital_delivery_type' => [$isPhysical ? 'nullable' : 'required', Rule::in( ['link', 'file'] )],
            'digital_link'          => [
                Rule::requiredIf( fn () => ! $isPhysical && (string) $digitalType === 'link' ),
                'nullable',
                'url',
                'max:2048',
            ],
            'digital_file'          => [
                Rule::requiredIf( fn () => ! $isPhysical && (string) $digitalType === 'file' ),
                'nullable',
                'string',
                'max:2048',
            ],
        ] );

        if ( $validator->fails() ) {
            return $this->validationError( $validator );
        }

        $shipping = $isPhysical
            ? [
                'is_physical_product' => 1,
                'package_type_id'     => $request->input( 'package_type_id' ),
                'length'              => (float) $request->input( 'length' ),
                'width'               => (float) $request->input( 'width' ),
                'height'              => (float) $request->input( 'height' ),
                'dimension_unit'      => $request->input( 'dimension_unit', 'in' ),
                'weight'              => (float) $request->input( 'weight' ),
                'weight_unit'         => $request->input( 'weight_unit', 'lb' ),
            ]
            : [
                'is_physical_product' => 0,
                'package_type_id'     => null,
                'length'              => null,
                'width'               => null,
                'height'              => null,
                'dimension_unit'      => 'in',
                'weight'              => null,
                'weight_unit'         => 'lb',
            ];

        // Digital products do not use inventory warehouses.
        if ( ! $isPhysical ) {
            $product->warehouse_id = null;
        } elseif ( ! $product->warehouse_id ) {
            $warehouseId = $this->resolveWarehouseId( $request->input( 'warehouse_id' ) );
            if ( ! $warehouseId ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'Please create a warehouse before saving a physical product.',
                    'errors'  => [
                        'warehouse_id' => ['Warehouse is required for physical products.'],
                    ],
                ], 400 );
            }
            $product->warehouse_id = $warehouseId;
        }

        $meta = $this->getTabMeta( $product );
        $meta['shipping'] = $shipping;

        if ( $isPhysical ) {
            $meta['digital'] = [
                'delivery_type' => null,
                'link'          => null,
                'file'          => null,
            ];
        } else {
            $type = (string) $digitalType;
            $meta['digital'] = [
                'delivery_type' => in_array( $type, ['link', 'file'], true ) ? $type : null,
                'link'          => $type === 'link' ? (string) $request->input( 'digital_link', '' ) : null,
                'file'          => $type === 'file' ? (string) $request->input( 'digital_file', '' ) : null,
            ];
        }

        $this->putTabMeta( $product, $meta );
        $product->save();

        return response()->json( [
            'status'     => 200,
            'message'    => 'Shipping updated',
            'product_id' => $product->id,
        ] );
    }

    /**
     * POST /tenant-product/affiliate/{id}
     */
    public function updateAffiliate( Request $request, $id )
    {
        $product = $this->findOwnedProduct( $id );
        if ( ! $product ) {
            return $this->notFound();
        }

        $isAffiliate = in_array( (string) $request->input( 'is_affiliate', '0' ), ['1', 'true'], true );

        $rules = [
            'is_affiliate'         => ['required', Rule::in( ['0', '1', 0, 1, true, false] )],
            'dropshipper_message'  => ['nullable', 'string'],
        ];

        if ( $isAffiliate ) {
            $rules = array_merge( $rules, [
                'selling_type'                           => ['required', Rule::in( ['single', 'bulk', 'both'] )],
                'is_connect_bulk_single'                 => ['nullable', Rule::in( ['0', '1', 0, 1] )],
                'advance_payment'                        => ['nullable', 'numeric', 'min:0'],
                'single_advance_payment_type'            => ['nullable', Rule::in( ['flat', 'percent'] )],
                'discount_rate'                          => ['nullable', 'numeric', 'min:0'],
                'discount_type'                          => ['nullable', Rule::in( ['flat', 'percent'] )],
                'selling_details'                        => ['required_if:selling_type,bulk,both', 'array'],
                'selling_details.*.min_bulk_qty'         => ['required_with:selling_details', 'integer', 'min:0'],
                'selling_details.*.min_bulk_price'       => ['required_with:selling_details', 'numeric', 'min:0'],
                'selling_details.*.bulk_commission'      => ['nullable', 'numeric', 'min:0'],
                'selling_details.*.bulk_commission_type' => ['nullable', Rule::in( ['flat', 'percent'] )],
                'selling_details.*.advance_payment'      => ['nullable', 'numeric', 'min:0'],
                'selling_details.*.advance_payment_type' => ['nullable', Rule::in( ['flat', 'percent'] )],
                'market_place_brand_id'                  => ['nullable'],
                'market_place_category_id'               => ['nullable'],
                'market_place_subcategory_id'            => ['nullable'],
            ] );
        }

        $validator = Validator::make( $request->all(), $rules );

        if ( $validator->fails() ) {
            return $this->validationError( $validator );
        }

        $product->is_affiliate = $isAffiliate ? 1 : 0;
        $product->dropshipper_message = $request->input( 'dropshipper_message' );

        if ( $isAffiliate ) {
            $product->selling_type                = $request->input( 'selling_type' );
            $product->is_connect_bulk_single      = $request->input( 'is_connect_bulk_single', 0 );
            $product->advance_payment             = $request->input( 'advance_payment' );
            $product->single_advance_payment_type = $request->input( 'single_advance_payment_type' );
            $product->discount_rate               = $request->input( 'discount_rate' );
            $product->discount_type               = $request->input( 'discount_type' );
            $product->selling_details             = $request->input( 'selling_details' );
            $product->market_place_brand_id       = $request->input( 'market_place_brand_id' );
            $product->market_place_category_id    = $request->input( 'market_place_category_id' );
            $product->market_place_subcategory_id = $request->input( 'market_place_subcategory_id' );
            $product->status                      = Status::Pending->value;
        } else {
            $product->status = Status::Active->value;
        }

        $product->save();

        return response()->json( [
            'status'     => 200,
            'message'    => 'Affiliate updated',
            'product_id' => $product->id,
        ] );
    }

    /**
     * POST /tenant-product/options/{id}
     */
    public function updateOptions( Request $request, $id )
    {
        $product = $this->findOwnedProduct( $id );
        if ( ! $product ) {
            return $this->notFound();
        }

        $validator = Validator::make( $request->all(), [
            'is_feature'                 => ['nullable', Rule::in( ['0', '1', 0, 1] )],
            'is_show_website'            => ['nullable', Rule::in( ['0', '1', 0, 1] )],
            'is_stock_show'              => ['nullable', Rule::in( ['0', '1', 0, 1] )],
            'pre_order'                  => ['nullable', Rule::in( ['0', '1', 0, 1] )],
            'expected_delivery_date'     => ['nullable', 'date'],
            'pre_order_quantity_limit'   => ['nullable', 'integer', 'min:1'],
            'pre_order_advance_amount'   => ['nullable', 'numeric', 'min:0'],
            'pre_order_payment_options'  => ['nullable', Rule::in( ['advance', 'full', 'both'] )],
            'pre_order_status'           => ['nullable', Rule::in( ['active', 'closed'] )],
        ] );

        if ( $validator->fails() ) {
            return $this->validationError( $validator );
        }

        if ( $request->exists( 'is_feature' ) ) {
            $product->is_feature = $request->input( 'is_feature' );
        }
        if ( $request->exists( 'is_show_website' ) ) {
            $product->is_show_website = $request->input( 'is_show_website' );
        }
        if ( $request->exists( 'is_stock_show' ) ) {
            $product->is_stock_show = $request->input( 'is_stock_show' );
        }
        if ( $request->exists( 'pre_order' ) ) {
            $product->pre_order = (string) $request->input( 'pre_order' );
        }

        $product->save();

        try {
            ProductPreOrderService::saveSettings( $product, [
                'pre_order'              => $request->input( 'pre_order', $product->pre_order ),
                'expected_delivery_date' => $request->input( 'expected_delivery_date' ),
                'quantity_limit'         => $request->input( 'pre_order_quantity_limit' ),
                'advance_amount'         => $request->input( 'pre_order_advance_amount' ),
                'payment_options'        => $request->input( 'pre_order_payment_options', 'both' ),
                'status'                 => $request->input( 'pre_order_status' ),
            ] );
        } catch ( ValidationException $e ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Validation error',
                'errors'  => $e->errors(),
            ], 400 );
        }

        return response()->json( [
            'status'     => 200,
            'message'    => 'Options updated',
            'product_id' => $product->id,
        ] );
    }

    /**
     * Attach tab meta (shipping / variant attribute selection) onto product for edit responses.
     */
    public static function appendTabMetaToProduct( Product $product ): void
    {
        $controller = new self();
        $meta       = $controller->getTabMeta( $product );

        $shipping = array_merge( [
            'is_physical_product' => 0,
            'package_type_id'     => null,
            'length'              => null,
            'width'               => null,
            'height'              => null,
            'dimension_unit'      => 'in',
            'weight'              => null,
            'weight_unit'         => 'lb',
        ], is_array( $meta['shipping'] ?? null ) ? $meta['shipping'] : [] );

        // Nested object for the shipping tab + flat keys for older clients.
        $product->setAttribute( 'shipping', $shipping );
        foreach ( $shipping as $key => $value ) {
            $product->setAttribute( $key, $value );
        }

        $product->setAttribute( 'has_variants', (int) ( $meta['has_variants'] ?? ( is_array( $product->variants ) && $product->variants !== [] ? 1 : 0 ) ) );
        $product->setAttribute( 'variant_attributes', array_values( (array) ( $meta['variant_attributes'] ?? [] ) ) );

        $digital = array_merge( [
            'delivery_type' => null,
            'link'          => null,
            'file'          => null,
        ], is_array( $meta['digital'] ?? null ) ? $meta['digital'] : [] );

        $product->setAttribute( 'digital', $digital );
        $product->setAttribute( 'digital_delivery_type', $digital['delivery_type'] ?? null );
        $product->setAttribute( 'digital_link', $digital['link'] ?? null );
        $product->setAttribute( 'digital_file', $digital['file'] ?? null );

        // Do not leak raw meta JSON blob in edit payload.
        $product->makeHidden( ['request'] );
    }

    /**
     * Physical when is_physical_product is 1/true.
     * Missing flag defaults to physical (warehouse required).
     */
    private function isPhysicalProductRequest( Request $request ): bool
    {
        if ( ! $request->exists( 'is_physical_product' ) ) {
            return true;
        }

        return in_array( (string) $request->input( 'is_physical_product' ), ['1', 'true'], true );
    }

    /**
     * Prefer request warehouse, else vendor's first warehouse, else create Main Warehouse.
     */
    private function resolveWarehouseId( $requestedId = null ): ?int
    {
        $vendorId = vendorId();

        if ( is_numeric( $requestedId ) && (int) $requestedId > 0 ) {
            $existing = Warehouse::query()
                ->where( 'id', (int) $requestedId )
                ->when( $vendorId, fn ( $q ) => $q->where( 'vendor_id', $vendorId ) )
                ->value( 'id' );

            if ( $existing ) {
                return (int) $existing;
            }
        }

        $fallback = Warehouse::query()
            ->when( $vendorId, fn ( $q ) => $q->where( 'vendor_id', $vendorId ) )
            ->orderBy( 'id' )
            ->value( 'id' );

        if ( $fallback ) {
            return (int) $fallback;
        }

        // New tenants often have no warehouse yet — create a default one.
        $warehouse = Warehouse::create( [
            'user_id'     => Auth::id() ?: $vendorId,
            'vendor_id'   => $vendorId,
            'name'        => 'Main Warehouse',
            'slug'        => 'main-warehouse',
            'description' => 'Default warehouse',
            'status'      => 'active',
        ] );

        return $warehouse?->id ? (int) $warehouse->id : null;
    }

    private function findOwnedProduct( $id ): ?Product
    {
        return Product::query()
            ->where( 'vendor_id', vendorId() )
            ->find( $id );
    }

    private function notFound()
    {
        return response()->json( [
            'status'  => 404,
            'message' => 'Product Not Found',
        ], 404 );
    }

    private function validationError( $validator )
    {
        return response()->json( [
            'status'  => 400,
            'errors'  => $validator->messages(),
            'message' => 'Please check the required fields.',
        ], 400 );
    }

    private function mapSpecifications( array $questions, array $answers ): array
    {
        return collect( $questions )->map( function ( $item, $key ) use ( $answers ) {
            return [
                'specification'     => $item,
                'specification_ans' => $answers[$key] ?? null,
            ];
        } )->values()->toArray();
    }

    private function generateSku(): string
    {
        do {
            $sku = 'SKU-' . strtoupper( substr( uniqid(), -8 ) );
        } while ( Product::where( 'sku', $sku )->exists() );

        return $sku;
    }

    /**
     * Decode JSON-string or array request payloads (multipart often sends JSON strings).
     *
     * @param  mixed  $value
     * @return array<int, mixed>
     */
    private function decodeArrayInput( $value ): array
    {
        if ( is_string( $value ) ) {
            $decoded = json_decode( $value, true );
            $value   = is_array( $decoded ) ? $decoded : [];
        }

        return is_array( $value ) ? array_values( $value ) : [];
    }

    /**
     * @param  array<int, mixed>  $variants
     * @return array<int, array<string, mixed>>
     */
    private function normalizeVariantsPayload( array $variants ): array
    {
        return collect( $variants )->map( function ( $variant, $index ) {
            $variant = (array) $variant;
            $options = $variant['options'] ?? [];
            if ( is_string( $options ) ) {
                $decoded = json_decode( $options, true );
                $options = is_array( $decoded ) ? $decoded : [];
            }

            $id = $variant['variant_id'] ?? $variant['id'] ?? null;
            $id = is_numeric( $id ) ? (int) $id : null;

            $row = [
                'id'         => $id,
                'variant_id' => $id,
                'key'        => $variant['key'] ?? null,
                'label'      => $variant['label'] ?? null,
                'sku'        => $variant['sku'] ?? null,
                'image'      => $variant['image'] ?? null,
                'sort_order' => (int) ( $variant['sort_order'] ?? $index ),
                'options'    => array_values( (array) $options ),
                'unit_id'    => $variant['unit_id'] ?? null,
                'size_id'    => $variant['size_id'] ?? null,
                'color_id'   => $variant['color_id'] ?? null,
            ];

            if (
                array_key_exists( 'qty', $variant )
                && $variant['qty'] !== ''
                && $variant['qty'] !== null
            ) {
                $row['qty'] = max( 0, (int) $variant['qty'] );
            }

            // Only set price/rate when the client explicitly sent a numeric value
            // (multipart sends strings like "120" — coerce via toDecimal).
            $price = ProductVariantService::toDecimal( $variant['price'] ?? null );
            $rate  = ProductVariantService::toDecimal( $variant['rate'] ?? null );
            if ( $price !== null || $rate !== null ) {
                $amount        = $price ?? $rate;
                $row['price']  = $amount;
                $row['rate']   = $amount;
            }

            return $row;
        } )->values()->toArray();
    }

    private function getTabMeta( Product $product ): array
    {
        $raw = $product->getAttributes()['request'] ?? null;
        if ( $raw === null || $raw === '' || $raw === 0 || $raw === '0' ) {
            return [];
        }

        if ( is_array( $raw ) ) {
            return $raw;
        }

        $decoded = json_decode( (string) $raw, true );
        if ( is_array( $decoded ) ) {
            return $decoded;
        }

        // Recover partially truncated JSON when possible (legacy varchar(255) column).
        $trimmed = trim( (string) $raw );
        if ( $trimmed !== '' && $trimmed[0] === '{' ) {
            $repaired = $trimmed;
            if ( ! str_ends_with( $repaired, '}' ) ) {
                $repaired .= '}';
            }
            $decoded = json_decode( $repaired, true );
            if ( is_array( $decoded ) ) {
                return $decoded;
            }
        }

        return [];
    }

    private function putTabMeta( Product $product, array $meta ): void
    {
        // Top-level merge: price/options tabs keep shipping; shipping tab keeps variant meta.
        // (Do not use array_replace_recursive — it cannot clear arrays like variant_attributes.)
        $merged = array_merge( $this->getTabMeta( $product ), $meta );
        $product->setAttribute( 'request', json_encode( $merged, JSON_UNESCAPED_UNICODE ) );
    }

    /**
     * Accept uploaded files or media-library URL/path strings for product images.
     */
    private function validateProductImageInputs( Request $request )
    {
        $allowedMimes = ['jpeg', 'png', 'jpg', 'webp', 'gif'];

        if ( $request->hasFile( 'image' ) ) {
            $file = $request->file( 'image' );
            if ( ! $file->isValid() || ! in_array( strtolower( $file->getClientOriginalExtension() ), $allowedMimes, true ) ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'Please check the required fields.',
                    'errors'  => [
                        'image' => ['Product image must be jpeg, png, jpg, webp, or gif.'],
                    ],
                ], 400 );
            }
        } elseif ( $request->filled( 'image' ) && ! is_string( $request->input( 'image' ) ) ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Please check the required fields.',
                'errors'  => [
                    'image' => ['Invalid product image value.'],
                ],
            ], 400 );
        }

        $images = $request->file( 'images', [] );
        if ( ! is_array( $images ) ) {
            $images = [];
        }
        foreach ( $images as $index => $file ) {
            if ( ! $file ) {
                continue;
            }
            if ( ! $file->isValid() || ! in_array( strtolower( $file->getClientOriginalExtension() ), $allowedMimes, true ) ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'Please check the required fields.',
                    'errors'  => [
                        "images.$index" => ['Gallery image must be jpeg, png, jpg, webp, or gif.'],
                    ],
                ], 400 );
            }
        }

        $imageRefs = $request->input( 'images', [] );
        if ( is_array( $imageRefs ) ) {
            foreach ( $imageRefs as $index => $ref ) {
                if ( $ref === null || $ref === '' || is_object( $ref ) ) {
                    continue;
                }
                if ( ! is_string( $ref ) || strlen( $ref ) > 2000 ) {
                    return response()->json( [
                        'status'  => 400,
                        'message' => 'Please check the required fields.',
                        'errors'  => [
                            "images.$index" => ['Invalid gallery image value.'],
                        ],
                    ], 400 );
                }
            }
        }

        return null;
    }

    private function resolveProductImageValue( Request $request, string $key ): ?string
    {
        if ( $request->hasFile( $key ) ) {
            return productImageUpload( $request->file( $key ) );
        }

        $value = $request->input( $key );
        if ( ! is_string( $value ) ) {
            return null;
        }

        return $this->normalizeProductImageRef( $value );
    }

    private function storeProductGalleryImages( Product $product, Request $request ): void
    {
        $files = $request->file( 'images', [] );
        if ( is_array( $files ) ) {
            foreach ( $files as $image ) {
                if ( ! $image ) {
                    continue;
                }
                $proimage             = new ProductImage();
                $proimage->product_id = $product->id;
                $proimage->image      = productImageUpload( $image );
                $proimage->save();
            }
        }

        $refs = $request->input( 'images', [] );
        if ( ! is_array( $refs ) ) {
            return;
        }

        foreach ( $refs as $ref ) {
            if ( ! is_string( $ref ) ) {
                continue;
            }
            $normalized = $this->normalizeProductImageRef( $ref );
            if ( ! $normalized ) {
                continue;
            }
            $proimage             = new ProductImage();
            $proimage->product_id = $product->id;
            $proimage->image      = $normalized;
            $proimage->save();
        }
    }

    private function normalizeProductImageRef( ?string $value ): ?string
    {
        $value = trim( (string) $value );
        if ( $value === '' ) {
            return null;
        }

        if ( ! str_starts_with( $value, 'http://' ) && ! str_starts_with( $value, 'https://' ) ) {
            return ltrim( $value, '/' );
        }

        $path = parse_url( $value, PHP_URL_PATH );
        if ( is_string( $path ) && $path !== '' && str_contains( $path, 'uploads/' ) ) {
            return ltrim( $path, '/' );
        }

        return $value;
    }
}

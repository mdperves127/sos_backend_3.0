<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model {
    use HasFactory;

    protected $connection = 'tenant';
    protected $table = 'products';

    protected $guarded = [];

    public function category() {
        return $this->belongsTo( Category::class, 'category_id', 'id' );
    }

    public function subcategory() {
        return $this->belongsTo( Subcategory::class, 'subcategory_id', 'id' );
    }

    public function brand() {
        return $this->belongsTo( Brand::class, 'brand_id', 'id' );
    }

    public function colors() {
        return $this->belongsToMany( 'App\Models\Color', 'color_product', 'product_id', 'color_id' )->withPivot( 'qnt' );
    }

    public function sizes() {
        return $this->belongsToMany( 'App\Models\Size' )->withTimestamps();
    }

    public function productImage() {
        return $this->hasMany( 'App\Models\ProductImage' );
    }

    public function productdetails() {
        return $this->hasMany( 'App\Models\ProductDetails' );
    }

    public function vendor() {
        return $this->belongsTo( User::class, 'user_id', 'id' );
    }

    function specifications() {
        return $this->hasMany( specification::class, 'product_id', 'id' );
    }

    function orders() {
        return $this->hasMany( Order::class, 'product_id', 'id' );
    }

    public function preOrderSettings()
    {
        return $this->hasOne( ProductPreOrder::class, 'product_id' );
    }

    public function isPreOrderEnabled(): bool
    {
        return (string) ( $this->pre_order ?? '0' ) === '1';
    }

    function pendingproduct() {
        return $this->hasOne( PendingProduct::class, 'product_id' );
    }

    function productrating() {
        return $this->hasMany( ProductRating::class, 'product_id' );
    }

    protected $casts = [
        'tags'             => 'array',
        'variants'         => 'array',
        'meta_keyword'     => 'array',
        'selling_details'  => 'array',
        'specifications'   => 'array',
        'is_show_website'  => 'integer',
        'is_stock_show'    => 'integer',
    ];

    public function scopeShownOnWebsite( $query ) {
        return $query->where( 'is_show_website', 1 );
    }

    function scopeSearch( $query, $value ) {
        $query->where( 'name', 'like', "%{$value}%" )
            ->orWhere( 'uniqid', $value );
    }

    function productVariant() {
        return $this->hasMany( 'App\Models\ProductVariant' );
    }

    function posSaleDetails() {
        return $this->hasMany( PosSalesDetails::class );
    }

    function purchaseDetails() {
        return $this->hasMany( ProductPurchaseDetails::class );
    }

    function supplier() {
        return $this->belongsTo( Supplier::class );
    }

    function warehouse() {
        return $this->belongsTo( Warehouse::class );
    }

    public function product_details() {
        return $this->hasMany( ProductDetails::class );
    }

    public function orderDetails() {
        return $this->hasMany( OrderDetails::class );
    }

    public function marketplaceBrand() {
        return $this->belongsTo( MPBrand::class, 'market_place_brand_id', 'id' );
    }

    public function marketplaceCategory() {
        return $this->belongsTo( MPCategory::class, 'market_place_category_id', 'id' );
    }

    public function marketplaceSubcategory() {
        return $this->belongsTo( MPSubCategory::class, 'market_place_subcategory_id', 'id' );
    }

    /**
     * Decode products.request tab meta from Eloquent, stdClass (cross-tenant), or array.
     *
     * @return array<string, mixed>
     */
    public static function tabMetaFrom( mixed $product ): array
    {
        if ( $product instanceof self ) {
            $raw = $product->getAttributes()['request'] ?? null;
        } elseif ( is_array( $product ) ) {
            $raw = $product['request'] ?? null;
        } elseif ( is_object( $product ) ) {
            $raw = $product->request ?? null;
        } else {
            $raw = null;
        }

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
     * Missing flag defaults to physical (legacy products).
     * Works with Product models and CrossTenantQueryService stdClass rows.
     */
    public static function isPhysicalProductFrom( mixed $product ): bool
    {
        $meta     = self::tabMetaFrom( $product );
        $shipping = $meta['shipping'] ?? null;

        if ( is_array( $shipping ) && array_key_exists( 'is_physical_product', $shipping ) ) {
            return in_array( (string) $shipping['is_physical_product'], ['1', 'true'], true );
        }

        // Fallback: digital delivery meta means non-physical.
        $digital = is_array( $meta['digital'] ?? null ) ? $meta['digital'] : [];
        $type    = $digital['delivery_type'] ?? null;
        if ( in_array( (string) $type, ['link', 'file'], true ) ) {
            return false;
        }

        // Flat attribute if already attached (storefront payloads).
        if ( is_object( $product ) && isset( $product->is_physical_product ) ) {
            return in_array( (string) $product->is_physical_product, ['1', 'true'], true );
        }
        if ( is_array( $product ) && array_key_exists( 'is_physical_product', $product ) ) {
            return in_array( (string) $product['is_physical_product'], ['1', 'true'], true );
        }

        return true;
    }

    /**
     * @return array{delivery_type: ?string, link: ?string, file: ?string}
     */
    public static function digitalDeliveryMetaFrom( mixed $product ): array
    {
        $digital = self::tabMetaFrom( $product )['digital'] ?? [];
        if ( ! is_array( $digital ) ) {
            $digital = [];
        }

        $type = $digital['delivery_type'] ?? null;

        return [
            'delivery_type' => in_array( (string) $type, ['link', 'file'], true ) ? (string) $type : null,
            'link'          => isset( $digital['link'] ) && $digital['link'] !== '' ? (string) $digital['link'] : null,
            'file'          => isset( $digital['file'] ) && $digital['file'] !== '' ? (string) $digital['file'] : null,
        ];
    }

    /**
     * Decode products.request tab meta (shipping / digital / variants).
     *
     * @return array<string, mixed>
     */
    public function decodeTabMeta(): array
    {
        return self::tabMetaFrom( $this );
    }

    /**
     * Missing flag defaults to physical (legacy products).
     */
    public function isPhysicalProduct(): bool
    {
        return self::isPhysicalProductFrom( $this );
    }

    /**
     * @return array{delivery_type: ?string, link: ?string, file: ?string}
     */
    public function digitalDeliveryMeta(): array
    {
        return self::digitalDeliveryMetaFrom( $this );
    }

    /**
     * Public storefront flags only — never expose download link/file here.
     */
    public function attachStorefrontFulfillmentMeta(): void
    {
        $isPhysical = $this->isPhysicalProduct();
        $digital    = $this->digitalDeliveryMeta();

        $this->setAttribute( 'is_physical_product', $isPhysical ? 1 : 0 );
        $this->setAttribute(
            'digital_delivery_type',
            $isPhysical ? null : ( $digital['delivery_type'] ?? null )
        );
        $this->makeHidden( ['request'] );
    }
}

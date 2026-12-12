<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderDetails;
use App\Models\OrderDeliveryToCourier;
use App\Models\OrderEditHistory;
use App\Models\Product;
use App\Service\Vendor\ProductVariantService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Merchant (tenant) existing-order edit: lines, discount, delivery, customer/address, audit.
 */
class OrderEditService
{
    /** Statuses that must not be edited. */
    public const LOCKED_STATUSES = ['cancel', 'delivered', 'return', 'courier'];

    /**
     * @return array{order: Order, items: array<int, array<string, mixed>>, editable: bool, locked_reason: ?string}
     */
    public function getEditableOrder( int $orderId, int $vendorId ): array
    {
        $order = Order::where( 'id', $orderId )
            ->where( 'vendor_id', $vendorId )
            ->with( [
                'product:id,name,image,sku,selling_price,discount_price',
                'orderDetails.product:id,name,image,sku,selling_price,discount_price',
                'pickupArea:id,address',
                'deliveryArea:id,address',
            ] )
            ->first();

        if ( ! $order ) {
            throw new RuntimeException( 'Order not found' );
        }

        $lockedReason = $this->editLockReason( $order );

        return [
            'order'         => $order,
            'items'         => $this->resolveCurrentItems( $order ),
            'products'      => $this->catalogProducts( $vendorId ),
            'editable'      => $lockedReason === null,
            'locked_reason' => $lockedReason,
            'totals'        => $this->snapshotTotals( $order ),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update( int $orderId, int $vendorId, array $payload, int $actorUserId ): Order
    {
        return DB::transaction( function () use ( $orderId, $vendorId, $payload, $actorUserId ) {
            $order = Order::where( 'id', $orderId )
                ->where( 'vendor_id', $vendorId )
                ->lockForUpdate()
                ->first();

            if ( ! $order ) {
                throw new RuntimeException( 'Order not found' );
            }

            if ( $reason = $this->editLockReason( $order ) ) {
                throw new RuntimeException( $reason );
            }

            $audits = [];
            $before = $this->snapshotOrder( $order );

            $this->applyFormData( $order, $payload, $audits );
            $this->applyCustomerAndAddress( $order, $payload, $audits );
            $this->applyDiscountAndDelivery( $order, $payload, $audits );

            if ( array_key_exists( 'items', $payload ) ) {
                $this->applyItems( $order, $payload['items'] ?? [], $vendorId, $audits );
            } elseif ( array_key_exists( 'qty', $payload ) && ! $order->orderDetails()->exists() ) {
                $this->applyVariantOnlyQuantity( $order, (int) $payload['qty'], $vendorId, $audits );
            }

            if ( array_key_exists( 'paid_amount', $payload ) && $this->isDirectStyle( $order ) ) {
                $oldPaid = (float) ( $order->paid_amount ?? 0 );
                $newPaid = round( (float) $payload['paid_amount'], 2 );
                if ( $newPaid < 0 ) {
                    throw new RuntimeException( 'Paid amount cannot be negative.' );
                }
                if ( abs( $oldPaid - $newPaid ) > 0.00001 ) {
                    $order->paid_amount = $newPaid;
                    $audits[] = $this->auditDraft(
                        'paid_amount_changed',
                        'paid_amount',
                        $oldPaid,
                        $newPaid
                    );
                }
            }

            $this->recalculateTotals( $order, $before, $audits );
            $order->save();

            $this->syncCourierRecipientSnapshot( $order );

            if ( $audits === [] ) {
                throw new RuntimeException( 'No changes detected.' );
            }

            foreach ( $audits as $audit ) {
                OrderEditHistory::create( [
                    'order_id'  => $order->id,
                    'user_id'   => $actorUserId,
                    'action'    => $audit['action'],
                    'field'     => $audit['field'],
                    'old_value' => $this->stringifyAuditValue( $audit['old_value'] ),
                    'new_value' => $this->stringifyAuditValue( $audit['new_value'] ),
                    'metadata'  => $audit['metadata'] ?? null,
                ] );
            }

            return $order->fresh( [
                'product:id,name,image,sku',
                'orderDetails',
                'pickupArea:id,address',
                'deliveryArea:id,address',
            ] );
        } );
    }

    /**
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator|\Illuminate\Support\Collection
     */
    public function history( int $orderId, int $vendorId, int $perPage = 20 )
    {
        $exists = Order::where( 'id', $orderId )->where( 'vendor_id', $vendorId )->exists();
        if ( ! $exists ) {
            throw new RuntimeException( 'Order not found' );
        }

        return OrderEditHistory::where( 'order_id', $orderId )
            ->with( 'user:id,name,email,role_type' )
            ->latest( 'id' )
            ->paginate( max( 1, min( 100, $perPage ) ) );
    }

    public function editLockReason( Order $order ): ?string
    {
        $status = strtolower( (string) ( $order->status ?? '' ) );

        if ( in_array( $status, self::LOCKED_STATUSES, true ) ) {
            return 'Orders with status "' . $status . '" cannot be edited.';
        }

        return null;
    }

    public function assertCanEdit(): void
    {
        if ( ! Auth::check() ) {
            throw new RuntimeException( 'Unauthorized' );
        }

        // Tenant owner / non-employee merchant users can always edit their orders.
        if ( isTenantAdmin() || ( Auth::user()->role_type ?? null ) !== 'employee' ) {
            return;
        }

        // Employees need an explicit order permission flag.
        $allowed = tenantPermission( 'edit_order' )
            || tenantPermission( 'order' )
            || tenantPermission( 'add_order' )
            || tenantPermission( 'all_order' );

        if ( ! $allowed ) {
            throw new RuntimeException( 'You do not have permission to edit orders.' );
        }
    }

    /**
     * Server-side grand total using existing merchant formula.
     */
    public static function calculateDueAmount(
        float $productAmount,
        float $deliveryCharge,
        float $saleDiscount,
        float $paidAmount = 0,
        float $advancePayment = 0
    ): float {
        $due = ( $productAmount + $deliveryCharge ) - $saleDiscount - $paidAmount - $advancePayment;

        return round( max( 0, $due ), 2 );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function resolveCurrentItems( Order $order ): array
    {
        $details = OrderDetails::where( 'order_id', $order->id )->get();

        if ( $details->isNotEmpty() ) {
            return $details->map( function ( OrderDetails $row ) {
                $variantId = ProductVariantService::normalizeNullableId( $row->variant_id ?? null );
                $label     = $row->variant_label ?? null;

                return [
                    'id'              => $row->id,
                    'product_id'      => (int) $row->product_id,
                    'product_name'    => $row->product_name ?: $row->product?->name,
                    'variant_id'      => $variantId,
                    'variant_label'   => $label,
                    'variant_options' => is_array( $row->variant_options ?? null ) ? $row->variant_options : [],
                    'unit_id'         => $row->unit_id,
                    'size_id'         => $row->size_id,
                    'color_id'        => $row->color_id,
                    'qty'             => (int) $row->sub_qty,
                    'rate'            => (float) $row->rate,
                    'sub_total'       => (float) $row->sub_total,
                    'source'          => 'order_details',
                ];
            } )->values()->all();
        }

        if ( ! $order->product_id ) {
            return [];
        }

        $variants = Order::normalizeVariants( $order->variants );
        if ( $variants !== [] ) {
            $items = [];
            foreach ( $variants as $variant ) {
                $variant   = (array) $variant;
                $qty       = (int) ( $variant['qty'] ?? $variant['quantity'] ?? 0 );
                $rate      = (float) ( $variant['rate'] ?? $variant['price'] ?? $variant['unit_price'] ?? 0 );
                $variantId = ProductVariantService::normalizeNullableId( $variant['variant_id'] ?? $variant['id'] ?? null );
                $label     = $variant['variant_label'] ?? $variant['label'] ?? null;

                if ( $qty < 1 ) {
                    continue;
                }

                if ( $rate <= 0 ) {
                    $rate = round( (float) $order->product_amount / max( 1, (int) $order->qty ), 2 );
                }

                $items[] = [
                    'id'              => null,
                    'product_id'      => (int) ( $variant['product_id'] ?? $order->product_id ),
                    'product_name'    => $variant['product_name'] ?? $order->product?->name,
                    'variant_id'      => $variantId,
                    'variant_label'   => $label,
                    'variant_options' => array_values( (array) ( $variant['variant_options'] ?? $variant['options'] ?? [] ) ),
                    'unit_id'         => ProductVariantService::normalizeNullableId( $variant['unit_id'] ?? null ),
                    'size_id'         => ProductVariantService::normalizeNullableId( $variant['size_id'] ?? null ),
                    'color_id'        => ProductVariantService::normalizeNullableId( $variant['color_id'] ?? null ),
                    'qty'             => $qty,
                    'rate'            => $rate,
                    'sub_total'       => round( $rate * $qty, 2 ),
                    'source'          => 'variants',
                ];
            }

            if ( $items !== [] ) {
                return $items;
            }
        }

        $qty  = max( 1, (int) ( $order->qty ?? 0 ) );
        $rate = $qty > 0
            ? round( (float) $order->product_amount / $qty, 2 )
            : (float) ( $order->product_amount ?? 0 );

        return [[
            'id'              => null,
            'product_id'      => (int) $order->product_id,
            'product_name'    => $order->product?->name,
            'variant_id'      => null,
            'variant_label'   => null,
            'variant_options' => [],
            'unit_id'         => null,
            'size_id'         => null,
            'color_id'        => null,
            'qty'             => $qty,
            'rate'            => $rate,
            'sub_total'       => (float) ( $order->product_amount ?? 0 ),
            'source'          => 'variants',
        ]];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function catalogProducts( int $vendorId ): array
    {
        return Product::where( 'vendor_id', $vendorId )
            ->select( ['id', 'name', 'slug', 'sku', 'image', 'selling_price', 'discount_price', 'variants', 'qty'] )
            ->orderBy( 'name' )
            ->get()
            ->map( function ( Product $product ) {
                $catalog = ProductVariantService::presentForCatalog( $product );

                return [
                    'id'            => (int) $product->id,
                    'name'          => $product->name,
                    'slug'          => $product->slug,
                    'sku'           => $product->sku,
                    'image'         => $product->image,
                    'selling_price' => (float) ( $product->discount_price ?: $product->selling_price ?: 0 ),
                    'has_variants'  => (bool) $catalog['has_variants'],
                    'variants'      => $catalog['variants'],
                ];
            } )
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<string, mixed>|null
     */
    private function resolveCatalogVariant( array $catalog, ?int $variantId ): ?array
    {
        if ( ! $variantId ) {
            return null;
        }

        foreach ( $catalog['variants'] ?? [] as $variant ) {
            $id = (int) ( $variant['variant_id'] ?? $variant['id'] ?? 0 );
            if ( $id === $variantId ) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Persist dynamic checkout form values and keep core customer columns in sync.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, array<string, mixed>>  $audits
     */
    private function applyFormData( Order $order, array &$payload, array &$audits ): void
    {
        $incoming = null;
        if ( is_array( $payload['form_values'] ?? null ) ) {
            $incoming = $payload['form_values'];
        } elseif ( is_array( $payload['form_data']['values'] ?? null ) ) {
            $incoming = $payload['form_data']['values'];
        }

        if ( ! is_array( $incoming ) ) {
            return;
        }

        $current = is_array( $order->form_data ) ? $order->form_data : [];
        $schema  = is_array( $current['schema'] ?? null ) ? $current['schema'] : [];
        if ( $schema === [] && is_array( $payload['form_data']['schema'] ?? null ) ) {
            $schema = $payload['form_data']['schema'];
        }

        $oldValues = is_array( $current['values'] ?? null ) ? $current['values'] : [];
        $newValues = $oldValues;

        foreach ( $incoming as $key => $value ) {
            if ( ! is_string( $key ) && ! is_int( $key ) ) {
                continue;
            }

            $fieldId = (string) $key;
            if ( $value === null ) {
                $newValues[$fieldId] = '';
            } elseif ( is_scalar( $value ) ) {
                $newValues[$fieldId] = (string) $value;
            } else {
                $newValues[$fieldId] = json_encode( $value );
            }
        }

        $schemaById = [];
        foreach ( $schema as $field ) {
            if ( ! is_array( $field ) || empty( $field['id'] ) ) {
                continue;
            }
            $schemaById[(string) $field['id']] = $field;
        }

        foreach ( $schemaById as $fieldId => $field ) {
            if ( array_key_exists( 'enabled', $field ) && $field['enabled'] === false ) {
                continue;
            }

            $value = trim( (string) ( $newValues[$fieldId] ?? '' ) );
            $label = (string) ( $field['label'] ?? $fieldId );
            $type  = strtolower( (string) ( $field['type'] ?? 'text' ) );

            if ( ! empty( $field['required'] ) && $value === '' ) {
                throw new RuntimeException( $label . ' is required.' );
            }

            if ( $type === 'email' && $value !== '' && ! filter_var( $value, FILTER_VALIDATE_EMAIL ) ) {
                throw new RuntimeException( $label . ' must be a valid email.' );
            }

            if ( in_array( $type, ['tel', 'phone'], true ) && $value !== '' && strlen( preg_replace( '/\D+/', '', $value ) ?? '' ) < 10 ) {
                throw new RuntimeException( $label . ' must be at least 10 digits.' );
            }
        }

        foreach ( $newValues as $fieldId => $newValue ) {
            $oldValue = $oldValues[$fieldId] ?? null;
            if ( (string) ( $oldValue ?? '' ) === (string) ( $newValue ?? '' ) ) {
                continue;
            }

            $label = (string) ( $schemaById[$fieldId]['label'] ?? $fieldId );
            $audits[] = $this->auditDraft(
                'form_field_changed',
                'form_data.' . $fieldId,
                $oldValue,
                $newValue,
                ['label' => $label]
            );
        }

        $order->form_data = [
            'schema' => $schema,
            'values' => $newValues,
        ];

        $aliases = [
            'name'            => ['name', 'full_name', 'customer_name'],
            'phone'           => ['phone', 'mobile', 'phone_number'],
            'email'           => ['email'],
            'city'            => ['city'],
            'address'         => ['address', 'full_address'],
            'additional_note' => ['notes', 'note', 'additional_note'],
        ];

        foreach ( $aliases as $column => $keys ) {
            if ( array_key_exists( $column, $payload ) ) {
                continue;
            }

            foreach ( $keys as $key ) {
                if ( array_key_exists( $key, $newValues ) ) {
                    $payload[$column] = $newValues[$key];
                    break;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, array<string, mixed>>  $audits
     */
    private function applyCustomerAndAddress( Order $order, array $payload, array &$audits ): void
    {
        $map = [
            'name'            => 'customer_name_changed',
            'phone'           => 'customer_phone_changed',
            'email'           => 'customer_email_changed',
            'city'            => 'customer_city_changed',
            'address'         => 'address_changed',
            'delivery_area'   => 'delivery_area_changed',
            'pickup_area'     => 'pickup_area_changed',
            'additional_note' => 'additional_note_changed',
            'internal_note'   => 'internal_note_changed',
            'shipping_date'   => 'shipping_date_changed',
        ];

        // Nested customer object support.
        $customer = is_array( $payload['customer'] ?? null ) ? $payload['customer'] : [];
        foreach ( ['name', 'phone', 'email', 'city', 'address'] as $key ) {
            if ( array_key_exists( $key, $customer ) && ! array_key_exists( $key, $payload ) ) {
                $payload[$key] = $customer[$key];
            }
        }

        foreach ( $map as $field => $action ) {
            if ( ! array_key_exists( $field, $payload ) ) {
                continue;
            }

            $old = $order->{$field};
            $new = $payload[$field];

            if ( in_array( $field, ['delivery_area', 'pickup_area'], true ) ) {
                $new = $new === null || $new === '' ? null : (int) $new;
                $old = $old === null || $old === '' ? null : (int) $old;
            } else {
                $new = $new === null ? null : (string) $new;
                $old = $old === null ? null : (string) $old;
            }

            if ( (string) ( $old ?? '' ) === (string) ( $new ?? '' ) ) {
                continue;
            }

            if ( in_array( $field, ['name', 'phone', 'address'], true ) && trim( (string) $new ) === '' ) {
                throw new RuntimeException( ucfirst( $field ) . ' is required.' );
            }

            if ( $field === 'phone' && strlen( preg_replace( '/\D+/', '', (string) $new ) ?? '' ) < 10 ) {
                throw new RuntimeException( 'Phone must be at least 10 digits.' );
            }

            if ( $field === 'email' && $new !== null && $new !== '' && ! filter_var( $new, FILTER_VALIDATE_EMAIL ) ) {
                throw new RuntimeException( 'Invalid email address.' );
            }

            $order->{$field} = $new;
            $audits[] = $this->auditDraft( $action, $field, $old, $new );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, array<string, mixed>>  $audits
     */
    private function applyDiscountAndDelivery( Order $order, array $payload, array &$audits ): void
    {
        if ( array_key_exists( 'sale_discount', $payload ) || array_key_exists( 'discount', $payload ) ) {
            $old = round( (float) ( $order->sale_discount ?? 0 ), 2 );
            $new = round( (float) ( $payload['sale_discount'] ?? $payload['discount'] ), 2 );

            if ( $new < 0 ) {
                throw new RuntimeException( 'Discount cannot be negative.' );
            }

            if ( abs( $old - $new ) > 0.00001 ) {
                $action = $old <= 0 && $new > 0
                    ? 'discount_added'
                    : ( $new <= 0 ? 'discount_removed' : 'discount_changed' );

                $order->sale_discount = $new;
                $audits[] = $this->auditDraft( $action, 'sale_discount', $old, $new );
            }
        }

        if ( array_key_exists( 'delivery_charge', $payload ) ) {
            $old = round( (float) ( $order->delivery_charge ?? 0 ), 2 );
            $new = round( (float) $payload['delivery_charge'], 2 );

            if ( $new < 0 ) {
                throw new RuntimeException( 'Delivery charge cannot be negative.' );
            }

            if ( abs( $old - $new ) > 0.00001 ) {
                $order->delivery_charge = $new;
                $audits[] = $this->auditDraft( 'delivery_charge_changed', 'delivery_charge', $old, $new );
            }
        }
    }

    /**
     * Replace order lines with the provided set. Missing existing ids are removed.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array<string, mixed>>  $audits
     */
    private function applyItems( Order $order, array $items, int $vendorId, array &$audits ): void
    {
        if ( $items === [] ) {
            throw new RuntimeException( 'Order must contain at least one product.' );
        }

        $normalized = [];
        foreach ( $items as $index => $item ) {
            if ( ! is_array( $item ) ) {
                throw new RuntimeException( 'Invalid product item at index ' . $index );
            }

            $productId = (int) ( $item['product_id'] ?? 0 );
            $qty       = (int) ( $item['qty'] ?? $item['sub_qty'] ?? 0 );
            $rate      = round( (float) ( $item['rate'] ?? 0 ), 2 );

            if ( $productId < 1 ) {
                throw new RuntimeException( 'Product is required for each line item.' );
            }
            if ( $qty < 1 ) {
                throw new RuntimeException( 'Quantity must be at least 1.' );
            }
            if ( $rate < 0 ) {
                throw new RuntimeException( 'Rate cannot be negative.' );
            }

            $product = Product::where( 'id', $productId )
                ->where( 'vendor_id', $vendorId )
                ->first();

            if ( ! $product ) {
                throw new RuntimeException( 'Invalid product selected.' );
            }

            $catalog     = ProductVariantService::presentForCatalog( $product );
            $variantId   = ProductVariantService::normalizeNullableId( $item['variant_id'] ?? null );
            $variant     = $this->resolveCatalogVariant( $catalog, $variantId );

            if ( ! empty( $catalog['has_variants'] ) && ! $variant ) {
                throw new RuntimeException( 'Select a variant for ' . ( $product->name ?: 'this product' ) . '.' );
            }

            if ( $variant ) {
                $variantId = (int) ( $variant['variant_id'] ?? $variant['id'] );
            }

            if ( $rate <= 0 ) {
                $rate = (float) ( $variant['price'] ?? $variant['rate'] ?? $product->discount_price ?: $product->selling_price ?: 0 );
            }

            $normalized[] = [
                'id'              => isset( $item['id'] ) && $item['id'] !== null && $item['id'] !== ''
                    ? (int) $item['id']
                    : null,
                'product_id'      => $productId,
                'product'         => $product,
                'variant_id'      => $variantId,
                'variant_label'   => $variant['label'] ?? ( $item['variant_label'] ?? null ),
                'variant_options' => array_values( (array) ( $variant['options'] ?? [] ) ),
                'unit_id'         => ProductVariantService::normalizeNullableId( $variant['unit_id'] ?? $item['unit_id'] ?? null ),
                'size_id'         => ProductVariantService::normalizeNullableId( $variant['size_id'] ?? $item['size_id'] ?? null ),
                'color_id'        => ProductVariantService::normalizeNullableId( $variant['color_id'] ?? $item['color_id'] ?? null ),
                'qty'             => $qty,
                'rate'            => $rate,
                'sub_total'       => round( $rate * $qty, 2 ),
            ];
        }

        $existingDetails = OrderDetails::where( 'order_id', $order->id )->get()->keyBy( 'id' );
        $usesDetails     = $existingDetails->isNotEmpty() || count( $normalized ) > 1 || $this->isDirectStyle( $order );

        if ( ! $usesDetails ) {
            // Keep single-product storefront shape (variants JSON).
            $line = $normalized[0];
            $this->applyVariantOnlyQuantity(
                $order,
                $line['qty'],
                $vendorId,
                $audits,
                $line['product_id'],
                $line['rate'],
                $line['unit_id'],
                $line['size_id'],
                $line['color_id']
            );

            return;
        }

        // Ensure Direct-style details exist when expanding a variants-only order.
        if ( $existingDetails->isEmpty() && $order->product_id ) {
            $this->migrateVariantsToDetails( $order, $vendorId );
            $existingDetails = OrderDetails::where( 'order_id', $order->id )->get()->keyBy( 'id' );
        }

        $keptIds = [];

        foreach ( $normalized as $line ) {
            $lineId = $line['id'];
            if ( ! $lineId ) {
                $match = $existingDetails->first( function ( OrderDetails $detail ) use ( $line, $keptIds ) {
                    if ( in_array( $detail->id, $keptIds, true ) ) {
                        return false;
                    }

                    $detailVariant = ProductVariantService::normalizeNullableId( $detail->variant_id ?? null );

                    return (int) $detail->product_id === $line['product_id']
                        && (int) ( $detailVariant ?? 0 ) === (int) ( $line['variant_id'] ?? 0 );
                } );

                if ( $match ) {
                    $lineId = $match->id;
                }
            }

            if ( $lineId && $existingDetails->has( $lineId ) ) {
                /** @var OrderDetails $detail */
                $detail = $existingDetails->get( $lineId );
                $keptIds[] = $detail->id;

                $oldQty       = (int) $detail->sub_qty;
                $oldRate      = (float) $detail->rate;
                $oldVariantId = ProductVariantService::normalizeNullableId( $detail->variant_id ?? null );
                $oldLabel     = $detail->variant_label ?? null;

                if ( (int) $detail->product_id !== $line['product_id'] ) {
                    throw new RuntimeException( 'Changing product on an existing line is not supported. Remove and add instead.' );
                }

                $variantChanged = (int) ( $oldVariantId ?? 0 ) !== (int) ( $line['variant_id'] ?? 0 );
                $qtyChanged     = $oldQty !== $line['qty'];

                if ( $variantChanged || $qtyChanged ) {
                    $this->adjustStock(
                        $order,
                        (int) $detail->product_id,
                        ProductVariantService::normalizeNullableId( $detail->unit_id ),
                        ProductVariantService::normalizeNullableId( $detail->size_id ),
                        ProductVariantService::normalizeNullableId( $detail->color_id ),
                        -1 * $oldQty,
                        $vendorId,
                        $oldVariantId
                    );
                    $this->adjustStock(
                        $order,
                        $line['product_id'],
                        $line['unit_id'],
                        $line['size_id'],
                        $line['color_id'],
                        $line['qty'],
                        $vendorId,
                        $line['variant_id']
                    );
                }

                if ( $qtyChanged ) {
                    $audits[] = $this->auditDraft(
                        'quantity_changed',
                        'quantity',
                        $oldQty,
                        $line['qty'],
                        [
                            'order_detail_id' => $detail->id,
                            'product_id'      => $line['product_id'],
                            'product_name'    => $line['product']->name ?? null,
                            'variant_label'   => $line['variant_label'],
                        ]
                    );
                }

                if ( $variantChanged ) {
                    $audits[] = $this->auditDraft(
                        'variant_changed',
                        'variant',
                        $oldLabel ?: ( $oldVariantId ? (string) $oldVariantId : null ),
                        $line['variant_label'] ?: ( $line['variant_id'] ? (string) $line['variant_id'] : null ),
                        [
                            'order_detail_id' => $detail->id,
                            'product_id'      => $line['product_id'],
                            'product_name'    => $line['product']->name ?? null,
                            'old_variant_id'  => $oldVariantId,
                            'new_variant_id'  => $line['variant_id'],
                        ]
                    );
                }

                if ( abs( $oldRate - $line['rate'] ) > 0.00001 ) {
                    $audits[] = $this->auditDraft(
                        'rate_changed',
                        'rate',
                        $oldRate,
                        $line['rate'],
                        [
                            'order_detail_id' => $detail->id,
                            'product_id'      => $line['product_id'],
                            'product_name'    => $line['product']->name ?? null,
                        ]
                    );
                }

                $this->fillDetailVariant( $detail, $line );
                $detail->save();

                continue;
            }

            $detail = new OrderDetails();
            $detail->order_id   = $order->id;
            $detail->product_id = $line['product_id'];
            $this->fillDetailVariant( $detail, $line );
            $detail->save();

            $this->adjustStock(
                $order,
                $line['product_id'],
                $line['unit_id'],
                $line['size_id'],
                $line['color_id'],
                $line['qty'],
                $vendorId,
                $line['variant_id']
            );

            $keptIds[] = $detail->id;
            $audits[] = $this->auditDraft(
                'product_added',
                'product',
                null,
                $line['product']->name ?? (string) $line['product_id'],
                [
                    'order_detail_id' => $detail->id,
                    'product_id'      => $line['product_id'],
                    'product_name'    => $line['product']->name ?? null,
                    'quantity'        => $line['qty'],
                    'rate'            => $line['rate'],
                ]
            );
        }

        foreach ( $existingDetails as $detail ) {
            if ( in_array( $detail->id, $keptIds, true ) ) {
                continue;
            }

            $this->adjustStock(
                $order,
                (int) $detail->product_id,
                ProductVariantService::normalizeNullableId( $detail->unit_id ),
                ProductVariantService::normalizeNullableId( $detail->size_id ),
                ProductVariantService::normalizeNullableId( $detail->color_id ),
                -1 * (int) $detail->sub_qty,
                $vendorId,
                ProductVariantService::normalizeNullableId( $detail->variant_id ?? null )
            );

            $audits[] = $this->auditDraft(
                'product_removed',
                'product',
                $detail->product?->name ?? (string) $detail->product_id,
                null,
                [
                    'order_detail_id' => $detail->id,
                    'product_id'      => (int) $detail->product_id,
                    'product_name'    => $detail->product?->name,
                    'quantity'        => (int) $detail->sub_qty,
                    'rate'            => (float) $detail->rate,
                ]
            );

            $detail->delete();
        }

        // Keep header product_id pointing at first line for backward compatibility.
        $first = OrderDetails::where( 'order_id', $order->id )->orderBy( 'id' )->first();
        if ( $first ) {
            $order->product_id = $first->product_id;
        }

        $this->syncOrderVariantsFromDetails( $order );
    }

    /**
     * @param  array<int, array<string, mixed>>  $audits
     */
    private function applyVariantOnlyQuantity(
        Order $order,
        int $newQty,
        int $vendorId,
        array &$audits,
        ?int $productId = null,
        ?float $rate = null,
        ?int $unitId = null,
        ?int $sizeId = null,
        ?int $colorId = null
    ): void {
        if ( $newQty < 1 ) {
            throw new RuntimeException( 'Quantity must be at least 1.' );
        }

        $oldQty = (int) ( $order->qty ?? 0 );
        $variants = Order::normalizeVariants( $order->variants );

        if ( $oldQty < 1 && $variants !== [] ) {
            $oldQty = 0;
            foreach ( $variants as $variant ) {
                $variant = (array) $variant;
                $oldQty += (int) ( $variant['qty'] ?? $variant['quantity'] ?? 0 );
            }
        }

        $productId = $productId ?: (int) $order->product_id;
        if ( $productId < 1 ) {
            throw new RuntimeException( 'Order has no product to update.' );
        }

        $product = Product::where( 'id', $productId )->where( 'vendor_id', $vendorId )->first();
        if ( ! $product ) {
            throw new RuntimeException( 'Invalid product selected.' );
        }

        if ( $rate === null || $rate <= 0 ) {
            $rate = $oldQty > 0
                ? round( (float) $order->product_amount / $oldQty, 2 )
                : (float) ( $product->discount_price ?: $product->selling_price ?: 0 );
        }

        $delta = $newQty - $oldQty;

        if ( $delta !== 0 ) {
            if ( $variants !== [] ) {
                $unit = $variants[0] ?? [];
                $unit = (array) $unit;
                $unitId  = $unitId ?? ProductVariantService::normalizeNullableId(
                    $unit['unit_id'] ?? ( is_array( $unit['unit'] ?? null ) ? ( $unit['unit']['id'] ?? null ) : ( $unit['unit'] ?? null ) )
                );
                $sizeId  = $sizeId ?? ProductVariantService::normalizeNullableId(
                    $unit['size_id'] ?? ( is_array( $unit['size'] ?? null ) ? ( $unit['size']['id'] ?? null ) : ( $unit['size'] ?? $unit['variation'] ?? null ) )
                );
                $colorId = $colorId ?? ProductVariantService::normalizeNullableId(
                    $unit['color_id'] ?? ( is_array( $unit['color'] ?? null ) ? ( $unit['color']['id'] ?? null ) : ( $unit['color'] ?? null ) )
                );
            }

            $variantId = null;
            if ( $variants !== [] ) {
                $variantId = ProductVariantService::normalizeNullableId(
                    ( (array) ( $variants[0] ?? [] ) )['variant_id']
                    ?? ( (array) ( $variants[0] ?? [] ) )['id']
                    ?? null
                );
            }

            $this->adjustStock( $order, $productId, $unitId, $sizeId, $colorId, $delta, $vendorId, $variantId );

            $audits[] = $this->auditDraft(
                'quantity_changed',
                'quantity',
                $oldQty,
                $newQty,
                [
                    'product_id'   => $productId,
                    'product_name' => $product->name,
                ]
            );
        }

        if ( (int) $order->product_id !== $productId ) {
            $audits[] = $this->auditDraft(
                'product_changed',
                'product_id',
                $order->product_id,
                $productId,
                ['product_name' => $product->name]
            );
            $order->product_id = $productId;
        }

        if ( $variants !== [] ) {
            $variants[0] = (array) ( $variants[0] ?? [] );
            $variants[0]['qty'] = $newQty;
            $variants[0]['quantity'] = $newQty;
            $order->variants = $variants;
        }

        $order->qty = $newQty;
        $order->product_amount = round( $rate * $newQty, 2 );

        if ( $oldQty > 0 ) {
            $order->afi_amount = round( ( (float) ( $order->afi_amount ?? 0 ) / $oldQty ) * $newQty, 2 );
            $order->profit_amount = round( ( (float) ( $order->profit_amount ?? 0 ) / $oldQty ) * $newQty, 2 );
            $order->totaladvancepayment = round( ( (float) ( $order->totaladvancepayment ?? 0 ) / $oldQty ) * $newQty, 2 );
        }
    }

    private function migrateVariantsToDetails( Order $order, int $vendorId ): void
    {
        $items = $this->resolveCurrentItems( $order );
        foreach ( $items as $item ) {
            if ( ( $item['source'] ?? null ) !== 'variants' ) {
                continue;
            }

            $detail = new OrderDetails();
            $detail->order_id   = $order->id;
            $detail->product_id = $item['product_id'];
            $this->fillDetailVariant( $detail, [
                'unit_id'         => $item['unit_id'] ?? null,
                'size_id'         => $item['size_id'] ?? null,
                'color_id'        => $item['color_id'] ?? null,
                'variant_id'      => $item['variant_id'] ?? null,
                'variant_label'   => $item['variant_label'] ?? null,
                'variant_options' => $item['variant_options'] ?? [],
                'qty'             => $item['qty'],
                'rate'            => $item['rate'],
                'sub_total'       => $item['sub_total'],
                'product'         => $order->product,
            ] );
            $detail->save();
        }

        // Stock already reserved for the migrated qty — no stock change here.
        if ( $order->order_media !== 'Direct' && $order->order_media !== null ) {
            // Keep original order_media; details are additive storage for multi-line edits.
        }
    }

    private function adjustStock(
        Order $order,
        int $productId,
        ?int $unitId,
        ?int $sizeId,
        ?int $colorId,
        int $deltaQty,
        int $vendorId,
        ?int $variantId = null
    ): void {
        if ( $deltaQty === 0 ) {
            return;
        }

        if ( (int) ( $order->is_unlimited ?? 0 ) === 1 ) {
            return;
        }

        if ( $deltaQty > 0 ) {
            ProductVariantService::decrementStock(
                $productId,
                $unitId,
                $sizeId,
                $colorId,
                $deltaQty,
                $vendorId,
                $variantId
            );
        } else {
            ProductVariantService::incrementStock(
                $productId,
                $unitId,
                $sizeId,
                $colorId,
                abs( $deltaQty ),
                $vendorId,
                $variantId
            );
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function fillDetailVariant( OrderDetails $detail, array $line ): void
    {
        $detail->unit_id   = $line['unit_id'] ?? null;
        $detail->size_id   = $line['size_id'] ?? null;
        $detail->color_id  = $line['color_id'] ?? null;
        $detail->sub_qty   = $line['qty'];
        $detail->rate      = $line['rate'];
        $detail->sub_total = $line['sub_total'];

        if ( Schema::hasColumn( 'order_details', 'variant_id' ) ) {
            $detail->variant_id = $line['variant_id'] ?? null;
        }
        if ( Schema::hasColumn( 'order_details', 'variant_label' ) ) {
            $detail->variant_label = $line['variant_label'] ?? null;
        }
        if ( Schema::hasColumn( 'order_details', 'variant_options' ) ) {
            $detail->variant_options = $line['variant_options'] ?? [];
        }
        if ( Schema::hasColumn( 'order_details', 'product_name' ) ) {
            $detail->product_name = $line['product']->name ?? $detail->product_name;
        }
    }

    private function syncOrderVariantsFromDetails( Order $order ): void
    {
        $details = OrderDetails::where( 'order_id', $order->id )->with( 'product:id,name,sku,image' )->get();
        if ( $details->isEmpty() ) {
            return;
        }

        $order->variants = $details->map( function ( OrderDetails $detail ) {
            return [
                'id'              => $detail->variant_id ?: $detail->id,
                'variant_id'      => $detail->variant_id,
                'product_id'      => (int) $detail->product_id,
                'product_name'    => $detail->product_name ?: $detail->product?->name,
                'label'           => $detail->variant_label,
                'variant_label'   => $detail->variant_label,
                'qty'             => (int) $detail->sub_qty,
                'rate'            => (float) $detail->rate,
                'price'           => (float) $detail->rate,
                'sku'             => $detail->sku ?: $detail->product?->sku,
                'image'           => $detail->image ?: $detail->product?->image,
                'options'         => is_array( $detail->variant_options ?? null ) ? $detail->variant_options : [],
                'variant_options' => is_array( $detail->variant_options ?? null ) ? $detail->variant_options : [],
            ];
        } )->values()->all();
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<int, array<string, mixed>>  $audits
     */
    private function recalculateTotals( Order $order, array $before, array &$audits ): void
    {
        $details = OrderDetails::where( 'order_id', $order->id )->get();

        if ( $details->isNotEmpty() ) {
            $productAmount = round( (float) $details->sum( 'sub_total' ), 2 );
            $qty           = (int) $details->sum( 'sub_qty' );
            $order->product_amount = $productAmount;
            $order->qty            = $qty;
        }

        $productAmount = round( (float) ( $order->product_amount ?? 0 ), 2 );
        $delivery      = round( (float) ( $order->delivery_charge ?? 0 ), 2 );
        $discount      = round( (float) ( $order->sale_discount ?? 0 ), 2 );
        $paid          = round( (float) ( $order->paid_amount ?? 0 ), 2 );
        $advance       = round( (float) ( $order->totaladvancepayment ?? 0 ), 2 );

        if ( $discount > ( $productAmount + $delivery ) ) {
            throw new RuntimeException( 'Discount cannot exceed product amount plus delivery charge.' );
        }

        $due = self::calculateDueAmount( $productAmount, $delivery, $discount, $paid, $advance );

        if ( abs( (float) ( $before['due_amount'] ?? 0 ) - $due ) > 0.00001 ) {
            $audits[] = $this->auditDraft(
                'due_amount_changed',
                'due_amount',
                $before['due_amount'] ?? 0,
                $due
            );
        }

        if ( abs( (float) ( $before['product_amount'] ?? 0 ) - $productAmount ) > 0.00001
            && ! $this->auditsContainField( $audits, 'quantity' )
            && ! $this->auditsContainAction( $audits, 'product_added' )
            && ! $this->auditsContainAction( $audits, 'product_removed' )
        ) {
            $audits[] = $this->auditDraft(
                'product_amount_changed',
                'product_amount',
                $before['product_amount'] ?? 0,
                $productAmount
            );
        }

        $order->due_amount = $due;
    }

    private function syncCourierRecipientSnapshot( Order $order ): void
    {
        $row = OrderDeliveryToCourier::where( 'order_id', $order->id )->first();
        if ( ! $row ) {
            return;
        }

        $row->recipient_name    = $order->name;
        $row->recipient_phone   = $order->phone;
        $row->recipient_address = $order->address;
        $row->amount_to_collect = $order->due_amount;
        $row->save();
    }

    private function isDirectStyle( Order $order ): bool
    {
        return ( $order->order_media ?? null ) === 'Direct'
            || OrderDetails::where( 'order_id', $order->id )->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotOrder( Order $order ): array
    {
        return [
            'name'                 => $order->name,
            'phone'                => $order->phone,
            'email'                => $order->email,
            'city'                 => $order->city,
            'address'              => $order->address,
            'product_amount'       => (float) ( $order->product_amount ?? 0 ),
            'delivery_charge'      => (float) ( $order->delivery_charge ?? 0 ),
            'sale_discount'        => (float) ( $order->sale_discount ?? 0 ),
            'paid_amount'          => (float) ( $order->paid_amount ?? 0 ),
            'due_amount'           => (float) ( $order->due_amount ?? 0 ),
            'totaladvancepayment'  => (float) ( $order->totaladvancepayment ?? 0 ),
            'qty'                  => (int) ( $order->qty ?? 0 ),
        ];
    }

    /**
     * @return array<string, float|int>
     */
    private function snapshotTotals( Order $order ): array
    {
        $product = (float) ( $order->product_amount ?? 0 );
        $delivery = (float) ( $order->delivery_charge ?? 0 );
        $discount = (float) ( $order->sale_discount ?? 0 );
        $paid = (float) ( $order->paid_amount ?? 0 );
        $advance = (float) ( $order->totaladvancepayment ?? 0 );

        return [
            'product_amount'      => $product,
            'delivery_charge'     => $delivery,
            'sale_discount'       => $discount,
            'paid_amount'         => $paid,
            'totaladvancepayment' => $advance,
            'due_amount'          => self::calculateDueAmount( $product, $delivery, $discount, $paid, $advance ),
            'qty'                 => (int) ( $order->qty ?? 0 ),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array{action: string, field: string, old_value: mixed, new_value: mixed, metadata: ?array}
     */
    private function auditDraft(
        string $action,
        string $field,
        mixed $oldValue,
        mixed $newValue,
        ?array $metadata = null
    ): array {
        return [
            'action'    => $action,
            'field'     => $field,
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'metadata'  => $metadata,
        ];
    }

    private function stringifyAuditValue( mixed $value ): ?string
    {
        if ( $value === null ) {
            return null;
        }

        if ( is_bool( $value ) ) {
            return $value ? '1' : '0';
        }

        if ( is_array( $value ) ) {
            return json_encode( $value );
        }

        return (string) $value;
    }

    /**
     * @param  array<int, array<string, mixed>>  $audits
     */
    private function auditsContainField( array $audits, string $field ): bool
    {
        foreach ( $audits as $audit ) {
            if ( ( $audit['field'] ?? null ) === $field ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $audits
     */
    private function auditsContainAction( array $audits, string $action ): bool
    {
        foreach ( $audits as $audit ) {
            if ( ( $audit['action'] ?? null ) === $action ) {
                return true;
            }
        }

        return false;
    }
}

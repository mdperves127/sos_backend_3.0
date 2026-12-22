<?php

namespace App\Services;

use App\Models\DropshipperProductAssignment;
use App\Models\Order;
use App\Models\PendingBalance;
use App\Models\ProductDetails;
use App\Models\Tenant;
use App\Models\TenantOrderReview;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class TenantReputationService
{
    public const DELIVERED_STATUSES = ['delivered', 'completed', 'received'];

    public static function ensureReviewsTable(): void
    {
        if ( Schema::connection( 'mysql' )->hasTable( 'tenant_order_reviews' ) ) {
            return;
        }

        Schema::connection( 'mysql' )->create( 'tenant_order_reviews', function ( Blueprint $table ) {
            $table->id();
            $table->string( 'merchant_tenant_id' );
            $table->string( 'dropshipper_tenant_id' );
            $table->unsignedBigInteger( 'order_row_id' );
            $table->string( 'order_id' );
            $table->string( 'reviewer_tenant_id' );
            $table->string( 'reviewed_tenant_id' );
            $table->string( 'reviewer_role', 20 );
            $table->decimal( 'rating', 3, 2 );
            $table->unsignedTinyInteger( 'product_quality' )->nullable();
            $table->unsignedTinyInteger( 'shipping_processing' )->nullable();
            $table->unsignedTinyInteger( 'payment_reliability' )->nullable();
            $table->unsignedTinyInteger( 'customer_handling' )->nullable();
            $table->unsignedTinyInteger( 'order_quality' )->nullable();
            $table->text( 'comment' )->nullable();
            $table->timestamps();
            $table->unique(
                ['merchant_tenant_id', 'order_row_id', 'reviewer_tenant_id'],
                'tenant_order_reviews_once'
            );
        } );
    }

    public static function currentTenant(): ?Tenant
    {
        if ( ! function_exists( 'tenant' ) || ! tenant() ) {
            return null;
        }

        return Tenant::on( 'mysql' )->find( tenant()->id );
    }

    public static function profile( Tenant $tenant ): array
    {
        self::ensureReviewsTable();

        $orders = self::ordersFor( $tenant );
        $reviews = TenantOrderReview::query()
            ->where( 'reviewed_tenant_id', $tenant->id )
            ->latest()
            ->get();

        $total = $orders->count();
        $delivered = $orders->filter( fn ( $order ) => self::isDelivered( $order->status ?? null ) )->count();
        $closed = $orders->filter( fn ( $order ) => in_array( strtolower( (string) ( $order->status ?? '' ) ), ['cancel', 'cancelled', 'return'], true ) )->count();

        $payload = [
            'tenant' => self::tenantCard( $tenant ),
            'overall_rating' => self::average( $reviews->pluck( 'rating' ) ),
            'review_count' => $reviews->count(),
            'account_age' => self::accountAge( $tenant ),
            'verified' => ( $tenant->status ?? '' ) === 'active',
            'verification_status' => $tenant->status ?: 'pending',
            'total_orders' => $total,
            'successful_rate' => self::rate( $delivered, $total ),
            'return_cancel_rate' => self::rate( $closed, $total ),
            'delivered_orders' => $delivered,
            'return_cancel_orders' => $closed,
            'partners' => self::partners( $tenant, $orders ),
        ];

        if ( ( $tenant->type ?? '' ) === 'merchant' ) {
            $payload['total_dropshippers'] = self::merchantDropshipperCount( $tenant, $orders );
            $payload['total_dropshipping_orders'] = $total;
            $payload['product_quality_rating'] = self::average( $reviews->pluck( 'product_quality' ) );
            $payload['shipping_processing_rating'] = self::average( $reviews->pluck( 'shipping_processing' ) );
            $payload['payment_reliability_rating'] = self::average( $reviews->pluck( 'payment_reliability' ) );
            $payload['payout_reliability_rate'] = self::merchantPayoutRate( $tenant, $orders );
        } else {
            $payload['customer_handling_rating'] = self::average( $reviews->pluck( 'customer_handling' ) );
        }

        return $payload;
    }

    public static function reviews( string $reviewedTenantId, int $page = 1, int $perPage = 10 ): array
    {
        self::ensureReviewsTable();

        $query = TenantOrderReview::query()
            ->where( 'reviewed_tenant_id', $reviewedTenantId )
            ->latest();

        $total = ( clone $query )->count();
        $rows = $query->forPage( max( 1, $page ), $perPage )->get();
        $tenants = self::tenantMap( $rows->pluck( 'reviewer_tenant_id' )->merge( $rows->pluck( 'reviewed_tenant_id' ) )->unique()->all() );

        return self::paginate(
            $rows->map( fn ( TenantOrderReview $review ) => self::reviewPayload( $review, $tenants ) )->values(),
            $page,
            $perPage,
            $total
        );
    }

    public static function orderReviews( Tenant $tenant, string $status, int $page, int $perPage, string $search = '' ): array
    {
        self::ensureReviewsTable();

        $orders = self::ordersFor( $tenant )
            ->filter( fn ( $order ) => self::isDelivered( $order->status ?? null ) )
            ->filter( function ( $order ) use ( $search ) {
                if ( $search === '' ) {
                    return true;
                }
                $haystack = strtolower( (string) ( $order->order_id ?? '' ) . ' ' . (string) ( $order->name ?? '' ) );

                return str_contains( $haystack, strtolower( $search ) );
            } )
            ->values();

        $reviews = TenantOrderReview::query()
            ->where( 'reviewer_tenant_id', $tenant->id )
            ->get()
            ->keyBy( fn ( TenantOrderReview $review ) => $review->merchant_tenant_id . ':' . $review->order_row_id );

        $mapped = $orders->map( function ( $order ) use ( $tenant, $reviews ) {
            $merchantId = self::merchantIdFor( $tenant, $order );
            $dropshipperId = self::dropshipperIdFor( $tenant, $order );
            $key = $merchantId . ':' . (int) $order->id;
            $review = $reviews->get( $key );
            $partnerId = ( $tenant->type ?? '' ) === 'merchant' ? $dropshipperId : $merchantId;
            $partner = $partnerId ? Tenant::on( 'mysql' )->find( $partnerId ) : null;

            return [
                'order_row_id' => (int) $order->id,
                'order_id' => (string) ( $order->order_id ?? $order->id ),
                'merchant_tenant_id' => $merchantId,
                'dropshipper_tenant_id' => $dropshipperId,
                'partner' => $partner ? self::tenantCard( $partner ) : null,
                'customer_name' => $order->name ?? null,
                'status' => $order->status ?? null,
                'delivered_at' => $order->updated_at ?? $order->created_at ?? null,
                'review_status' => $review ? 'reviewed' : 'pending',
                'review' => $review ? self::reviewPayload( $review, self::tenantMap( [$tenant->id, $partnerId] ) ) : null,
                'can_review' => ! $review && $partnerId,
            ];
        } );

        if ( $status === 'pending' || $status === 'reviewed' ) {
            $mapped = $mapped->filter( fn ( $row ) => $row['review_status'] === $status )->values();
        } else {
            $mapped = $mapped->values();
        }

        $total = $mapped->count();
        $slice = $mapped->slice( ( max( 1, $page ) - 1 ) * $perPage, $perPage )->values();

        return self::paginate( $slice, $page, $perPage, $total );
    }

    public static function submit( Tenant $reviewer, array $input ): TenantOrderReview
    {
        self::ensureReviewsTable();

        $orderRowId = (int) ( $input['order_row_id'] ?? 0 );
        $merchantId = (string) ( $input['merchant_tenant_id'] ?? '' );
        if ( ( $reviewer->type ?? '' ) === 'merchant' ) {
            $merchantId = (string) $reviewer->id;
        }

        if ( $orderRowId <= 0 || $merchantId === '' ) {
            throw ValidationException::withMessages( [
                'order_row_id' => 'A delivered order is required.',
            ] );
        }

        $order = self::findOrder( $merchantId, $orderRowId );
        if ( ! $order ) {
            throw ValidationException::withMessages( [
                'order_row_id' => 'Order was not found.',
            ] );
        }

        if ( ! self::isDelivered( $order->status ?? null ) ) {
            throw ValidationException::withMessages( [
                'order_row_id' => 'Only delivered orders can be reviewed.',
            ] );
        }

        $dropshipperId = (string) ( $order->tenant_id ?? '' );
        $dropshipper = $dropshipperId !== '' ? Tenant::on( 'mysql' )->find( $dropshipperId ) : null;
        if ( ! $dropshipper || ( $dropshipper->type ?? '' ) !== 'dropshipper' ) {
            throw ValidationException::withMessages( [
                'order_row_id' => 'This order is not a dropshipper order.',
            ] );
        }

        $involved = (string) $reviewer->id === $merchantId || (string) $reviewer->id === $dropshipperId;
        if ( ! $involved ) {
            throw ValidationException::withMessages( [
                'order_row_id' => 'Only the merchant and dropshipper on this order can review it.',
            ] );
        }

        $reviewedId = (string) $reviewer->id === $merchantId ? $dropshipperId : $merchantId;
        $reviewingMerchant = $reviewedId === $merchantId;
        $fields = $reviewingMerchant
            ? ['product_quality', 'shipping_processing', 'payment_reliability']
            : ['customer_handling'];

        $scores = [];
        foreach ( $fields as $field ) {
            $value = (int) ( $input[$field] ?? 0 );
            if ( $value < 1 || $value > 5 ) {
                throw ValidationException::withMessages( [
                    $field => 'Choose a rating from 1 to 5 for ' . str_replace( '_', ' ', $field ) . '.',
                ] );
            }
            $scores[$field] = $value;
        }

        // Overall rating is the average of the individual ratings.
        $rating = round( array_sum( $scores ) / count( $scores ), 2 );

        $exists = TenantOrderReview::query()
            ->where( 'merchant_tenant_id', $merchantId )
            ->where( 'order_row_id', $orderRowId )
            ->where( 'reviewer_tenant_id', $reviewer->id )
            ->exists();
        if ( $exists ) {
            throw ValidationException::withMessages( [
                'order_row_id' => 'This order has already been reviewed.',
            ] );
        }

        return TenantOrderReview::query()->create( [
            'merchant_tenant_id' => $merchantId,
            'dropshipper_tenant_id' => $dropshipperId,
            'order_row_id' => $orderRowId,
            'order_id' => (string) ( $order->order_id ?? $orderRowId ),
            'reviewer_tenant_id' => (string) $reviewer->id,
            'reviewed_tenant_id' => $reviewedId,
            'reviewer_role' => (string) ( $reviewer->type ?? '' ),
            'rating' => $rating,
            'product_quality' => $scores['product_quality'] ?? null,
            'shipping_processing' => $scores['shipping_processing'] ?? null,
            'payment_reliability' => $scores['payment_reliability'] ?? null,
            'customer_handling' => $scores['customer_handling'] ?? null,
            'order_quality' => null,
            'comment' => self::comment( $input['comment'] ?? null ),
        ] );
    }

    public static function canViewPartner( Tenant $viewer, Tenant $target ): bool
    {
        if ( (string) $viewer->id === (string) $target->id ) {
            return true;
        }

        if ( ( $viewer->type ?? '' ) === ( $target->type ?? '' ) ) {
            return false;
        }

        $merchant = ( $viewer->type ?? '' ) === 'merchant' ? $viewer : $target;
        $dropshipper = ( $viewer->type ?? '' ) === 'dropshipper' ? $viewer : $target;
        if ( ( $merchant->type ?? '' ) !== 'merchant' || ( $dropshipper->type ?? '' ) !== 'dropshipper' ) {
            return false;
        }

        $orders = CrossTenantQueryService::queryTenant(
            $merchant,
            Order::class,
            fn ( $query ) => $query->where( 'tenant_id', $dropshipper->id )
        );
        if ( $orders->isNotEmpty() ) {
            return true;
        }

        try {
            $assigned = CrossTenantQueryService::queryTenant(
                $merchant,
                DropshipperProductAssignment::class,
                fn ( $query ) => $query->where( 'dropshipper_tenant_id', $dropshipper->id )
            );
            if ( $assigned->isNotEmpty() ) {
                return true;
            }
        } catch ( \Throwable $e ) {
            // Assignment table exists only on merchant databases.
        }

        try {
            $listing = CrossTenantQueryService::queryTenant(
                $dropshipper,
                ProductDetails::class,
                fn ( $query ) => $query->where( 'tenant_id', $merchant->id )
            );

            return $listing->isNotEmpty();
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    private static function ordersFor( Tenant $tenant ): Collection
    {
        if ( ( $tenant->type ?? '' ) === 'merchant' ) {
            $dropshipperIds = Tenant::on( 'mysql' )->where( 'type', 'dropshipper' )->pluck( 'id' )->map( fn ( $id ) => (string) $id )->all();
            if ( $dropshipperIds === [] ) {
                return collect();
            }

            return CrossTenantQueryService::queryTenant(
                $tenant,
                Order::class,
                fn ( $query ) => $query->whereIn( 'tenant_id', $dropshipperIds )->orderByDesc( 'created_at' )
            )->map( function ( $order ) use ( $tenant ) {
                $order->merchant_tenant_id = (string) $tenant->id;
                $order->dropshipper_tenant_id = (string) ( $order->tenant_id ?? '' );

                return $order;
            } );
        }

        return CrossTenantQueryService::queryAllTenants(
            Order::class,
            fn ( $query ) => $query->where( 'tenant_id', $tenant->id )->orderByDesc( 'created_at' )
        )->map( function ( $order ) use ( $tenant ) {
            // queryAllTenants overwrites tenant_id with the merchant that owns the order row.
            $order->merchant_tenant_id = (string) ( $order->tenant_id ?? '' );
            $order->dropshipper_tenant_id = (string) $tenant->id;

            return $order;
        } );
    }

    private static function findOrder( string $merchantId, int $orderRowId ): ?object
    {
        $merchant = Tenant::on( 'mysql' )->find( $merchantId );
        if ( ! $merchant ) {
            return null;
        }

        return CrossTenantQueryService::queryTenant(
            $merchant,
            Order::class,
            fn ( $query ) => $query->where( 'id', $orderRowId )
        )->first();
    }

    private static function merchantIdFor( Tenant $tenant, object $order ): string
    {
        if ( ( $tenant->type ?? '' ) === 'merchant' ) {
            return (string) $tenant->id;
        }

        return (string) ( $order->merchant_tenant_id ?? $order->tenant_id ?? '' );
    }

    private static function dropshipperIdFor( Tenant $tenant, object $order ): string
    {
        if ( ( $tenant->type ?? '' ) === 'dropshipper' ) {
            return (string) $tenant->id;
        }

        return (string) ( $order->dropshipper_tenant_id ?? $order->tenant_id ?? '' );
    }

    private static function partners( Tenant $tenant, Collection $orders ): array
    {
        $ids = $orders->map( function ( $order ) use ( $tenant ) {
            return ( $tenant->type ?? '' ) === 'merchant'
                ? (string) ( $order->dropshipper_tenant_id ?? $order->tenant_id ?? '' )
                : (string) ( $order->merchant_tenant_id ?? $order->tenant_id ?? '' );
        } )->filter()->unique()->values();

        $ratings = TenantOrderReview::query()
            ->whereIn( 'reviewed_tenant_id', $ids->all() )
            ->selectRaw( 'reviewed_tenant_id, AVG(rating) as avg_rating, COUNT(*) as review_count' )
            ->groupBy( 'reviewed_tenant_id' )
            ->get()
            ->keyBy( 'reviewed_tenant_id' );

        return self::tenantMap( $ids->all() )->map( function ( Tenant $partner ) use ( $ratings ) {
            $rating = $ratings->get( (string) $partner->id );

            return self::tenantCard( $partner ) + [
                'overall_rating' => $rating ? round( (float) $rating->avg_rating, 1 ) : 0,
                'review_count' => $rating ? (int) $rating->review_count : 0,
            ];
        } )->values()->all();
    }

    private static function merchantDropshipperCount( Tenant $merchant, Collection $orders ): int
    {
        $ids = $orders->pluck( 'dropshipper_tenant_id' )->filter()->unique();

        try {
            $assigned = CrossTenantQueryService::queryTenant(
                $merchant,
                DropshipperProductAssignment::class,
                fn ( $query ) => $query->where( 'status', 'active' )
            )->pluck( 'dropshipper_tenant_id' );
            $ids = $ids->merge( $assigned )->filter()->unique();
        } catch ( \Throwable $e ) {
            // Keep order-based partners when assignments are unavailable.
        }

        return $ids->count();
    }

    private static function merchantPayoutRate( Tenant $merchant, Collection $orders ): float
    {
        $commissionOrders = $orders->filter( function ( $order ) {
            return self::isDelivered( $order->status ?? null ) && (float) ( $order->afi_amount ?? 0 ) > 0;
        } );
        if ( $commissionOrders->isEmpty() ) {
            return 0;
        }

        try {
            $pending = CrossTenantQueryService::queryTenant(
                $merchant,
                PendingBalance::class,
                fn ( $query ) => $query->whereIn( 'order_id', $commissionOrders->pluck( 'id' )->all() )
            )->keyBy( 'order_id' );
        } catch ( \Throwable $e ) {
            return 0;
        }

        $paid = $commissionOrders->filter( function ( $order ) use ( $pending ) {
            $row = $pending->get( $order->id );

            return $row && ( $row->status ?? '' ) === 'success';
        } )->count();

        return self::rate( $paid, $commissionOrders->count() );
    }

    private static function tenantCard( Tenant $tenant ): array
    {
        return [
            'id' => (string) $tenant->id,
            'type' => $tenant->type,
            'name' => $tenant->company_name ?: $tenant->owner_name,
            'owner_name' => $tenant->owner_name,
            'email' => $tenant->email,
            'phone' => $tenant->phone,
            'address' => $tenant->address,
            'image' => $tenant->image,
            'status' => $tenant->status,
            'verified' => ( $tenant->status ?? '' ) === 'active',
            'created_at' => optional( $tenant->created_at )->toDateTimeString(),
        ];
    }

    private static function reviewPayload( TenantOrderReview $review, Collection $tenants ): array
    {
        $reviewer = $tenants->get( (string) $review->reviewer_tenant_id );
        $reviewed = $tenants->get( (string) $review->reviewed_tenant_id );

        return [
            'id' => $review->id,
            'order_id' => $review->order_id,
            'order_row_id' => $review->order_row_id,
            'merchant_tenant_id' => $review->merchant_tenant_id,
            'dropshipper_tenant_id' => $review->dropshipper_tenant_id,
            'rating' => round( (float) $review->rating, 1 ),
            'product_quality' => $review->product_quality,
            'shipping_processing' => $review->shipping_processing,
            'payment_reliability' => $review->payment_reliability,
            'customer_handling' => $review->customer_handling,
            'order_quality' => $review->order_quality,
            'comment' => $review->comment,
            'created_at' => optional( $review->created_at )->toDateTimeString(),
            'reviewer' => $reviewer ? self::tenantCard( $reviewer ) : [
                'id' => $review->reviewer_tenant_id,
                'name' => 'Reviewer',
                'type' => $review->reviewer_role,
            ],
            'reviewed' => $reviewed ? self::tenantCard( $reviewed ) : [
                'id' => $review->reviewed_tenant_id,
                'name' => 'Partner',
            ],
        ];
    }

    private static function tenantMap( array $ids ): Collection
    {
        $ids = array_values( array_filter( array_map( 'strval', $ids ) ) );
        if ( $ids === [] ) {
            return collect();
        }

        return Tenant::on( 'mysql' )->whereIn( 'id', $ids )->get()->keyBy( fn ( Tenant $tenant ) => (string) $tenant->id );
    }

    private static function paginate( Collection $rows, int $page, int $perPage, int $total ): array
    {
        $page = max( 1, $page );
        $last = max( 1, (int) ceil( $total / max( 1, $perPage ) ) );

        return [
            'data' => $rows->values()->all(),
            'current_page' => $page,
            'last_page' => $last,
            'per_page' => $perPage,
            'total' => $total,
            'from' => $total === 0 ? 0 : ( ( $page - 1 ) * $perPage ) + 1,
            'to' => min( $total, $page * $perPage ),
            'first_page_url' => '',
            'last_page_url' => '',
            'next_page_url' => $page < $last ? '' : null,
            'prev_page_url' => null,
            'path' => '',
            'links' => [],
        ];
    }

    private static function accountAge( Tenant $tenant ): array
    {
        $created = $tenant->created_at;
        if ( ! $created ) {
            return ['label' => 'Unknown', 'days' => 0, 'since' => null];
        }

        $days = $created->diffInDays( now() );
        $label = $days < 30
            ? $days . ' days'
            : ( $days < 365 ? floor( $days / 30 ) . ' months' : floor( $days / 365 ) . ' years' );

        return [
            'label' => $label,
            'days' => $days,
            'since' => $created->toDateString(),
        ];
    }

    private static function average( $values ): float
    {
        $numbers = collect( $values )->filter( fn ( $value ) => $value !== null && $value !== '' )->map( fn ( $value ) => (float) $value );
        if ( $numbers->isEmpty() ) {
            return 0;
        }

        return round( $numbers->avg(), 1 );
    }

    private static function rate( int $part, int $total ): float
    {
        if ( $total <= 0 ) {
            return 0;
        }

        return round( ( $part / $total ) * 100, 1 );
    }

    public static function isDelivered( mixed $status ): bool
    {
        return in_array( strtolower( (string) $status ), self::DELIVERED_STATUSES, true );
    }

    private static function comment( mixed $value ): ?string
    {
        $comment = is_string( $value ) ? trim( $value ) : '';

        return $comment !== '' ? mb_substr( $comment, 0, 1000 ) : null;
    }
}

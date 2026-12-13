<?php

namespace App\Services;

use App\Models\AdminDeliveryCharge;
use App\Models\DeliveryCharge;
use Illuminate\Support\Collection;

/**
 * Storefront delivery charges.
 * Dropshipper storefront and dropshipper checkout use admin rates.
 * Merchant storefront uses that merchant's own delivery charges.
 */
class DeliveryChargeCatalog {

    public static function isDropshipperStorefront(): bool {
        return function_exists( 'tenant' ) && tenant() && ( tenant()->type ?? null ) === 'dropshipper';
    }

    /**
     * @return Collection<int, object>
     */
    public static function listForStorefront(): Collection {
        if ( self::isDropshipperStorefront() ) {
            return self::adminCharges( true );
        }

        return DeliveryCharge::query()
            ->latest()
            ->select( 'id', 'area', 'charge', 'status' )
            ->get();
    }

    /**
     * @return Collection<int, object>
     */
    public static function adminCharges( bool $activeOnly = false ): Collection {
        $query = AdminDeliveryCharge::query()->latest()->select( 'id', 'area', 'charge', 'status' );

        if ( $activeOnly ) {
            $query->where( 'status', 'active' );
        }

        return $query->get();
    }

    public static function findActiveAdmin( int $id ): ?AdminDeliveryCharge {
        if ( $id <= 0 ) {
            return null;
        }

        return AdminDeliveryCharge::query()
            ->where( 'id', $id )
            ->where( 'status', 'active' )
            ->first();
    }
}

<?php

namespace App\Services;

use App\Models\Tenant;
use InvalidArgumentException;
use RuntimeException;

/**
 * Generates the unique public store code stored in tenants.store_id:
 * a type prefix followed by four digits.
 *
 *   merchant    -> m1234
 *   dropshipper -> d1234
 *
 * This is separate from tenants.id (the tenant key), which is unchanged.
 */
class StoreIdGenerator
{
    public const DIGITS = 4;

    private const MAX_ATTEMPTS = 50;

    private const PREFIXES = [
        'merchant'    => 'm',
        'dropshipper' => 'd',
    ];

    public static function forType( string $type ): string {
        $prefix = self::PREFIXES[strtolower( trim( $type ) )] ?? null;

        if ( $prefix === null ) {
            throw new InvalidArgumentException( 'Cannot generate a store ID for tenant type "' . $type . '".' );
        }

        $min = (int) str_pad( '1', self::DIGITS, '0' );
        $max = (int) str_repeat( '9', self::DIGITS );

        for ( $attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++ ) {
            $storeId = $prefix . random_int( $min, $max );

            if ( ! static::isTaken( $storeId ) ) {
                return $storeId;
            }
        }

        // Random picks keep missing: the range is crowded, so choose from what is actually left.
        $used = Tenant::on( 'mysql' )->withTrashed()
            ->where( 'store_id', 'like', $prefix . '%' )
            ->pluck( 'store_id' )
            ->flip();

        $free = [];
        for ( $n = $min; $n <= $max; $n++ ) {
            if ( ! isset( $used[$prefix . $n] ) ) {
                $free[] = $prefix . $n;
            }
        }

        if ( $free === [] ) {
            throw new RuntimeException( 'No store IDs are left for tenant type "' . $type . '".' );
        }

        return $free[array_rand( $free )];
    }

    /**
     * Soft-deleted tenants keep their store_id reserved.
     */
    public static function isTaken( string $storeId ): bool {
        return Tenant::on( 'mysql' )->withTrashed()->where( 'store_id', $storeId )->exists();
    }
}

<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Stancl\Tenancy\Contracts\UniqueIdentifierGenerator;

/**
 * Generates unique store IDs for new tenants: a type prefix followed by four digits.
 *
 *   merchant    -> m1234
 *   dropshipper -> d1234
 *
 * The ID becomes the tenant primary key and part of the tenant database name,
 * so it is checked against central tenants (including soft-deleted rows) and
 * against existing databases before it is returned.
 */
class CustomIdGenerator implements UniqueIdentifierGenerator
{
    public const DIGITS = 4;

    private const MAX_ATTEMPTS = 50;

    private const PREFIXES = [
        'merchant'    => 'm',
        'dropshipper' => 'd',
    ];

    /**
     * Stancl hook: called when a tenant is created without an explicit id.
     *
     * @param  mixed  $resource  Tenant being created (its `type` decides the prefix)
     */
    public static function generate( $resource ): string {
        $type = is_object( $resource ) ? ( $resource->type ?? null ) : $resource;

        return static::forType( (string) $type );
    }

    public static function forType( string $type ): string {
        $prefix = self::PREFIXES[strtolower( trim( $type ) )] ?? null;

        if ( $prefix === null ) {
            throw new InvalidArgumentException( 'Cannot generate a store ID for tenant type "' . $type . '".' );
        }

        $min = (int) str_pad( '1', self::DIGITS, '0' );
        $max = (int) str_repeat( '9', self::DIGITS );

        for ( $attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++ ) {
            $id = $prefix . random_int( $min, $max );

            if ( ! static::isTaken( $id ) ) {
                return $id;
            }
        }

        // Random picks keep missing: the range is crowded, so choose from what is actually left.
        $used = Tenant::on( 'mysql' )->withTrashed()
            ->where( 'id', 'like', $prefix . '%' )
            ->pluck( 'id' )
            ->flip();

        $free = [];
        for ( $n = $min; $n <= $max; $n++ ) {
            if ( ! isset( $used[$prefix . $n] ) ) {
                $free[] = $prefix . $n;
            }
        }

        shuffle( $free );

        foreach ( $free as $id ) {
            if ( ! static::databaseExists( $id ) ) {
                return $id;
            }
        }

        throw new RuntimeException( 'No store IDs are left for tenant type "' . $type . '".' );
    }

    public static function isTaken( string $id ): bool {
        if ( Tenant::on( 'mysql' )->withTrashed()->where( 'id', $id )->exists() ) {
            return true;
        }

        return static::databaseExists( $id );
    }

    /**
     * Guard against a leftover tenant database that has no tenants row.
     */
    private static function databaseExists( string $id ): bool {
        $database = (string) config( 'tenancy.database.prefix' ) . $id . (string) config( 'tenancy.database.suffix' );

        try {
            return DB::connection( 'mysql' )
                ->table( 'information_schema.schemata' )
                ->where( 'schema_name', $database )
                ->exists();
        } catch ( \Throwable $e ) {
            // No access to information_schema (e.g. restricted cPanel user): rely on the tenants table.
            return false;
        }
    }
}

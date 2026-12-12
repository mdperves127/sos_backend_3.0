<?php

namespace App\Services\Fraud;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aggregate order history for one phone on the current tenant connection only.
 */
class FraudHistoryRepository
{
    public function __construct( private PhoneNumberNormalizer $normalizer )
    {
    }

    /**
     * @return array{
     *     total_orders: int,
     *     delivered: int,
     *     cancelled: int,
     *     returned: int,
     *     failed: int,
     *     cod_failed: int
     * }
     */
    public function summarize( string $normalizedPhone ): array
    {
        $empty = [
            'total_orders' => 0,
            'delivered'    => 0,
            'cancelled'    => 0,
            'returned'     => 0,
            'failed'       => 0,
            'cod_failed'   => 0,
        ];

        $connection = DB::getDefaultConnection();
        if ( ! Schema::connection( $connection )->hasTable( 'orders' ) ) {
            return $empty;
        }

        $hasPaymentType = Schema::connection( $connection )->hasColumn( 'orders', 'payment_type' );
        $candidates     = $this->normalizer->lookupCandidates( $normalizedPhone );
        $intl           = '88' . $normalizedPhone;
        $digitsExpr     = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone,'+',''),' ',''),'-',''),'(',''),')','')";

        $codFailedSql = $hasPaymentType
            ? "SUM(CASE WHEN (payment_type IS NULL OR payment_type = '' OR LOWER(payment_type) IN ('cod','cash')) AND status IN ('cancel','return') THEN 1 ELSE 0 END)"
            : "SUM(CASE WHEN status IN ('cancel','return') THEN 1 ELSE 0 END)";

        $row = DB::connection( $connection )
            ->table( 'orders' )
            ->where( function ( $query ) use ( $candidates, $digitsExpr, $normalizedPhone, $intl ) {
                $query->whereIn( 'phone', $candidates )
                    ->orWhereRaw( "{$digitsExpr} in (?, ?)", [ $normalizedPhone, $intl ] );
            } )
            ->selectRaw( "
                COUNT(*) as total_orders,
                SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered,
                SUM(CASE WHEN status = 'cancel' THEN 1 ELSE 0 END) as cancelled,
                SUM(CASE WHEN status = 'return' THEN 1 ELSE 0 END) as returned,
                SUM(CASE WHEN status = 'return' THEN 1 ELSE 0 END) as failed,
                {$codFailedSql} as cod_failed
            " )
            ->first();

        if ( ! $row ) {
            return $empty;
        }

        return [
            'total_orders' => (int) ( $row->total_orders ?? 0 ),
            'delivered'    => (int) ( $row->delivered ?? 0 ),
            'cancelled'    => (int) ( $row->cancelled ?? 0 ),
            'returned'     => (int) ( $row->returned ?? 0 ),
            'failed'       => (int) ( $row->failed ?? 0 ),
            'cod_failed'   => (int) ( $row->cod_failed ?? 0 ),
        ];
    }
}

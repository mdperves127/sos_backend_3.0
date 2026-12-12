<?php

namespace App\Services\Fraud;

/**
 * Maps local detection results onto the existing public fraud-check schema.
 */
class FraudResponseFormatter
{
    /**
     * @param  array{total_orders:int,delivered:int,cancelled:int}  $history
     * @param  array{risk:string,success_rate:float|null}  $scored
     * @return array{
     *     phone: string,
     *     total_orders: int,
     *     delivered: int,
     *     cancelled: int,
     *     success_rate: float|null,
     *     risk: string
     * }
     */
    public function format( string $phone, array $history, array $scored ): array
    {
        $total = (int) ( $history['total_orders'] ?? 0 );

        if ( $total === 0 ) {
            return [
                'phone'         => $phone,
                'total_orders'  => 0,
                'delivered'     => 0,
                'cancelled'     => 0,
                'success_rate'  => null,
                'risk'          => 'unknown',
            ];
        }

        return [
            'phone'         => $phone,
            'total_orders'  => $total,
            'delivered'     => (int) ( $history['delivered'] ?? 0 ),
            'cancelled'     => (int) ( $history['cancelled'] ?? 0 ),
            'success_rate'  => $scored['success_rate'],
            'risk'          => $scored['risk'],
        ];
    }

    /**
     * Public response keys and types used by the existing fraud-check API.
     *
     * @return array<string, string>
     */
    public static function schema(): array
    {
        return [
            'phone'         => 'string',
            'total_orders'  => 'integer|null',
            'delivered'     => 'integer|null',
            'cancelled'     => 'integer|null',
            'success_rate'  => 'float|null',
            'risk'          => 'string|null',
        ];
    }
}

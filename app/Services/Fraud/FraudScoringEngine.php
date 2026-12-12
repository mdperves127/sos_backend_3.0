<?php

namespace App\Services\Fraud;

class FraudScoringEngine
{
    public function __construct( private FraudRiskCalculator $riskCalculator )
    {
    }

    /**
     * @param  array{total_orders:int,delivered:int,cancelled:int,returned:int,failed:int,cod_failed:int}  $history
     * @return array{
     *     score: int|null,
     *     risk: string,
     *     success_rate: float|null,
     *     cancel_rate: float|null,
     *     return_rate: float|null
     * }
     */
    public function score( array $history ): array
    {
        $total = (int) ( $history['total_orders'] ?? 0 );

        if ( $total <= 0 ) {
            return [
                'score'        => null,
                'risk'         => 'unknown',
                'success_rate' => null,
                'cancel_rate'  => null,
                'return_rate'  => null,
            ];
        }

        $delivered  = (int) ( $history['delivered'] ?? 0 );
        $cancelled  = (int) ( $history['cancelled'] ?? 0 );
        $returned   = (int) ( $history['returned'] ?? 0 );
        $failed     = (int) ( $history['failed'] ?? 0 );
        $codFailed  = (int) ( $history['cod_failed'] ?? 0 );

        $successRate = round( ( $delivered / $total ) * 100, 2 );
        $cancelRate  = round( ( $cancelled / $total ) * 100, 2 );
        $returnRate  = round( ( $returned / $total ) * 100, 2 );

        $rules = config( 'fraud.score', [] );
        $score = 0;

        if ( $cancelled >= (int) ( $rules['cancel_count_threshold'] ?? 2 ) ) {
            $score += (int) ( $rules['cancel_count_points'] ?? 18 );
        }
        if ( $cancelled >= (int) ( $rules['cancel_repeat_threshold'] ?? 4 ) ) {
            $score += (int) ( $rules['cancel_repeat_points'] ?? 22 );
        }
        if ( $cancelRate >= (float) ( $rules['cancel_rate_threshold'] ?? 40 ) ) {
            $score += (int) ( $rules['cancel_rate_points'] ?? 16 );
        }

        if ( $returned >= (int) ( $rules['return_count_threshold'] ?? 2 ) ) {
            $score += (int) ( $rules['return_count_points'] ?? 18 );
        }
        if ( $returnRate >= (float) ( $rules['return_rate_threshold'] ?? 30 ) ) {
            $score += (int) ( $rules['return_rate_points'] ?? 20 );
        }

        if ( $failed >= (int) ( $rules['failed_count_threshold'] ?? 2 ) ) {
            $score += (int) ( $rules['failed_count_points'] ?? 16 );
        }

        if ( $codFailed >= (int) ( $rules['cod_failed_threshold'] ?? 2 ) ) {
            $score += (int) ( $rules['cod_failed_points'] ?? 18 );
        }

        if ( $delivered === 0 && $total >= (int) ( $rules['no_success_order_threshold'] ?? 4 ) ) {
            $score += (int) ( $rules['no_success_points'] ?? 20 );
        }

        $credit = min(
            (int) ( $rules['success_credit_max'] ?? 40 ),
            $delivered * (int) ( $rules['success_credit_per_delivery'] ?? 8 )
        );
        $score = max( 0, min( 100, $score - $credit ) );

        return [
            'score'        => $score,
            'risk'         => $this->riskCalculator->label( $score, true ),
            'success_rate' => $successRate,
            'cancel_rate'  => $cancelRate,
            'return_rate'  => $returnRate,
        ];
    }
}

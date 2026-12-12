<?php

namespace App\Services\Fraud;

class FraudRiskCalculator
{
    /**
     * Map an internal 0-100 score to the existing public risk labels.
     */
    public function label( ?int $score, bool $hasHistory ): string
    {
        if ( ! $hasHistory || $score === null ) {
            return 'unknown';
        }

        $lowMax    = (int) config( 'fraud.risk_bands.low_max', 20 );
        $mediumMax = (int) config( 'fraud.risk_bands.medium_max', 60 );

        if ( $score <= $lowMax ) {
            return 'low';
        }

        if ( $score <= $mediumMax ) {
            return 'medium';
        }

        return 'high';
    }
}

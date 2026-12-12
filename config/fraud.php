<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Fraud engine
    |--------------------------------------------------------------------------
    | local   = self-hosted history scoring (default)
    | fraudbd = existing paid FraudBD provider
    */
    'engine' => env( 'FRAUD_ENGINE', 'local' ),

    'cache_ttl' => (int) env( 'FRAUD_CACHE_TTL', 300 ),

    /*
    | Score is 0-100. Successful deliveries reduce the score.
    | Public API risk stays on the existing labels: unknown|low|medium|high.
    */
    'score' => [
        'cancel_count_threshold'     => 2,
        'cancel_count_points'        => 18,
        'cancel_repeat_threshold'    => 4,
        'cancel_repeat_points'       => 22,
        'cancel_rate_threshold'      => 40,
        'cancel_rate_points'         => 16,

        'return_count_threshold'     => 2,
        'return_count_points'        => 18,
        'return_rate_threshold'      => 30,
        'return_rate_points'         => 20,

        'failed_count_threshold'     => 2,
        'failed_count_points'        => 16,

        'cod_failed_threshold'       => 2,
        'cod_failed_points'          => 18,

        'no_success_order_threshold' => 4,
        'no_success_points'          => 20,

        'success_credit_per_delivery' => 8,
        'success_credit_max'          => 40,
    ],

    /*
    | Internal bands. Mapped to the existing API risk labels.
    | 0-20 low, 21-60 medium, 61-100 high. No history stays unknown.
    */
    'risk_bands' => [
        'low_max'    => 20,
        'medium_max' => 60,
    ],
];

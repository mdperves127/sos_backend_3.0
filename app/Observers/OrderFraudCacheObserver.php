<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Fraud\LocalFraudCheckEngine;

class OrderFraudCacheObserver
{
    public function __construct( private LocalFraudCheckEngine $engine )
    {
    }

    public function saved( Order $order ): void
    {
        $this->forget( $order );
    }

    public function deleted( Order $order ): void
    {
        $this->forget( $order );
    }

    private function forget( Order $order ): void
    {
        try {
            if ( ! function_exists( 'tenant' ) || ! tenant() ) {
                return;
            }

            $phone = (string) ( $order->phone ?? '' );
            if ( $phone === '' ) {
                return;
            }

            $this->engine->forget( (string) tenant( 'id' ), $phone );
        } catch ( \Throwable ) {
            // Cache invalidation must never block order writes.
        }
    }
}

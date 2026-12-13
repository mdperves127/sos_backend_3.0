<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Services\DeliveryChargeCatalog;

class DeliveryChargeController extends Controller {
    /**
     * Storefront delivery charges.
     * Dropshipper frontend uses admin rates. Merchant frontend uses its own rates.
     */
    public function index() {
        return response()->json( [
            'status'         => 200,
            'deliveryCharge' => DeliveryChargeCatalog::listForStorefront(),
        ] );
    }
}

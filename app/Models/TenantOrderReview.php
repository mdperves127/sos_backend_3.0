<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantOrderReview extends Model
{
    protected $connection = 'mysql';

    protected $table = 'tenant_order_reviews';

    protected $guarded = [];

    protected $casts = [
        'rating'               => 'integer',
        'product_quality'      => 'integer',
        'shipping_processing'  => 'integer',
        'payment_reliability'  => 'integer',
        'customer_handling'    => 'integer',
        'order_quality'        => 'integer',
        'order_row_id'         => 'integer',
    ];
}

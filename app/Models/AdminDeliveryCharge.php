<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminDeliveryCharge extends Model {
    protected $connection = 'mysql';

    protected $table = 'delivery_charges';

    protected $guarded = [];
}

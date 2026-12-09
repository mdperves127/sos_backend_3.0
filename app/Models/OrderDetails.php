<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OrderDetails extends Model {
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'variant_options'  => 'array',
        'digital_delivery' => 'array',
        'rate'             => 'decimal:2',
        'sub_total'        => 'decimal:2',
    ];

    public function product() {
        return $this->belongsTo( Product::class, 'product_id' )->select( 'id', 'name' );
    }

    public function size() {
        return $this->belongsTo( Size::class, 'size_id' )->select( 'id', 'name' );
    }

    public function unit() {
        return $this->belongsTo( Unit::class, 'unit_id' )->select( 'id', 'unit_name' );
    }

    public function color() {
        return $this->belongsTo( Color::class, 'color_id' )->select( 'id', 'name' );
    }

    public function order() {
        return $this->belongsTo( Order::class );
    }
}

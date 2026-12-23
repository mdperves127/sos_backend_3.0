<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderCallFollowUp extends Model
{
    protected $connection = 'tenant';

    protected $table = 'order_call_follow_ups';

    protected $guarded = [];

    public function user()
    {
        return $this->belongsTo( User::class, 'user_id' );
    }
}

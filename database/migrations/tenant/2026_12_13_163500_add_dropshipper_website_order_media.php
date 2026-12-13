<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if ( ! Schema::hasColumn( 'orders', 'order_media' ) ) {
            return;
        }

        DB::statement( "ALTER TABLE `orders` MODIFY `order_media` ENUM('Affiliator','Direct','Woocommerce','website','website-guest','dropshipper','dropshipper-website','dropshipper-website-guest') NULL" );
    }

    public function down(): void
    {
        if ( ! Schema::hasColumn( 'orders', 'order_media' ) ) {
            return;
        }

        DB::statement( "ALTER TABLE `orders` MODIFY `order_media` ENUM('Affiliator','Direct','Woocommerce','website','website-guest','dropshipper') NULL" );
    }
};

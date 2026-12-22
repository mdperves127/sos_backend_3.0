<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carts live in every tenant DB (merchant and dropshipper storefronts), so the
 * pre-order payment choice column must exist outside the merchant-only migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if ( Schema::hasTable( 'carts' ) && ! Schema::hasColumn( 'carts', 'pre_order_payment_type' ) ) {
            Schema::table( 'carts', function ( Blueprint $table ) {
                $table->string( 'pre_order_payment_type', 20 )->nullable();
            } );
        }
    }

    public function down(): void
    {
        // Column is owned by the merchant pre-order migration for merchant tenants.
    }
};

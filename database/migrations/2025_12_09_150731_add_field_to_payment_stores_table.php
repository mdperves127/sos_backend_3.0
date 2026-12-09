<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Central payment_stores needs the same columns as the tenant mirror.
     * Storefront checkout (EPS/Uddokta/aamarpay) writes via PaymentStore::on('mysql').
     */
    public function up()
    {
        Schema::table( 'payment_stores', function ( Blueprint $table ) {
            if ( ! Schema::hasColumn( 'payment_stores', 'last_status' ) ) {
                $table->string( 'last_status' )->nullable()->after( 'status' );
            }

            if ( ! Schema::hasColumn( 'payment_stores', 'order_media' ) ) {
                $table->string( 'order_media' )->nullable()->after( 'last_status' );
            }
        } );
    }

    public function down()
    {
        Schema::table( 'payment_stores', function ( Blueprint $table ) {
            if ( Schema::hasColumn( 'payment_stores', 'order_media' ) ) {
                $table->dropColumn( 'order_media' );
            }

            if ( Schema::hasColumn( 'payment_stores', 'last_status' ) ) {
                $table->dropColumn( 'last_status' );
            }
        } );
    }
};

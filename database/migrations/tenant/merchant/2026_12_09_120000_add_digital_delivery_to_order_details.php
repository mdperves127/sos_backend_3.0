<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table( 'order_details', function ( Blueprint $table ) {
            if ( ! Schema::hasColumn( 'order_details', 'digital_delivery' ) ) {
                $table->json( 'digital_delivery' )->nullable()->after( 'image' );
            }
        } );

        Schema::table( 'orders', function ( Blueprint $table ) {
            if ( Schema::hasColumn( 'orders', 'address' ) ) {
                $table->string( 'address' )->nullable()->change();
            }
            if ( Schema::hasColumn( 'orders', 'delivery_id' ) ) {
                $table->string( 'delivery_id' )->nullable()->change();
            }
        } );
    }

    public function down(): void
    {
        Schema::table( 'order_details', function ( Blueprint $table ) {
            if ( Schema::hasColumn( 'order_details', 'digital_delivery' ) ) {
                $table->dropColumn( 'digital_delivery' );
            }
        } );
    }
};

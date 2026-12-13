<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if ( Schema::hasTable( 'tenant_order_reviews' ) ) {
            return;
        }

        Schema::create( 'tenant_order_reviews', function ( Blueprint $table ) {
            $table->id();
            $table->string( 'merchant_tenant_id' );
            $table->string( 'dropshipper_tenant_id' );
            $table->unsignedBigInteger( 'order_row_id' );
            $table->string( 'order_id' );
            $table->string( 'reviewer_tenant_id' );
            $table->string( 'reviewed_tenant_id' );
            $table->string( 'reviewer_role', 20 );
            $table->unsignedTinyInteger( 'rating' );
            $table->unsignedTinyInteger( 'product_quality' )->nullable();
            $table->unsignedTinyInteger( 'shipping_processing' )->nullable();
            $table->unsignedTinyInteger( 'payment_reliability' )->nullable();
            $table->unsignedTinyInteger( 'customer_handling' )->nullable();
            $table->unsignedTinyInteger( 'order_quality' )->nullable();
            $table->text( 'comment' )->nullable();
            $table->timestamps();

            $table->unique(
                ['merchant_tenant_id', 'order_row_id', 'reviewer_tenant_id'],
                'tenant_order_reviews_once'
            );
            $table->index( ['reviewed_tenant_id', 'created_at'] );
            $table->index( ['reviewer_tenant_id', 'created_at'] );
        } );
    }

    public function down(): void
    {
        Schema::dropIfExists( 'tenant_order_reviews' );
    }
};

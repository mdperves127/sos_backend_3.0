<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if ( ! Schema::hasTable( 'order_call_follow_ups' ) ) {
            Schema::create( 'order_call_follow_ups', function ( Blueprint $table ) {
                $table->id();
                $table->unsignedBigInteger( 'order_id' )->index();
                $table->string( 'call_status', 40 )->index();
                $table->text( 'note' )->nullable();
                $table->unsignedBigInteger( 'user_id' )->nullable()->index();
                $table->string( 'user_name' )->nullable();
                $table->string( 'user_role', 30 )->nullable();
                $table->timestamps();
            } );
        }

        if ( Schema::hasTable( 'orders' ) && ! Schema::hasColumn( 'orders', 'call_status' ) ) {
            Schema::table( 'orders', function ( Blueprint $table ) {
                $table->string( 'call_status', 40 )->nullable()->index();
            } );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists( 'order_call_follow_ups' );

        if ( Schema::hasTable( 'orders' ) && Schema::hasColumn( 'orders', 'call_status' ) ) {
            Schema::table( 'orders', function ( Blueprint $table ) {
                $table->dropColumn( 'call_status' );
            } );
        }
    }
};

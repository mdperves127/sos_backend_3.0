<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up() {
        if ( Schema::connection( 'mysql' )->hasTable( 'delivery_charges' ) ) {
            return;
        }

        Schema::connection( 'mysql' )->create( 'delivery_charges', function ( Blueprint $table ) {
            $table->id();
            $table->unsignedBigInteger( 'user_id' );
            $table->unsignedBigInteger( 'vendor_id' );
            $table->string( 'area' );
            $table->decimal( 'charge' )->default( 0 );
            $table->enum( 'status', ['active', 'deactive'] )->default( 'active' );
            $table->softDeletes();
            $table->timestamps();
        } );
    }

    public function down() {
        // Central delivery charges may predate this guard. Leave the table in place.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Public store code: m1234 for merchants, d1234 for dropshippers.
     * Separate from tenants.id, which stays the domain-based tenant key.
     */
    public function up(): void
    {
        if ( Schema::hasColumn( 'tenants', 'store_id' ) ) {
            return;
        }

        Schema::table( 'tenants', function ( Blueprint $table ) {
            $table->string( 'store_id', 20 )->nullable()->unique()->after( 'id' );
        } );
    }

    public function down(): void
    {
        if ( ! Schema::hasColumn( 'tenants', 'store_id' ) ) {
            return;
        }

        Schema::table( 'tenants', function ( Blueprint $table ) {
            $table->dropUnique( ['store_id'] );
            $table->dropColumn( 'store_id' );
        } );
    }
};

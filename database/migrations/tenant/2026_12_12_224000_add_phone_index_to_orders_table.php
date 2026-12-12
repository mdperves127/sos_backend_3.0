<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if ( ! Schema::hasTable( 'orders' ) || ! Schema::hasColumn( 'orders', 'phone' ) ) {
            return;
        }

        if ( $this->phoneIndexExists() ) {
            return;
        }

        Schema::table( 'orders', function ( Blueprint $table ) {
            $table->index( 'phone', 'orders_phone_index' );
        } );
    }

    public function down(): void
    {
        if ( ! Schema::hasTable( 'orders' ) || ! $this->phoneIndexExists() ) {
            return;
        }

        Schema::table( 'orders', function ( Blueprint $table ) {
            $table->dropIndex( 'orders_phone_index' );
        } );
    }

    private function phoneIndexExists(): bool
    {
        $driver = Schema::getConnection()->getDriverName();

        if ( $driver === 'sqlite' ) {
            $indexes = DB::select( "PRAGMA index_list('orders')" );
            foreach ( $indexes as $index ) {
                if ( ( $index->name ?? '' ) === 'orders_phone_index' ) {
                    return true;
                }
            }

            return false;
        }

        $indexes = DB::select( 'SHOW INDEX FROM orders WHERE Column_name = ?', ['phone'] );

        return $indexes !== [];
    }
};

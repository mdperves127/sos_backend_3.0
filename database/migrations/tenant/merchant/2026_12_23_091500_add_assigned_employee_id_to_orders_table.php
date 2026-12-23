<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if ( Schema::hasTable( 'orders' ) && ! Schema::hasColumn( 'orders', 'assigned_employee_id' ) ) {
            Schema::table( 'orders', function ( Blueprint $table ) {
                $table->unsignedBigInteger( 'assigned_employee_id' )->nullable()->index();
            } );
        }
    }

    public function down(): void
    {
        if ( Schema::hasTable( 'orders' ) && Schema::hasColumn( 'orders', 'assigned_employee_id' ) ) {
            Schema::table( 'orders', function ( Blueprint $table ) {
                $table->dropColumn( 'assigned_employee_id' );
            } );
        }
    }
};

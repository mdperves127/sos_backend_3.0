<?php

namespace Tests\Feature;

use App\Services\StoreIdGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class TenantStoreIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Central "mysql" connection backed by in-memory SQLite so the test needs no running MySQL.
        config( [
            'database.connections.mysql' => [
                'driver'                  => 'sqlite',
                'database'                => ':memory:',
                'prefix'                  => '',
                'foreign_key_constraints' => false,
            ],
        ] );
        DB::purge( 'mysql' );

        Schema::connection( 'mysql' )->create( 'tenants', function ( $table ) {
            $table->string( 'id' )->primary();
            $table->string( 'store_id', 20 )->nullable()->unique();
            $table->string( 'company_name' )->nullable();
            $table->string( 'email' )->nullable();
            $table->string( 'owner_name' )->nullable();
            $table->string( 'type' )->nullable();
            $table->timestamps();
            $table->json( 'data' )->nullable();
            $table->softDeletes();
        } );
    }

    public function test_merchant_store_ids_use_m_prefix_and_four_digits(): void
    {
        for ( $i = 0; $i < 20; $i++ ) {
            $this->assertMatchesRegularExpression( '/^m[1-9][0-9]{3}$/', StoreIdGenerator::forType( 'merchant' ) );
        }
    }

    public function test_dropshipper_store_ids_use_d_prefix_and_four_digits(): void
    {
        for ( $i = 0; $i < 20; $i++ ) {
            $this->assertMatchesRegularExpression( '/^d[1-9][0-9]{3}$/', StoreIdGenerator::forType( 'dropshipper' ) );
        }
    }

    public function test_unknown_type_is_rejected(): void
    {
        $this->expectException( InvalidArgumentException::class );

        StoreIdGenerator::forType( 'admin' );
    }

    public function test_store_ids_already_used_are_skipped_including_soft_deleted(): void
    {
        // Occupy all but two merchant store IDs, one of the taken ones soft-deleted.
        $rows = [];
        for ( $n = 1000; $n <= 9999; $n++ ) {
            if ( in_array( $n, [4321, 8765], true ) ) {
                continue;
            }

            $rows[] = [
                'id'         => 'tenant' . $n,
                'store_id'   => 'm' . $n,
                'created_at' => now(),
                'updated_at' => now(),
                'deleted_at' => $n === 1000 ? now() : null,
            ];
        }

        foreach ( array_chunk( $rows, 500 ) as $chunk ) {
            DB::connection( 'mysql' )->table( 'tenants' )->insert( $chunk );
        }

        for ( $i = 0; $i < 10; $i++ ) {
            $this->assertContains( StoreIdGenerator::forType( 'merchant' ), ['m4321', 'm8765'] );
        }

        $this->assertTrue( StoreIdGenerator::isTaken( 'm1000' ) );
        $this->assertFalse( StoreIdGenerator::isTaken( 'm4321' ) );
    }

    public function test_merchant_and_dropshipper_store_ids_do_not_collide(): void
    {
        DB::connection( 'mysql' )->table( 'tenants' )->insert( [
            'id' => 'shop', 'store_id' => 'm1234', 'created_at' => now(), 'updated_at' => now(),
        ] );

        $this->assertTrue( StoreIdGenerator::isTaken( 'm1234' ) );
        $this->assertFalse( StoreIdGenerator::isTaken( 'd1234' ) );
    }
}

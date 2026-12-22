<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\CustomIdGenerator;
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
            $table->string( 'company_name' )->nullable();
            $table->string( 'email' )->nullable();
            $table->string( 'owner_name' )->nullable();
            $table->string( 'type' )->nullable();
            $table->timestamps();
            $table->json( 'data' )->nullable();
            $table->softDeletes();
        } );
    }

    public function test_merchant_ids_use_m_prefix_and_four_digits(): void
    {
        for ( $i = 0; $i < 20; $i++ ) {
            $this->assertMatchesRegularExpression( '/^m[1-9][0-9]{3}$/', CustomIdGenerator::forType( 'merchant' ) );
        }
    }

    public function test_dropshipper_ids_use_d_prefix_and_four_digits(): void
    {
        for ( $i = 0; $i < 20; $i++ ) {
            $this->assertMatchesRegularExpression( '/^d[1-9][0-9]{3}$/', CustomIdGenerator::forType( 'dropshipper' ) );
        }
    }

    public function test_unknown_type_is_rejected(): void
    {
        $this->expectException( InvalidArgumentException::class );

        CustomIdGenerator::forType( 'admin' );
    }

    public function test_generate_hook_reads_type_from_tenant(): void
    {
        $tenant = new Tenant();
        $tenant->setAttribute( 'type', 'merchant' );

        $this->assertStringStartsWith( 'm', CustomIdGenerator::generate( $tenant ) );
    }

    public function test_ids_already_used_by_tenants_are_skipped_including_soft_deleted(): void
    {
        // Occupy all but two merchant IDs, one of them soft-deleted.
        $rows = [];
        for ( $n = 1000; $n <= 9999; $n++ ) {
            if ( in_array( $n, [4321, 8765], true ) ) {
                continue;
            }

            $rows[] = [
                'id'         => 'm' . $n,
                'created_at' => now(),
                'updated_at' => now(),
                'deleted_at' => $n === 1000 ? now() : null,
            ];
        }

        foreach ( array_chunk( $rows, 500 ) as $chunk ) {
            DB::connection( 'mysql' )->table( 'tenants' )->insert( $chunk );
        }

        for ( $i = 0; $i < 10; $i++ ) {
            $this->assertContains( CustomIdGenerator::forType( 'merchant' ), ['m4321', 'm8765'] );
        }

        $this->assertTrue( CustomIdGenerator::isTaken( 'm1000' ) );
        $this->assertFalse( CustomIdGenerator::isTaken( 'm4321' ) );
    }

    public function test_merchant_and_dropshipper_ids_do_not_collide(): void
    {
        DB::connection( 'mysql' )->table( 'tenants' )->insert( [
            'id' => 'm1234', 'created_at' => now(), 'updated_at' => now(),
        ] );

        $this->assertTrue( CustomIdGenerator::isTaken( 'm1234' ) );
        $this->assertFalse( CustomIdGenerator::isTaken( 'd1234' ) );
    }
}

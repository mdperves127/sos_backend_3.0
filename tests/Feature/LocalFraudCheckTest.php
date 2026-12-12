<?php

namespace Tests\Feature;

use App\Http\Controllers\API\FraudCheckController;
use App\Services\Fraud\FraudResponseFormatter;
use App\Services\FraudCheckService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LocalFraudCheckTest extends TestCase
{
    /** @var array<string, string> */
    private array $sqliteFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config( [
            'services.fraud.engine' => 'local',
            'fraud.engine'          => 'local',
            'fraud.cache_ttl'       => 300,
            'cache.default'         => 'array',
        ] );

        $this->sqliteFiles = [
            'tenant_a' => tempnam( sys_get_temp_dir(), 'fraud_a_' ),
            'tenant_b' => tempnam( sys_get_temp_dir(), 'fraud_b_' ),
        ];

        $this->useTenantConnection( 'tenant_a', 'tenant-a' );
        $this->createOrdersTable( 'tenant_a' );
    }

    protected function tearDown(): void
    {
        foreach ( $this->sqliteFiles as $file ) {
            if ( is_string( $file ) && file_exists( $file ) ) {
                @unlink( $file );
            }
        }

        parent::tearDown();
    }

    public function test_new_phone_returns_unknown_and_existing_schema(): void
    {
        $result = app( FraudCheckService::class )->check( '01712345678' );

        $this->assertSameSchema( $result );
        $this->assertSame( '01712345678', $result['phone'] );
        $this->assertSame( 0, $result['total_orders'] );
        $this->assertSame( 0, $result['delivered'] );
        $this->assertSame( 0, $result['cancelled'] );
        $this->assertNull( $result['success_rate'] );
        $this->assertSame( 'unknown', $result['risk'] );
    }

    public function test_successful_delivery_history_is_low_risk(): void
    {
        $this->insertOrders( 'tenant_a', '01712345678', [
            ['status' => 'delivered', 'payment_type' => 'cod'],
            ['status' => 'delivered', 'payment_type' => 'cod'],
            ['status' => 'delivered', 'payment_type' => 'eps'],
            ['status' => 'delivered', 'payment_type' => 'cod'],
        ] );

        $result = app( FraudCheckService::class )->check( '01712345678' );

        $this->assertSame( 4, $result['total_orders'] );
        $this->assertSame( 4, $result['delivered'] );
        $this->assertSame( 0, $result['cancelled'] );
        $this->assertSame( 100.0, $result['success_rate'] );
        $this->assertSame( 'low', $result['risk'] );
    }

    public function test_repeated_cancellations_raise_risk(): void
    {
        $this->insertOrders( 'tenant_a', '01712345678', array_fill( 0, 5, [
            'status'       => 'cancel',
            'payment_type' => 'cod',
        ] ) );

        $result = app( FraudCheckService::class )->check( '01712345678' );

        $this->assertSame( 5, $result['cancelled'] );
        $this->assertSame( 0, $result['delivered'] );
        $this->assertSame( 'high', $result['risk'] );
    }

    public function test_repeated_failed_deliveries_raise_risk(): void
    {
        $this->insertOrders( 'tenant_a', '01712345678', array_fill( 0, 4, [
            'status'       => 'return',
            'payment_type' => 'cod',
        ] ) );

        $result = app( FraudCheckService::class )->check( '01712345678' );

        $this->assertSame( 4, $result['total_orders'] );
        $this->assertSame( 'high', $result['risk'] );
    }

    public function test_high_return_rate_raises_risk(): void
    {
        $this->insertOrders( 'tenant_a', '01712345678', [
            ['status' => 'return', 'payment_type' => 'cod'],
            ['status' => 'return', 'payment_type' => 'cod'],
            ['status' => 'return', 'payment_type' => 'cod'],
            ['status' => 'delivered', 'payment_type' => 'cod'],
        ] );

        $result = app( FraudCheckService::class )->check( '01712345678' );

        $this->assertSame( 75.0, round( ( 3 / 4 ) * 100, 2 ) );
        $this->assertSame( 1, $result['delivered'] );
        $this->assertContains( $result['risk'], ['medium', 'high'] );
        $this->assertNotSame( 'unknown', $result['risk'] );
        $this->assertNotSame( 'low', $result['risk'] );
    }

    public function test_bangladesh_phone_formats_match_the_same_history(): void
    {
        $this->insertOrders( 'tenant_a', '+8801712345678', [
            ['status' => 'delivered', 'payment_type' => 'cod'],
        ] );
        $this->insertOrders( 'tenant_a', '8801812345678', [
            ['status' => 'cancel', 'payment_type' => 'cod'],
        ] );

        $local = app( FraudCheckService::class )->check( '01712345678' );
        $intl  = app( FraudCheckService::class )->check( '+8801712345678' );
        $plain = app( FraudCheckService::class )->check( '8801712345678' );

        $this->assertSame( 1, $local['total_orders'] );
        $this->assertSame( $local['total_orders'], $intl['total_orders'] );
        $this->assertSame( $local['phone'], $intl['phone'] );
        $this->assertSame( $local['phone'], $plain['phone'] );
    }

    public function test_mixed_history_is_not_unknown(): void
    {
        $this->insertOrders( 'tenant_a', '01712345678', [
            ['status' => 'delivered', 'payment_type' => 'cod'],
            ['status' => 'delivered', 'payment_type' => 'eps'],
            ['status' => 'cancel', 'payment_type' => 'cod'],
            ['status' => 'return', 'payment_type' => 'cod'],
        ] );

        $result = app( FraudCheckService::class )->check( '01712345678' );

        $this->assertSame( 4, $result['total_orders'] );
        $this->assertSame( 2, $result['delivered'] );
        $this->assertSame( 1, $result['cancelled'] );
        $this->assertSame( 50.0, $result['success_rate'] );
        $this->assertNotSame( 'unknown', $result['risk'] );
        $this->assertSameSchema( $result );
    }

    public function test_tenant_isolation(): void
    {
        $this->useTenantConnection( 'tenant_b', 'tenant-b' );
        $this->createOrdersTable( 'tenant_b' );
        $this->insertOrders( 'tenant_b', '01712345678', array_fill( 0, 5, [
            'status'       => 'cancel',
            'payment_type' => 'cod',
        ] ) );

        $this->useTenantConnection( 'tenant_a', 'tenant-a' );
        $this->insertOrders( 'tenant_a', '01712345678', [
            ['status' => 'delivered', 'payment_type' => 'cod'],
        ] );

        $tenantA = app( FraudCheckService::class )->check( '01712345678' );

        $this->useTenantConnection( 'tenant_b', 'tenant-b' );
        $tenantB = app( FraudCheckService::class )->check( '01712345678' );

        $this->assertSame( 1, $tenantA['total_orders'] );
        $this->assertSame( 1, $tenantA['delivered'] );
        $this->assertSame( 5, $tenantB['total_orders'] );
        $this->assertSame( 5, $tenantB['cancelled'] );
        $this->assertNotSame( $tenantA['risk'], $tenantB['risk'] );
    }

    public function test_controller_keeps_existing_success_contract(): void
    {
        $this->insertOrders( 'tenant_a', '01712345678', [
            ['status' => 'delivered', 'payment_type' => 'cod'],
            ['status' => 'cancel', 'payment_type' => 'cod'],
        ] );

        $controller = app( FraudCheckController::class );
        $request    = Request::create( '/api/fraud-check', 'POST', [
            'phone' => '01712345678',
        ] );

        $response = $controller->check( $request, app( FraudCheckService::class ) );
        $payload  = $response->getData( true );

        $this->assertSame( 200, $response->getStatusCode() );
        $this->assertSame( ['success', 'data'], array_keys( $payload ) );
        $this->assertTrue( $payload['success'] );
        $this->assertSameSchema( $payload['data'] );
        $this->assertArrayNotHasKey( 'score', $payload['data'] );
        $this->assertArrayNotHasKey( 'api_key', $payload );
    }

    public function test_incomplete_history_is_not_treated_as_fraud(): void
    {
        $this->insertOrders( 'tenant_a', '01712345678', [
            ['status' => null, 'payment_type' => null],
        ] );

        $result = app( FraudCheckService::class )->check( '01712345678' );

        $this->assertSame( 1, $result['total_orders'] );
        $this->assertSame( 0, $result['delivered'] );
        $this->assertSame( 0, $result['cancelled'] );
        $this->assertSame( 'low', $result['risk'] );
        $this->assertNotSame( 'high', $result['risk'] );
    }

    public function test_controller_error_contract_for_invalid_phone(): void
    {
        $controller = app( FraudCheckController::class );
        $request    = Request::create( '/api/fraud-check', 'POST', [
            'phone' => '01212345678',
        ] );

        $response = $controller->check( $request, app( FraudCheckService::class ) );
        $payload  = $response->getData( true );

        $this->assertSame( 422, $response->getStatusCode() );
        $this->assertSame( ['success', 'message', 'data'], array_keys( $payload ) );
        $this->assertFalse( $payload['success'] );
        $this->assertNull( $payload['data'] );
    }

    private function assertSameSchema( array $data ): void
    {
        $this->assertSame( array_keys( FraudResponseFormatter::schema() ), array_keys( $data ) );
        $this->assertIsString( $data['phone'] );
        $this->assertTrue( is_int( $data['total_orders'] ) || $data['total_orders'] === null );
        $this->assertTrue( is_int( $data['delivered'] ) || $data['delivered'] === null );
        $this->assertTrue( is_int( $data['cancelled'] ) || $data['cancelled'] === null );
        $this->assertTrue( is_float( $data['success_rate'] ) || is_int( $data['success_rate'] ) || $data['success_rate'] === null );
        $this->assertTrue( is_string( $data['risk'] ) || $data['risk'] === null );
    }

    private function useTenantConnection( string $connection, string $tenantId ): void
    {
        config( [
            "database.connections.{$connection}" => [
                'driver'   => 'sqlite',
                'database' => $this->sqliteFiles[ $connection ],
                'prefix'   => '',
            ],
            'database.default' => $connection,
        ] );

        DB::purge( $connection );
        DB::setDefaultConnection( $connection );

        $tenant     = new \App\Models\Tenant();
        $tenant->id = $tenantId;
        tenancy()->tenant      = $tenant;
        tenancy()->initialized = true;
    }

    private function createOrdersTable( string $connection ): void
    {
        Schema::connection( $connection )->dropIfExists( 'orders' );
        Schema::connection( $connection )->create( 'orders', function ( Blueprint $table ) {
            $table->id();
            $table->string( 'phone' )->nullable();
            $table->string( 'status' )->nullable();
            $table->string( 'payment_type' )->nullable();
            $table->timestamps();
        } );
    }

    /**
     * @param  array<int, array{status:?string,payment_type:?string}>  $rows
     */
    private function insertOrders( string $connection, string $phone, array $rows ): void
    {
        foreach ( $rows as $row ) {
            DB::connection( $connection )->table( 'orders' )->insert( [
                'phone'        => $phone,
                'status'       => $row['status'],
                'payment_type' => $row['payment_type'],
                'created_at'   => now(),
                'updated_at'   => now(),
            ] );
        }
    }
}

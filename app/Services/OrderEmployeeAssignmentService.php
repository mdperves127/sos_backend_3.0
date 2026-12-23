<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use App\Models\VendorRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class OrderEmployeeAssignmentService
{
    /** Role flags that grant access to merchant product orders. */
    public const ORDER_PERMISSIONS = [
        'order',
        'add_order',
        'edit_order',
        'all_order',
        'hold_order',
        'pending_order',
        'receive_order',
        'order_ready',
        'order_processing',
        'delivery_order',
        'order_return',
        'cancel_order',
    ];

    public static function ensureColumn(): void
    {
        if ( ! Schema::hasTable( 'orders' ) ) {
            return;
        }

        if ( ! Schema::hasColumn( 'orders', 'assigned_employee_id' ) ) {
            Schema::table( 'orders', function ( $table ) {
                $table->unsignedBigInteger( 'assigned_employee_id' )->nullable()->index();
            } );
        }
    }

    public static function isEmployee(): bool
    {
        return Auth::check() && ( Auth::user()->role_type ?? null ) === 'employee';
    }

    public static function hasOrderPermission( ?VendorRole $role = null ): bool
    {
        if ( isTenantAdmin() ) {
            return true;
        }

        if ( ! self::isEmployee() ) {
            return false;
        }

        $role = $role
            ?? ( Auth::user()->relationLoaded( 'vendorRole' )
                ? Auth::user()->vendorRole
                : VendorRole::find( Auth::user()->vendor_role_id ) );

        if ( ! $role ) {
            return false;
        }

        foreach ( self::ORDER_PERMISSIONS as $permission ) {
            if ( (int) ( $role->{$permission} ?? 0 ) === 1 ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Merchant owner sees every order. An employee sees only orders assigned to them,
     * and only when their role includes an order permission.
     */
    public static function scopeOrders( Builder $query ): Builder
    {
        self::ensureColumn();

        if ( ! self::isEmployee() ) {
            return $query;
        }

        if ( ! self::hasOrderPermission() ) {
            return $query->whereRaw( '1 = 0' );
        }

        return $query->where( 'assigned_employee_id', Auth::id() );
    }

    public static function canAccess( ?Order $order ): bool
    {
        if ( ! $order ) {
            return false;
        }

        self::ensureColumn();

        $ownerId = function_exists( 'vendorId' ) ? vendorId() : Auth::id();
        if ( (int) $order->vendor_id !== (int) $ownerId ) {
            return false;
        }

        if ( ! self::isEmployee() ) {
            return true;
        }

        return self::hasOrderPermission()
            && (int) ( $order->assigned_employee_id ?? 0 ) === (int) Auth::id();
    }

    public static function denyUnlessAccess( ?Order $order )
    {
        if ( self::canAccess( $order ) ) {
            return null;
        }

        return response()->json( [
            'status'  => $order ? 403 : 404,
            'message' => $order
                ? 'You are not authorized to manage this order.'
                : 'Order not found.',
        ], $order ? 403 : 404 );
    }

    /**
     * @return array<int, array{id:int,name:string,email:string,role:string|null}>
     */
    public static function assignableEmployees(): array
    {
        $ownerId = tenantOwnerId();

        $employees = User::query()
            ->where( 'role_type', 'employee' )
            ->where( 'status', 'active' )
            ->whereHas( 'vendorRole', function ( $query ) use ( $ownerId ) {
                $query->where( 'vendor_id', $ownerId );
            } )
            ->with( 'vendorRole' )
            ->orderBy( 'name' )
            ->get();

        $rows = [];
        foreach ( $employees as $employee ) {
            if ( ! self::roleHasOrderPermission( $employee->vendorRole ) ) {
                continue;
            }

            $rows[] = [
                'id'    => (int) $employee->id,
                'name'  => (string) $employee->name,
                'email' => (string) $employee->email,
                'role'  => $employee->vendorRole?->name,
            ];
        }

        return $rows;
    }

    public static function roleHasOrderPermission( ?VendorRole $role ): bool
    {
        if ( ! $role ) {
            return false;
        }

        foreach ( self::ORDER_PERMISSIONS as $permission ) {
            if ( (int) ( $role->{$permission} ?? 0 ) === 1 ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, int>  $orderIds
     * @return array{updated:int, employee_id:int|null}
     */
    public static function assign( array $orderIds, ?int $employeeId ): array
    {
        self::ensureColumn();

        if ( ! isTenantAdmin() ) {
            throw new \RuntimeException( 'Only the merchant can assign orders to employees.' );
        }

        $orderIds = array_values( array_unique( array_filter( array_map( 'intval', $orderIds ), fn ( $id ) => $id > 0 ) ) );
        if ( $orderIds === [] ) {
            throw new \InvalidArgumentException( 'Select at least one order.' );
        }

        if ( $employeeId ) {
            $allowed = collect( self::assignableEmployees() )->pluck( 'id' )->all();
            if ( ! in_array( $employeeId, $allowed, true ) ) {
                throw new \InvalidArgumentException( 'Choose an employee whose role can manage orders.' );
            }
        }

        $ownerId = vendorId();
        $updated = Order::query()
            ->where( 'vendor_id', $ownerId )
            ->whereIn( 'id', $orderIds )
            ->update( ['assigned_employee_id' => $employeeId ?: null] );

        return [
            'updated'     => (int) $updated,
            'employee_id' => $employeeId ?: null,
        ];
    }
}

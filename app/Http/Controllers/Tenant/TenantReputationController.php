<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\TenantReputationService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TenantReputationController extends Controller
{
    public function profile()
    {
        $tenant = $this->tenantOrFail();
        if ( $tenant instanceof \Illuminate\Http\JsonResponse ) {
            return $tenant;
        }

        return response()->json( [
            'status' => 200,
            'data' => TenantReputationService::profile( $tenant ),
        ] );
    }

    public function reviews( Request $request )
    {
        $tenant = $this->tenantOrFail();
        if ( $tenant instanceof \Illuminate\Http\JsonResponse ) {
            return $tenant;
        }

        return response()->json( [
            'status' => 200,
            'data' => TenantReputationService::reviews(
                (string) $tenant->id,
                (int) $request->query( 'page', 1 ),
                (int) $request->query( 'per_page', 10 )
            ),
        ] );
    }

    public function partner( string $tenantId )
    {
        $viewer = $this->tenantOrFail();
        if ( $viewer instanceof \Illuminate\Http\JsonResponse ) {
            return $viewer;
        }

        $target = Tenant::on( 'mysql' )->find( $tenantId );
        if ( ! $target || ! TenantReputationService::canViewPartner( $viewer, $target ) ) {
            return response()->json( [
                'status' => 404,
                'message' => 'Profile was not found.',
            ], 404 );
        }

        return response()->json( [
            'status' => 200,
            'data' => TenantReputationService::profile( $target ),
        ] );
    }

    public function partnerReviews( Request $request, string $tenantId )
    {
        $viewer = $this->tenantOrFail();
        if ( $viewer instanceof \Illuminate\Http\JsonResponse ) {
            return $viewer;
        }

        $target = Tenant::on( 'mysql' )->find( $tenantId );
        if ( ! $target || ! TenantReputationService::canViewPartner( $viewer, $target ) ) {
            return response()->json( [
                'status' => 404,
                'message' => 'Profile was not found.',
            ], 404 );
        }

        return response()->json( [
            'status' => 200,
            'data' => TenantReputationService::reviews(
                (string) $target->id,
                (int) $request->query( 'page', 1 ),
                (int) $request->query( 'per_page', 10 )
            ),
        ] );
    }

    public function orderReviews( Request $request )
    {
        $tenant = $this->tenantOrFail();
        if ( $tenant instanceof \Illuminate\Http\JsonResponse ) {
            return $tenant;
        }

        $status = (string) $request->query( 'status', 'all' );
        if ( ! in_array( $status, ['all', 'pending', 'reviewed'], true ) ) {
            $status = 'all';
        }

        return response()->json( [
            'status' => 200,
            'data' => TenantReputationService::orderReviews(
                $tenant,
                $status,
                (int) $request->query( 'page', 1 ),
                (int) $request->query( 'per_page', 10 ),
                trim( (string) $request->query( 'search', '' ) )
            ),
        ] );
    }

    public function store( Request $request )
    {
        $tenant = $this->tenantOrFail();
        if ( $tenant instanceof \Illuminate\Http\JsonResponse ) {
            return $tenant;
        }

        $validated = $request->validate( [
            'order_row_id' => 'required|integer|min:1',
            'merchant_tenant_id' => 'nullable|string|max:64',
            'rating' => 'required|integer|min:1|max:5',
            'product_quality' => 'nullable|integer|min:1|max:5',
            'shipping_processing' => 'nullable|integer|min:1|max:5',
            'payment_reliability' => 'nullable|integer|min:1|max:5',
            'customer_handling' => 'nullable|integer|min:1|max:5',
            'order_quality' => 'nullable|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
        ] );

        try {
            $review = TenantReputationService::submit( $tenant, $validated );
        } catch ( ValidationException $e ) {
            return response()->json( [
                'status' => 422,
                'message' => collect( $e->errors() )->flatten()->first() ?: 'Review could not be saved.',
                'errors' => $e->errors(),
            ], 422 );
        }

        return response()->json( [
            'status' => 200,
            'message' => 'Review submitted.',
            'data' => $review,
        ] );
    }

    private function tenantOrFail()
    {
        $tenant = TenantReputationService::currentTenant();
        if ( ! $tenant || ! in_array( $tenant->type ?? '', ['merchant', 'dropshipper'], true ) ) {
            return response()->json( [
                'status' => 403,
                'message' => 'Merchant or dropshipper access is required.',
            ], 403 );
        }

        return $tenant;
    }
}

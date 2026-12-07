<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Initialize tenancy from request tenant_id (header/body/query)
 * so tenant APIs can be called from the central /api host.
 */
class InitializeTenancyFromRequest
{
    public function handle( Request $request, Closure $next ): Response
    {
        if ( function_exists( 'tenant' ) && tenant() ) {
            return $next( $request );
        }

        $tenantId = $request->header( 'X-Tenant-ID' )
            ?: $request->input( 'tenant_id' )
            ?: $request->query( 'tenant_id' );

        if ( ! is_string( $tenantId ) || trim( $tenantId ) === '' ) {
            return response()->json( [
                'success' => false,
                'message' => 'tenant_id is required.',
            ], 422 );
        }

        $tenant = Tenant::on( 'mysql' )->find( trim( $tenantId ) );
        if ( ! $tenant ) {
            return response()->json( [
                'success' => false,
                'message' => 'Tenant not found.',
            ], 404 );
        }

        tenancy()->initialize( $tenant );

        return $next( $request );
    }
}

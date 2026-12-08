<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\PortalToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve the current tenant for central /api portal routes.
 * Uses tenant_id + portal bearer token against the main database only —
 * never identifies by domain and never boots the tenant database.
 */
class IdentifyCentralTenant
{
    public function handle( Request $request, Closure $next ): Response
    {
        $bearer = $request->bearerToken();
        if ( ! is_string( $bearer ) || $bearer === '' ) {
            return response()->json( [ 'message' => 'No bearer token provided.' ], 401 );
        }

        $payload = PortalToken::verify( $bearer );
        if ( ! $payload ) {
            return response()->json( [ 'message' => 'Invalid or expired token.' ], 401 );
        }

        $tenantId = $request->header( 'X-Tenant-ID' )
            ?: $request->input( 'tenant_id' )
            ?: $request->query( 'tenant_id' )
            ?: ( $payload['tenant_id'] ?? null );

        if ( ! is_string( $tenantId ) || trim( $tenantId ) === '' ) {
            return response()->json( [
                'success' => false,
                'message' => 'tenant_id is required.',
            ], 422 );
        }

        $tenantId = trim( $tenantId );
        if ( $tenantId !== (string) $payload['tenant_id'] ) {
            return response()->json( [ 'message' => 'Tenant mismatch.' ], 403 );
        }

        $tenant = Tenant::on( 'mysql' )->find( $tenantId );
        if ( ! $tenant ) {
            return response()->json( [
                'success' => false,
                'message' => 'Tenant not found.',
            ], 404 );
        }

        // Expose tenant() without running tenancy bootstrappers (no tenant DB switch).
        tenancy()->tenant      = $tenant;
        tenancy()->initialized = true;

        // Keep the request on the central connection.
        \DB::setDefaultConnection( 'mysql' );
        config( [ 'database.default' => 'mysql' ] );

        $request->attributes->set( 'central_tenant', $tenant );

        return $next( $request );
    }
}

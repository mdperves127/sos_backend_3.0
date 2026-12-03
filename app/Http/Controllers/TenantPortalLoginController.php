<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Support\TenantAuthSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class TenantPortalLoginController extends Controller
{
    /**
     * Merchant / Dropshipper login against central tenants.data.password.
     * Returns Sanctum session payload for next-auth (same shape as /auth/login).
     */
    public function login( Request $request ): JsonResponse
    {
        $validator = Validator::make( $request->all(), [
            'email'    => 'required|string|email',
            'password' => 'required|string',
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'success' => false,
                'message' => 'Validation failed',
                'errors'  => $validator->errors(),
            ], 422 );
        }

        $tenant = Tenant::query()
            ->where( 'email', $request->input( 'email' ) )
            ->first();

        if ( ! $tenant ) {
            return response()->json( [
                'success' => false,
                'message' => 'Invalid credentials',
            ], 401 );
        }

        $type = TenantAuthSession::resolveTenantType( $tenant );
        if ( ! in_array( $type, ['merchant', 'dropshipper'], true ) ) {
            return response()->json( [
                'success' => false,
                'message' => 'Only merchant or dropshipper accounts can login here.',
            ], 403 );
        }

        $plainPassword = (string) $request->input( 'password' );
        $storedHash    = TenantAuthSession::resolveStoredPasswordHash( $tenant );

        if ( ! is_string( $storedHash ) || $storedHash === '' || ! Hash::check( $plainPassword, $storedHash ) ) {
            return response()->json( [
                'success' => false,
                'message' => 'Invalid credentials',
            ], 401 );
        }

        $session = TenantAuthSession::issue( $tenant, $plainPassword );

        if ( ! $session ) {
            return response()->json( [
                'success' => false,
                'message' => 'Tenant workspace is not ready yet. Please try again in a moment.',
            ], 503 );
        }

        return response()->json( [
            'success' => true,
            'message' => 'Login successful',
            'data'    => $session,
        ] );
    }
}

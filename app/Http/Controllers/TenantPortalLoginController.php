<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class TenantPortalLoginController extends Controller
{
    /**
     * Merchant / Dropshipper login against central tenants.data.password.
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

        $type = $this->resolveTenantType( $tenant );
        if ( ! in_array( $type, ['merchant', 'dropshipper'], true ) ) {
            return response()->json( [
                'success' => false,
                'message' => 'Only merchant or dropshipper accounts can login here.',
            ], 403 );
        }

        $storedHash = $this->resolveStoredPasswordHash( $tenant );
        if ( ! is_string( $storedHash ) || $storedHash === '' || ! Hash::check( (string) $request->input( 'password' ), $storedHash ) ) {
            return response()->json( [
                'success' => false,
                'message' => 'Invalid credentials',
            ], 401 );
        }

        $domain = $tenant->domains()->value( 'domain' );

        return response()->json( [
            'success' => true,
            'message' => 'Login successful',
            'data'    => [
                'tenant_id'    => $tenant->id,
                'type'         => $type,
                'email'        => $tenant->email,
                'company_name' => $tenant->company_name,
                'owner_name'   => $tenant->owner_name,
                'domain'       => $domain,
            ],
        ] );
    }

    private function resolveTenantType( Tenant $tenant ): ?string
    {
        $type = $tenant->type;
        if ( is_string( $type ) && $type !== '' ) {
            return $type;
        }

        $dataType = data_get( $tenant->data, 'type' );

        return is_string( $dataType ) && $dataType !== '' ? $dataType : null;
    }

    /**
     * Password is stored in tenants.data JSON as data.password (bcrypt).
     */
    private function resolveStoredPasswordHash( Tenant $tenant ): ?string
    {
        $fromData = data_get( $tenant->data, 'password' );
        if ( is_string( $fromData ) && $fromData !== '' ) {
            return $fromData;
        }

        // VirtualColumn accessor fallback when password lives in data.
        $fromAttribute = $tenant->password;
        if ( is_string( $fromAttribute ) && $fromAttribute !== '' ) {
            return $fromAttribute;
        }

        return null;
    }
}
